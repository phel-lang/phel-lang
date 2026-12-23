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
use Phel\Shared\PathContainment;
use RuntimeException;
use stdClass;

use function array_map;
use function basename;
use function clearstatcache;
use function dirname;
use function file_exists;
use function file_get_contents;
use function get_object_vars;
use function hash;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_readable;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function ksort;
use function realpath;
use function scandir;
use function sprintf;
use function stat;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * Registers and removes the `phel` MCP server in a tool's project config
 * (`agent-install --mcp`) and records in the install manifest what it
 * created, so `--uninstall` and `--check` touch only that.
 *
 * @internal
 */
final readonly class McpConfigInstaller
{
    /**
     * Where agnostic-ai 0.102.0 records what `packs apply` wrote, one JSON
     * file per pack, each `mcps` item with the file `path`, the server `name`
     * and the `hash` (sha256 of the entry as compact JSON with sorted keys).
     */
    private const string PACK_RECORDS = '.agnostic-ai/applied';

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
    public function install(string $projectRoot, McpConfigTarget $target, bool $dryRun, bool $force = false): McpConfigChange
    {
        $path = $projectRoot . '/' . $target->path;
        $this->edit($target, static fn() => self::assertReplaceable($path));
        $manifestPath = AgentInstaller::AGENTS_DIR . '/' . AgentManifestStore::FILENAME;
        try {
            self::assertReplaceable($projectRoot . '/' . $manifestPath);
        } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
            throw new UnsupportedMcpConfigException(sprintf('Cannot record the install in %s: %s.', $manifestPath, $unsupportedMcpConfigException->getMessage()), 0, $unsupportedMcpConfigException);
        }

        $existed = is_file($path);
        $contents = $existed ? $this->read($path) : '';
        $entry = $this->entryFor($projectRoot, $target);

        $current = $existed ? $this->edit($target, static fn(): ?McpServerEntry => $target->editor->read($contents)) : null;
        $isCurrent = $current instanceof McpServerEntry && $current->equals($entry);
        $isPackEntry = !$isCurrent && !$force && $this->isPackEntry($current, $projectRoot, $target);
        $updated = $isCurrent || $isPackEntry
            ? $contents
            : $this->edit($target, static fn(): string => $target->editor->withEntry($contents, $entry));
        $hadEntry = $current instanceof McpServerEntry;
        $change = match (true) {
            !$existed => McpConfigChange::Created,
            $isPackEntry => McpConfigChange::PackEntry,
            $updated === $contents => McpConfigChange::Unchanged,
            !$hadEntry => McpConfigChange::Added,
            default => McpConfigChange::Updated,
        };

        if ($dryRun) {
            return $change;
        }

        $directory = dirname($path);
        $createdDirectory = !is_dir($directory);
        if ($change !== McpConfigChange::Unchanged && $change !== McpConfigChange::PackEntry) {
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
     * An entry that was there before the install stays, and so does a file that
     * a link puts outside the project, unless $evenIfForeign (the user passed
     * `--mcp` to the uninstall).
     *
     * @throws UnsupportedMcpConfigException when the file cannot be edited safely
     */
    public function uninstall(string $projectRoot, McpConfigTarget $target, bool $dryRun, bool $evenIfForeign = false): McpConfigChange
    {
        $path = $projectRoot . '/' . $target->path;
        $manifest = $this->manifest($projectRoot);
        $record = $manifest->mcpRecord($target->path);
        $change = !$evenIfForeign && is_file($path) && !$this->isInProject($projectRoot, $path)
            ? McpConfigChange::Outside
            : $this->removeEntry($path, $target, $record ?? new McpInstallRecord(), $dryRun, $evenIfForeign);

        if (!$dryRun && $record instanceof McpInstallRecord) {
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

        if ($this->readError($projectRoot, $target) !== null) {
            return McpConfigStatus::Unreadable;
        }

        $current = $target->editor->read($this->read($path));
        if (!$current instanceof McpServerEntry) {
            return McpConfigStatus::Missing;
        }

        return match (true) {
            $current->equals($this->entryFor($projectRoot, $target)) => McpConfigStatus::Current,
            $this->isPackEntry($current, $projectRoot, $target) => McpConfigStatus::PackEntry,
            default => McpConfigStatus::Outdated,
        };
    }

    /**
     * Why the file cannot be read as a tool config, or null when it can (or
     * does not exist).
     */
    public function readError(string $projectRoot, McpConfigTarget $target): ?string
    {
        $path = $projectRoot . '/' . $target->path;
        if (!is_file($path) || !is_readable($path)) {
            return is_file($path) ? 'it is not readable' : null;
        }

        try {
            $target->editor->read($this->read($path));
        } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
            return $unsupportedMcpConfigException->getMessage();
        }

        return null;
    }

    /**
     * Whether the file holds the plain entry an agnostic-ai pack recorded.
     */
    public function hasPackEntry(string $projectRoot, McpConfigTarget $target): bool
    {
        if ($this->readError($projectRoot, $target) !== null || !is_file($projectRoot . '/' . $target->path)) {
            return false;
        }

        return $this->isPackEntry($target->editor->read($this->read($projectRoot . '/' . $target->path)), $projectRoot, $target);
    }

    /**
     * For a tool with a root variable, the plain `php vendor/bin/phel mcp`
     * entry the agnostic-ai pack writes (a pack candidate cannot root its
     * args for one tool). Kept only when agnostic-ai recorded writing exactly
     * that entry; any other plain entry is outdated.
     */
    private function isPackEntry(?McpServerEntry $current, string $projectRoot, McpConfigTarget $target): bool
    {
        $plain = $this->launcher->resolve($projectRoot);
        if ($target->rootVariable === null || !$current instanceof McpServerEntry || !$current->equals($plain)) {
            return false;
        }

        $config = json_decode($this->read($projectRoot . '/' . $target->path));
        $records = $projectRoot . '/' . self::PACK_RECORDS;
        $names = is_dir($records) ? (scandir($records) ?: []) : [];
        foreach ($names as $name) {
            if (!str_ends_with($name, '.json')) {
                continue;
            }

            $file = $records . '/' . $name;
            $record = is_file($file) && is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($record) || !is_array($record['mcps'] ?? null)) {
                continue;
            }

            foreach ($record['mcps'] as $mcp) {
                if (is_array($mcp)
                    && ($mcp['path'] ?? null) === $target->path
                    && ($mcp['name'] ?? null) === McpServerEntry::NAME
                    && is_string($mcp['container'] ?? null)
                    && ($mcp['hash'] ?? null) === $this->packHash($this->member($this->member($config, $mcp['container']), McpServerEntry::NAME))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The hash agnostic-ai records for an entry: sha256 of its compact JSON
     * with keys sorted at every level. Null for no entry.
     */
    private function packHash(mixed $entry): ?string
    {
        if (!$entry instanceof stdClass) {
            return null;
        }

        return hash('sha256', json_encode(self::sortedKeys($entry), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function member(mixed $object, string $key): mixed
    {
        return $object instanceof stdClass ? (get_object_vars($object)[$key] ?? null) : null;
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sortedKeys(...), $value);
        }

        if (!$value instanceof stdClass) {
            return $value;
        }

        $members = get_object_vars($value);
        ksort($members, SORT_STRING);

        return (object) array_map(self::sortedKeys(...), $members);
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
        if (self::isDanglingLink($path)) {
            throw new UnsupportedMcpConfigException('it is a symlink to a missing file');
        }

        if (file_exists($path) && !is_file($path)) {
            throw new UnsupportedMcpConfigException('it is not a regular file');
        }

        $ancestor = dirname($path);
        while (!file_exists($ancestor) && dirname($ancestor) !== $ancestor) {
            $ancestor = dirname($ancestor);
        }

        if (!is_dir($ancestor)) {
            throw new UnsupportedMcpConfigException(sprintf('%s is a file, not a folder', basename($ancestor)));
        }

        $resolved = realpath($path);
        if ($resolved !== false) {
            if (!is_readable($resolved)) {
                throw new UnsupportedMcpConfigException('it is not readable');
            }

            if (!is_writable($resolved) || !is_writable(dirname($resolved))) {
                throw new UnsupportedMcpConfigException('it is not writable');
            }

            return;
        }

        if (is_dir(dirname($path)) && !is_writable(dirname($path))) {
            throw new UnsupportedMcpConfigException('its folder is not writable');
        }
    }

    private static function isDanglingLink(string $path): bool
    {
        if (!is_link($path)) {
            return false;
        }

        clearstatcache(true, $path);
        $stat = @stat($path);

        // On Windows stat() succeeds for a link to a missing file but reports no file type.
        return $stat === false || ($stat['mode'] & 0o170000) === 0;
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
        $this->manifestStore->save($projectRoot . '/' . AgentInstaller::AGENTS_DIR, $manifest);
    }

    private function isInProject(string $projectRoot, string $path): bool
    {
        return new PathContainment()->isUnder((string) realpath($path), (string) realpath($projectRoot));
    }

    /**
     * @throws UnsupportedMcpConfigException when the file cannot be edited safely
     */
    private function removeEntry(string $path, McpConfigTarget $target, McpInstallRecord $record, bool $dryRun, bool $evenIfForeign): McpConfigChange
    {
        if (is_file($path) && !is_readable($path)) {
            throw new UnsupportedMcpConfigException(sprintf('Cannot edit %s: it is not readable.', $target->path));
        }

        $contents = is_file($path) ? $this->read($path) : '';
        $present = $contents !== '' && $this->edit($target, static fn(): ?McpServerEntry => $target->editor->read($contents)) instanceof McpServerEntry;

        $change = McpConfigChange::Absent;
        $remaining = $contents;
        if ($present && !$record->createdEntry && !$evenIfForeign) {
            $change = McpConfigChange::Kept;
        } elseif ($present) {
            $this->edit($target, static fn() => self::assertReplaceable($path));
            $remaining = $this->edit($target, static fn(): string => $target->editor->withoutEntry($contents, $record->createdContainer));
            if ($record->emptyOriginal !== null && $target->editor->isEmpty($remaining) && $this->isEmptyConfig($target, $record->emptyOriginal)) {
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
            if ($record->createdDirectory) {
                AgentFileOperations::deleteEmptyDirectory(dirname($path));
            }
        } elseif ($change === McpConfigChange::Removed) {
            AgentFileOperations::replace($path, $remaining);
        }

        return $change;
    }

    /**
     * False for a text no editor can read: the record comes with the repository,
     * so it can hold anything.
     */
    private function isEmptyConfig(McpConfigTarget $target, string $contents): bool
    {
        try {
            return $target->editor->isEmpty($contents);
        } catch (UnsupportedMcpConfigException) {
            return false;
        }
    }
}
