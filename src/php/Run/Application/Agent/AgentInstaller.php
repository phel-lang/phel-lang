<?php

declare(strict_types=1);

namespace Phel\Run\Application\Agent;

use Phel\Run\Domain\Agent\AgentDocsManifest;
use Phel\Run\Domain\Agent\AgentDocsRemoval;
use Phel\Run\Domain\Agent\AgentDocsSyncResult;
use Phel\Run\Domain\Agent\AgentPlatform;
use Phel\Run\Domain\Agent\UnrecordedSkills;
use RuntimeException;

use function dirname;
use function is_file;
use function is_link;
use function sprintf;
use function trim;

/**
 * Filesystem work behind `agent-install`: copy/remove a per-platform skill
 * file and the shared `.agents/` docs tree. Pure orchestration with no console
 * dependency, so it can be unit-tested directly; the command renders the
 * outcome it returns.
 *
 * @internal
 */
final readonly class AgentInstaller
{
    public const string UNINSTALL_RESTORED = 'restored';

    public const string UNINSTALL_REMOVED = 'removed';

    public const string UNINSTALL_ABSENT = 'absent';

    public const string UNINSTALL_CHANGED = 'changed';

    public const string AGENTS_DIR = '.agents';

    public const string BACKUP_SUFFIX = '.pre-phel.bak';

    private const string VERSION_FILE = 'VERSION';

    /**
     * How far up from this file to look for `resources/agents/`. The distance
     * differs by install layout (this repo's own checkout, a Composer
     * dependency under `vendor/`, a nested workspace), so walk instead of
     * guessing a level.
     */
    private const int MAX_SOURCE_ROOT_LEVELS = 8;

    /**
     * @param string|null $searchFrom where the walk up to `resources/agents/` starts; this folder by default
     */
    public function __construct(
        private AgentDocsSynchronizer $synchronizer = new AgentDocsSynchronizer(),
        private ?string $searchFrom = null,
        private AgentManifestStore $manifestStore = new AgentManifestStore(),
    ) {}

    /**
     * The bundled `resources/agents/` directory, or null when this `phel`
     * has none.
     */
    public function findSourceRoot(): ?string
    {
        $from = $this->searchFrom ?? __DIR__;
        for ($levels = 1; $levels <= self::MAX_SOURCE_ROOT_LEVELS; ++$levels) {
            $candidate = dirname($from, $levels) . '/resources/agents';
            if (is_file($candidate . '/' . self::VERSION_FILE)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Locate the bundled `resources/agents/` directory.
     */
    public function locateSourceRoot(): string
    {
        $sourceRoot = $this->findSourceRoot();
        if ($sourceRoot !== null) {
            return $sourceRoot;
        }

        throw new RuntimeException(
            'Cannot locate bundled resources/agents/ directory. '
            . 'This Phel install is incomplete: reinstall it, or download phel.phar again.',
        );
    }

    /**
     * Writes the platform's skill file into the project. What is there already
     * is put aside first, unless an install wrote it or $force is set. Returns
     * the path of that backup.
     */
    public function installSkill(string $sourceRoot, string $projectRoot, AgentPlatform $platform, bool $force): ?string
    {
        $src = $sourceRoot . '/' . $platform->source;
        $dst = $projectRoot . '/' . $platform->target;

        $hash = AgentFileOperations::hash($src);
        if ($hash === null) {
            throw new RuntimeException(sprintf('Source skill file not found: %s', $src));
        }

        // Either can fail, so both come before the first change.
        AgentFileOperations::ensureDirectory($projectRoot . '/' . self::AGENTS_DIR);
        AgentFileOperations::ensureDirectory(dirname($dst));

        $backup = $this->skillBackup($sourceRoot, $projectRoot, $platform, $force);
        if ($backup !== null) {
            AgentFileOperations::rename($dst, $backup);
        }

        AgentFileOperations::copy($src, $dst);
        $this->manifestStore->save($projectRoot . '/' . self::AGENTS_DIR, $this->manifest($projectRoot)->withSkill($platform->target, $hash));

        return $backup;
    }

    /**
     * Where `installSkill()` puts the file that is there now, or null when it
     * puts none aside.
     */
    public function skillBackup(string $sourceRoot, string $projectRoot, AgentPlatform $platform, bool $force): ?string
    {
        $dst = $projectRoot . '/' . $platform->target;

        return $force || !$this->isPresent($dst) || $this->isAsInstalled($sourceRoot, $projectRoot, $platform)
            ? null
            : AgentFileOperations::freeBackupName($dst);
    }

    /**
     * Whether the skill file of an install is there, changed since or not.
     */
    public function hasSkill(?string $sourceRoot, string $projectRoot, AgentPlatform $platform): bool
    {
        return $this->isPresent($projectRoot . '/' . $platform->target)
            && (isset($this->manifest($projectRoot)->skills[$platform->target]) || $this->isAsInstalled($sourceRoot, $projectRoot, $platform));
    }

    /**
     * What `uninstallSkill()` would do.
     *
     * @return self::UNINSTALL_* whether the skill would be restored from backup,
     *                           plainly removed, was not installed, or is not as
     *                           an install wrote it
     */
    public function uninstallPlan(?string $sourceRoot, string $projectRoot, AgentPlatform $platform): string
    {
        $dst = $projectRoot . '/' . $platform->target;
        $backup = $dst . self::BACKUP_SUFFIX;

        return match (true) {
            !$this->isPresent($dst) => self::UNINSTALL_ABSENT,
            !$this->isAsInstalled($sourceRoot, $projectRoot, $platform) => self::UNINSTALL_CHANGED,
            $this->isPresent($backup) && !$this->isUnrecordedSkill($backup) => self::UNINSTALL_RESTORED,
            default => self::UNINSTALL_REMOVED,
        };
    }

    /**
     * The backups beside the skill file that stay after an uninstall.
     *
     * @param self::UNINSTALL_* $outcome
     *
     * @return list<string>
     */
    public function remainingBackups(string $projectRoot, AgentPlatform $platform, string $outcome): array
    {
        $dst = $projectRoot . '/' . $platform->target;
        $first = $dst . self::BACKUP_SUFFIX;
        $usesFirst = $outcome === self::UNINSTALL_RESTORED || $outcome === self::UNINSTALL_REMOVED;

        $backups = [];
        foreach (is_dir(dirname($dst)) ? (scandir(dirname($dst)) ?: []) : [] as $name) {
            $path = dirname($dst) . '/' . $name;
            if (str_starts_with($path, $first) && (!$usesFirst || $path !== $first)) {
                $backups[] = $path;
            }
        }

        return $backups;
    }

    /**
     * @return self::UNINSTALL_*
     */
    public function uninstallSkill(?string $sourceRoot, string $projectRoot, AgentPlatform $platform): string
    {
        $dst = $projectRoot . '/' . $platform->target;
        $backup = $dst . self::BACKUP_SUFFIX;
        $plan = $this->uninstallPlan($sourceRoot, $projectRoot, $platform);
        if ($plan === self::UNINSTALL_RESTORED || $plan === self::UNINSTALL_REMOVED) {
            AgentFileOperations::delete($dst);
        }

        if ($plan === self::UNINSTALL_RESTORED) {
            AgentFileOperations::rename($backup, $dst);
        } elseif ($plan === self::UNINSTALL_REMOVED && $this->isPresent($backup)) {
            AgentFileOperations::delete($backup);
        }

        $manifest = $this->manifest($projectRoot);
        if (isset($manifest->skills[$platform->target])) {
            $this->manifestStore->save($projectRoot . '/' . self::AGENTS_DIR, $manifest->withoutSkill($platform->target));
        }

        return $plan;
    }

    /**
     * Bring `.agents/` in line with the bundled tree, file by file. Writes only
     * what is new or stale and never overwrites a local edit unless $force, in
     * which case the edit is backed up first.
     *
     * $dryRun computes the same plan and writes nothing.
     */
    public function syncDocs(
        string $sourceRoot,
        string $projectRoot,
        bool $force,
        bool $withExamples,
        bool $dryRun = false,
    ): AgentDocsSyncResult {
        return $this->synchronizer->sync(
            $sourceRoot,
            $projectRoot . '/' . self::AGENTS_DIR,
            $this->bundledDocsVersion($sourceRoot),
            $force,
            $withExamples,
            $dryRun,
        );
    }

    /**
     * What `removeDocs()` would do to `.agents/`.
     */
    public function docsRemovalPlan(string $projectRoot): AgentDocsRemoval
    {
        return $this->synchronizer->planRemoval($projectRoot . '/' . self::AGENTS_DIR);
    }

    public function removeDocs(string $projectRoot, AgentDocsRemoval $plan): void
    {
        $this->synchronizer->remove($projectRoot . '/' . self::AGENTS_DIR, $plan);
    }

    /**
     * The docs version recorded in the project, or null when `.agents/` was
     * never installed by a release that writes a manifest.
     */
    public function installedDocsVersion(string $projectRoot): ?string
    {
        return $this->synchronizer->installedVersion($projectRoot . '/' . self::AGENTS_DIR);
    }

    public function bundledDocsVersion(string $sourceRoot): string
    {
        $raw = @file_get_contents($sourceRoot . '/' . self::VERSION_FILE);

        return $raw === false ? '' : trim($raw);
    }

    /**
     * Whether the skill file is what an install wrote: the one on record, the
     * one this Phel ships, or one of a release that kept no record.
     */
    private function isAsInstalled(?string $sourceRoot, string $projectRoot, AgentPlatform $platform): bool
    {
        $dst = $projectRoot . '/' . $platform->target;
        $hash = AgentFileOperations::hash($dst);
        if ($hash === null) {
            return false;
        }

        return $hash === ($this->manifest($projectRoot)->skills[$platform->target] ?? null)
            || ($sourceRoot !== null && $hash === AgentFileOperations::hash($sourceRoot . '/' . $platform->source))
            || $this->isUnrecordedSkill($dst);
    }

    /**
     * True for a backup too: 1.0.0 and older put their own file aside when they
     * ran a second time.
     */
    private function isUnrecordedSkill(string $path): bool
    {
        $hash = AgentFileOperations::hash($path);

        return $hash !== null && UnrecordedSkills::has($hash);
    }

    /**
     * True for a link to a missing file too, which is_file() does not see.
     */
    private function isPresent(string $path): bool
    {
        return is_file($path) || is_link($path);
    }

    private function manifest(string $projectRoot): AgentDocsManifest
    {
        return $this->manifestStore->load($projectRoot . '/' . self::AGENTS_DIR) ?? AgentDocsManifest::empty();
    }
}
