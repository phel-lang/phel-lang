<?php

declare(strict_types=1);

namespace Phel\Run\Application\Agent;

use Phel\Run\Domain\Agent\AgentDocsManifest;
use Phel\Run\Domain\Agent\McpConfigChange;
use Phel\Run\Domain\Agent\McpConfigStatus;
use Phel\Run\Domain\Agent\McpConfigTarget;
use Phel\Run\Domain\Agent\McpInstallRecord;
use Phel\Run\Domain\Agent\McpServerEntry;
use Phel\Run\Domain\Agent\UnsupportedMcpConfigException;
use RuntimeException;

use function dirname;
use function file_get_contents;
use function is_dir;
use function is_file;
use function scandir;
use function sprintf;

/**
 * Registers and removes the `phel` MCP server in a tool's project config
 * (`agent-install --mcp`) and records in the install manifest what it
 * created, so `--uninstall` and `--check` touch only that.
 *
 * @internal
 */
final readonly class McpConfigInstaller
{
    public function __construct(
        private McpServerLauncher $launcher = new McpServerLauncher(),
        private AgentManifestStore $manifestStore = new AgentManifestStore(),
    ) {}

    /**
     * The entry an install would write for this project.
     */
    public function entryFor(string $projectRoot, ?McpConfigTarget $target = null): McpServerEntry
    {
        $entry = $this->launcher->resolve($projectRoot);

        return $target?->rootVariable === null ? $entry : $entry->rootedAt($target->rootVariable);
    }

    /**
     * @throws UnsupportedMcpConfigException when the file cannot be edited safely
     */
    public function install(string $projectRoot, McpConfigTarget $target, bool $dryRun): McpConfigChange
    {
        $path = $projectRoot . '/' . $target->path;
        $this->edit($target, static fn() => self::assertReplaceable($path));
        $existed = is_file($path);
        $contents = $existed ? $this->read($path) : '';
        $entry = $this->entryFor($projectRoot, $target);

        $current = $existed ? $this->edit($target, static fn(): ?McpServerEntry => $target->editor->read($contents)) : null;
        $updated = $this->isAcceptable($current, $projectRoot, $target)
            ? $contents
            : $this->edit($target, static fn(): string => $target->editor->withEntry($contents, $entry));
        $hadEntry = $current instanceof McpServerEntry;
        $change = match (true) {
            !$existed => McpConfigChange::Created,
            $updated === $contents => McpConfigChange::Unchanged,
            !$hadEntry => McpConfigChange::Added,
            default => McpConfigChange::Updated,
        };

        if ($dryRun) {
            return $change;
        }

        $directory = dirname($path);
        $createdDirectory = !is_dir($directory);
        if ($change !== McpConfigChange::Unchanged) {
            AgentFileOperations::ensureDirectory($directory);
            AgentFileOperations::replace($path, $updated);
        }

        // Adding the entry describes the file as it is now. Over an existing
        // entry, an earlier record still knows what was there before it.
        $manifest = $this->manifest($projectRoot);
        if (!$hadEntry || !$manifest->mcpRecord($target->path) instanceof McpInstallRecord) {
            $this->saveManifest($projectRoot, $manifest->withMcp($target->path, new McpInstallRecord(
                createdFile: !$existed,
                createdContainer: !$existed || !$target->editor->hasContainer($contents),
                createdDirectory: $createdDirectory,
                createdEntry: !$hadEntry,
                emptyOriginal: $existed && $target->editor->isEmpty($contents) ? $contents : null,
            )));
        }

        return $change;
    }

    /**
     * Whether the manifest says an install put a `phel` entry in this file.
     */
    public function isRecorded(string $projectRoot, McpConfigTarget $target): bool
    {
        return $this->manifest($projectRoot)->mcpRecord($target->path) instanceof McpInstallRecord;
    }

    /**
     * Removes only the `phel` entry, plus whatever the install created to hold
     * it (the server map, the file, its directory) once nothing else is there.
     * An entry that was there before the install stays, unless $evenIfForeign
     * (the user passed `--mcp` to the uninstall).
     *
     * @throws UnsupportedMcpConfigException when the file cannot be edited safely
     */
    public function uninstall(string $projectRoot, McpConfigTarget $target, bool $dryRun, bool $evenIfForeign = false): McpConfigChange
    {
        $path = $projectRoot . '/' . $target->path;
        $manifest = $this->manifest($projectRoot);
        $recorded = $manifest->mcpRecord($target->path);
        $record = $recorded ?? new McpInstallRecord();

        $contents = is_file($path) ? $this->read($path) : '';
        $present = $contents !== '' && $this->edit($target, static fn(): ?McpServerEntry => $target->editor->read($contents)) instanceof McpServerEntry;

        $change = McpConfigChange::Absent;
        $remaining = $contents;
        if ($present && !$record->createdEntry && !$evenIfForeign) {
            $change = McpConfigChange::Kept;
        } elseif ($present) {
            $this->edit($target, static fn() => self::assertReplaceable($path));
            $remaining = $this->edit($target, static fn(): string => $target->editor->withoutEntry($contents, $record->createdContainer));
            if ($record->emptyOriginal !== null && $target->editor->isEmpty($remaining)) {
                $remaining = $record->emptyOriginal;
            }

            $change = $record->createdFile && $target->editor->isEmpty($remaining)
                ? McpConfigChange::Deleted
                : McpConfigChange::Removed;
        }

        if ($dryRun) {
            return $change;
        }

        if ($change === McpConfigChange::Deleted) {
            AgentFileOperations::delete($path);
            if ($record->createdDirectory && $this->isEmptyDirectory(dirname($path))) {
                AgentFileOperations::deleteDirectory(dirname($path));
            }
        } elseif ($change === McpConfigChange::Removed) {
            AgentFileOperations::replace($path, $remaining);
        }

        if ($recorded instanceof McpInstallRecord) {
            $this->saveManifest($projectRoot, $manifest->withoutMcp($target->path));
        }

        return $change;
    }

    /**
     * Null when the manifest records no install here: `--check` reports only
     * what it knows was installed.
     */
    public function status(string $projectRoot, McpConfigTarget $target): ?McpConfigStatus
    {
        if (!$this->isRecorded($projectRoot, $target)) {
            return null;
        }

        $path = $projectRoot . '/' . $target->path;
        if (!is_file($path)) {
            return McpConfigStatus::Missing;
        }

        try {
            $current = $target->editor->read($this->read($path));
        } catch (UnsupportedMcpConfigException) {
            return McpConfigStatus::Outdated;
        }

        if (!$current instanceof McpServerEntry) {
            return McpConfigStatus::Missing;
        }

        return $this->isAcceptable($current, $projectRoot, $target) ? McpConfigStatus::Current : McpConfigStatus::Outdated;
    }

    /**
     * Whether $current is an entry this project can keep: the one an install
     * writes, or, for a tool with a root variable, the plain one the
     * agnostic-ai pack writes (its candidates cannot name the variable).
     * Accepting it keeps `--mcp` from rewriting an entry agnostic-ai manages.
     */
    private function isAcceptable(?McpServerEntry $current, string $projectRoot, McpConfigTarget $target): bool
    {
        if (!$current instanceof McpServerEntry) {
            return false;
        }

        return $current->equals($this->entryFor($projectRoot, $target))
            || ($target->rootVariable !== null && $current->equals($this->launcher->resolve($projectRoot)));
    }

    /**
     * @template T
     *
     * @param callable():T $edit
     *
     * @return T
     */
    private function edit(McpConfigTarget $target, callable $edit): mixed
    {
        try {
            return $edit();
        } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
            throw new UnsupportedMcpConfigException(sprintf('Cannot edit %s: %s.', $target->path, $unsupportedMcpConfigException->getMessage()), 0, $unsupportedMcpConfigException);
        }
    }

    /**
     * Refuses, before anything is written, a config that replace() would not
     * update in place: a symlink to a missing file (the rename would put a
     * regular file where the link was) or a file or folder the user cannot
     * write.
     *
     * @throws UnsupportedMcpConfigException
     */
    private static function assertReplaceable(string $path): void
    {
        if (is_link($path) && !file_exists($path)) {
            throw new UnsupportedMcpConfigException('it is a symlink to a missing file');
        }

        if (file_exists($path) && !is_file($path)) {
            throw new UnsupportedMcpConfigException('it is not a regular file');
        }

        $resolved = realpath($path);
        if ($resolved !== false) {
            if (!is_writable($resolved) || !is_writable(dirname($resolved))) {
                throw new UnsupportedMcpConfigException('it is not writable');
            }

            return;
        }

        if (is_dir(dirname($path)) && !is_writable(dirname($path))) {
            throw new UnsupportedMcpConfigException('its folder is not writable');
        }
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException(sprintf('Cannot read file: %s', $path));
        }

        return $contents;
    }

    private function manifest(string $projectRoot): AgentDocsManifest
    {
        return $this->manifestStore->load($projectRoot . '/' . AgentInstaller::AGENTS_DIR) ?? AgentDocsManifest::empty();
    }

    private function saveManifest(string $projectRoot, AgentDocsManifest $manifest): void
    {
        $docsDir = $projectRoot . '/' . AgentInstaller::AGENTS_DIR;
        if ($manifest->version === '' && $manifest->files === [] && $manifest->mcp === []) {
            // Nothing left to account for: no manifest at all, as before an install.
            $this->manifestStore->delete($docsDir);
            if ($this->isEmptyDirectory($docsDir)) {
                AgentFileOperations::deleteDirectory($docsDir);
            }

            return;
        }

        $this->manifestStore->save($docsDir, $manifest);
    }

    private function isEmptyDirectory(string $dir): bool
    {
        return is_dir($dir) && scandir($dir) === ['.', '..'];
    }
}
