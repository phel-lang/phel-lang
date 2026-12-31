<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Phar;
use Phel\Run\Application\Agent\AgentFileOperations;
use Phel\Run\Application\Agent\AgentInstaller;
use Phel\Run\Application\Agent\AgentPlatformDetector;
use Phel\Run\Application\Agent\McpConfigInstaller;
use Phel\Run\Domain\Agent\AgentDocsRemoval;
use Phel\Run\Domain\Agent\AgentPlatform;
use Phel\Run\Domain\Agent\AgentPlatformRegistry;
use Phel\Run\Domain\Agent\McpConfigChange;
use Phel\Run\Domain\Agent\McpConfigStatus;
use Phel\Run\Domain\Agent\McpConfigTarget;
use Phel\Run\Domain\Agent\UnsupportedMcpConfigException;
use Phel\Run\Domain\Init\PhelLauncher;
use Phel\Shared\StandardError;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function getenv;
use function implode;
use function in_array;
use function is_file;
use function is_string;
use function sprintf;
use function ucfirst;

/**
 * @internal
 */
final class AgentInstallCommand extends Command
{
    /** Tools with no MCP server support agent-install could point at. */
    private const array NO_MCP_SUPPORT = ['aider'];

    private const string ARG_PLATFORM = 'platform';

    private const string OPT_ALL = 'all';

    private const string OPT_AUTO = 'auto';

    private const string OPT_NO_DOCS = 'no-docs';

    private const string OPT_WITH_EXAMPLES = 'with-examples';

    private const string OPT_FORCE = 'force';

    private const string OPT_DRY_RUN = 'dry-run';

    private const string OPT_UNINSTALL = 'uninstall';

    private const string OPT_CHECK = 'check';

    private const string OPT_MCP = 'mcp';

    private readonly AgentPlatformRegistry $registry;

    private readonly AgentInstaller $installer;

    private readonly McpConfigInstaller $mcpInstaller;

    public function __construct(?AgentInstaller $installer = null)
    {
        $this->registry = new AgentPlatformRegistry();
        $this->installer = $installer ?? new AgentInstaller();
        $this->mcpInstaller = new McpConfigInstaller();
        parent::__construct();
    }

    protected function configure(): void
    {
        $platformList = implode(', ', $this->registry->keys());

        $this->setName('agent-install')
            ->setDescription('Install agent skill files (Claude, Cursor, Codex, Gemini, Copilot, Aider) into the current project')
            ->setHelp(<<<HELP
Copies a per-platform skill file plus a shared <comment>.agents/</comment> docs tree
(rules, recipes, quick-syntax reference) into the current project. Example
projects are excluded by default; pass <comment>--with-examples</comment> to include them.

The docs tree syncs incrementally: re-running writes only what is new or has
changed upstream, and leaves any file you edited since the last install exactly
as it is. <comment>--force</comment> overwrites those too, backing each one up first.

<info>Common uses:</info>
  <comment>phel agent-install --auto</comment>             Install for agents detected in this project
  <comment>phel agent-install claude</comment>             Install only the Claude skill + docs
  <comment>phel agent-install claude --mcp</comment>       Also register the phel mcp server in .mcp.json
  <comment>phel agent-install --all --force</comment>      Reinstall every platform, overwriting
  <comment>phel agent-install claude --uninstall</comment> Remove the Claude skill (restore backup)
  <comment>phel agent-install --check</comment>            Report docs version drift; exit 1 when stale

Existing skill files are backed up to <comment>.pre-phel.bak</comment> unless <comment>--force</comment> is used.

<comment>--mcp</comment> adds a <comment>phel</comment> server that runs the experimental <comment>phel mcp</comment> to the
project config of claude (<comment>.mcp.json</comment>), codex (<comment>.codex/config.toml</comment>) and
cursor (<comment>.cursor/mcp.json</comment>), and keeps everything else in the file as written.
Its <comment>eval</comment> and <comment>test</comment> tools run project code. <comment>--uninstall</comment> removes the entry again.
HELP)
            ->addArgument(self::ARG_PLATFORM, InputArgument::OPTIONAL, sprintf('Platform: %s', $platformList))
            ->addOption(self::OPT_ALL, null, InputOption::VALUE_NONE, 'Install for every supported platform')
            ->addOption(self::OPT_AUTO, null, InputOption::VALUE_NONE, 'Install only for agents detected in this project (.claude/, .cursor/, AGENTS.md, ...)')
            ->addOption(self::OPT_NO_DOCS, null, InputOption::VALUE_NONE, 'Skip copying the .agents/ docs tree (copied by default)')
            ->addOption(self::OPT_WITH_EXAMPLES, null, InputOption::VALUE_NONE, 'Include example projects in .agents/examples/ (excluded by default)')
            ->addOption(self::OPT_FORCE, null, InputOption::VALUE_NONE, 'Overwrite the skill file without a ' . AgentFileOperations::BACKUP_SUFFIX . ' backup, and overwrite locally modified docs (backing those up)')
            ->addOption(self::OPT_DRY_RUN, null, InputOption::VALUE_NONE, 'Print what would be written without changing files')
            ->addOption(self::OPT_UNINSTALL, null, InputOption::VALUE_NONE, 'Remove installed skill file(s); restores ' . AgentFileOperations::BACKUP_SUFFIX . ' if present')
            ->addOption(self::OPT_CHECK, null, InputOption::VALUE_NONE, 'Report the installed docs version against the bundled one; exit 1 when they differ')
            ->addOption(self::OPT_MCP, null, InputOption::VALUE_NONE, 'Also register the phel mcp server in the project config of claude (.mcp.json), codex (.codex/config.toml) and cursor (.cursor/mcp.json)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectRoot = (string) getcwd();

        if ((bool) $input->getOption(self::OPT_CHECK)) {
            return $this->renderCheck($output, $this->installer->findSourceRoot(), $projectRoot);
        }

        $platforms = $this->selectPlatforms($input, $output);
        if ($platforms === null) {
            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption(self::OPT_DRY_RUN);
        $force = (bool) $input->getOption(self::OPT_FORCE);
        $copyDocs = !(bool) $input->getOption(self::OPT_NO_DOCS);
        $withExamples = (bool) $input->getOption(self::OPT_WITH_EXAMPLES);
        $mcp = (bool) $input->getOption(self::OPT_MCP);

        if (!$copyDocs && $withExamples) {
            $output->writeln('<comment>--with-examples ignored: --no-docs disables the docs tree entirely.</comment>');
            $withExamples = false;
        }

        $uninstall = (bool) $input->getOption(self::OPT_UNINSTALL);

        // An install without the skills and docs can still write the --mcp
        // entries; anything else stops.
        $sourceRoot = $this->installer->findSourceRoot();
        if (!$uninstall && $sourceRoot === null && !$mcp) {
            $this->installer->locateSourceRoot();
        }

        $mcpTargets = $this->mcpTargets($platforms, $projectRoot, $uninstall, $mcp);
        if (!$this->mcpTargetsAreEditable($output, $projectRoot, $mcpTargets, $uninstall, $mcp)) {
            return Command::INVALID;
        }

        if ($uninstall) {
            // Planned before anything goes: the first removal can take the record away.
            $docs = $this->installer->docsRemovalPlan($projectRoot);
            $docsUsers = array_filter(
                array_diff($this->registry->keys(), $platforms),
                fn(string $key): bool => $this->installer->hasSkill($sourceRoot, $projectRoot, $this->registry->get($key)),
            );
            foreach ($platforms as $platformKey) {
                $platform = $this->registry->get($platformKey);
                $this->renderUninstall($output, $sourceRoot, $projectRoot, $platform, $dryRun);
                if (isset($mcpTargets[$platformKey])) {
                    $this->renderMcpUninstall($output, $projectRoot, $platform, $mcpTargets[$platformKey], $dryRun, $mcp);
                }
            }

            if ($copyDocs && $docs->isKnown && $docsUsers !== []) {
                $output->writeln(sprintf('%s<comment>Kept the docs in %s/ for the other skill files: %s.</comment>', $dryRun ? '[dry-run] ' : '', AgentInstaller::AGENTS_DIR, implode(', ', $docsUsers)));
            } elseif ($copyDocs) {
                $this->renderRemoveDocs($output, $projectRoot, $docs, $dryRun);
            }

            return Command::SUCCESS;
        }

        if ($sourceRoot === null) {
            $output->writeln('<comment>This phel has no skills or docs; only the MCP entries are written. Reinstall Phel for the rest.</comment>');
        }

        foreach ($platforms as $platformKey) {
            $platform = $this->registry->get($platformKey);
            if ($sourceRoot !== null) {
                $this->renderInstall($output, $sourceRoot, $projectRoot, $platform, $force, $dryRun);
            }

            if ($mcp) {
                $this->renderMcpInstall($output, $projectRoot, $platform, $dryRun, $force);
            }
        }

        if ($copyDocs && $sourceRoot !== null) {
            $this->renderSyncDocs($output, $sourceRoot, $projectRoot, $force, $dryRun, $withExamples);
        }

        if (!$dryRun) {
            $output->writeln('');
            $output->writeln('<info>Done.</info>');

            if (PhelLauncher::fromPharPath(Phar::running(false), (string) getenv('PATH'))->hasShellCompletion($projectRoot)) {
                ShellCompletionTip::writeTo($output);
            }
        }

        return Command::SUCCESS;
    }

    /**
     * The tool configs this run edits, by platform key. An uninstall also
     * takes a recorded entry without --mcp, so it leaves no server behind
     * that an install added.
     *
     * @param list<string> $platforms
     *
     * @return array<string, McpConfigTarget>
     */
    private function mcpTargets(array $platforms, string $projectRoot, bool $uninstall, bool $mcp): array
    {
        $targets = [];
        foreach ($platforms as $platformKey) {
            $target = $this->registry->get($platformKey)->mcp;
            if (!$target instanceof McpConfigTarget) {
                continue;
            }

            if ($mcp || ($uninstall && $this->mcpInstaller->isRecorded($projectRoot, $target))) {
                $targets[$platformKey] = $target;
            }
        }

        return $targets;
    }

    /**
     * Tries every edit before writing anything, so a file that cannot be
     * edited safely stops the run (exit 2) with nothing changed.
     *
     * @param array<string, McpConfigTarget> $targets
     */
    private function mcpTargetsAreEditable(OutputInterface $output, string $projectRoot, array $targets, bool $uninstall, bool $mcp): bool
    {
        $editable = true;
        $stderr = StandardError::of($output);
        foreach ($targets as $target) {
            try {
                if ($uninstall) {
                    $this->mcpInstaller->uninstall($projectRoot, $target, true, $mcp);
                } else {
                    $this->mcpInstaller->install($projectRoot, $target, true);
                }
            } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
                $editable = false;
                $stderr->writeln(sprintf('<error>%s</error>', $unsupportedMcpConfigException->getMessage()));
                $stderr->writeln($uninstall
                    ? 'Remove its phel server by hand.'
                    : sprintf('Add a server named phel that runs `%s` to it by hand.', $this->mcpInstaller->entryFor($projectRoot, $target)->commandLine()));
            }
        }

        if (!$editable) {
            $stderr->writeln('Nothing was changed.');
        }

        return $editable;
    }

    private function renderInstall(OutputInterface $output, string $sourceRoot, string $projectRoot, AgentPlatform $platform, bool $force, bool $dryRun): void
    {
        $dst = $projectRoot . '/' . $platform->target;
        $backup = $dryRun
            ? $this->installer->skillBackup($sourceRoot, $projectRoot, $platform, $force)
            : $this->installer->installSkill($sourceRoot, $projectRoot, $platform, $force);

        if ($backup !== null) {
            $output->writeln(sprintf('%sBacked up existing -> %s', $dryRun ? '[dry-run] ' : '', $backup));
        }

        $output->writeln($dryRun
            ? sprintf('[dry-run] %s -> %s', $sourceRoot . '/' . $platform->source, $dst)
            : sprintf('<info>Installed</info> %s skill: %s', $platform->key, $dst));
    }

    private function renderMcpInstall(OutputInterface $output, string $projectRoot, AgentPlatform $platform, bool $dryRun, bool $force): void
    {
        $target = $platform->mcp;
        $entry = $this->mcpInstaller->entryFor($projectRoot, $target);
        if (!$target instanceof McpConfigTarget) {
            $output->writeln(in_array($platform->key, self::NO_MCP_SUPPORT, true)
                ? sprintf('<comment>%s gets no MCP server: agent-install knows no MCP config for it.</comment>', $platform->key)
                : sprintf(
                    '<comment>%s has no project MCP config agent-install writes; to use the tools, register `%s` in its settings.</comment>',
                    $platform->key,
                    $entry->commandLine(),
                ));

            return;
        }

        $replacesPackEntry = $force && $this->mcpInstaller->hasPackEntry($projectRoot, $target);
        $change = $this->mcpInstaller->install($projectRoot, $target, $dryRun, $force);

        if ($change === McpConfigChange::PackEntry) {
            $output->writeln(sprintf(
                '%sKept the phel MCP server agnostic-ai wrote in %s: %s. It works only when %s starts it in the project root; --force replaces it.',
                $dryRun ? '[dry-run] ' : '',
                $target->path,
                $this->mcpInstaller->entryFor($projectRoot)->commandLine(),
                ucfirst($platform->key),
            ));

            return;
        }

        $message = match ($change) {
            McpConfigChange::Created => 'Created %s with the phel MCP server',
            McpConfigChange::Added => 'Added the phel MCP server to %s',
            McpConfigChange::Updated => 'Updated the phel MCP server in %s',
            default => 'The phel MCP server in %s is up to date',
        };

        $output->writeln(sprintf(
            '%s<info>%s</info>: %s',
            $dryRun ? '[dry-run] ' : '',
            sprintf($message, $target->path),
            $entry->commandLine(),
        ));

        if ($replacesPackEntry) {
            $output->writeln('  <comment>That replaced the entry agnostic-ai wrote: `agnostic-ai packs apply` now reports a conflict on it.</comment>');
        }

        if ($entry->isMachineSpecific()) {
            $output->writeln('  <comment>That path works on this machine only; teammates need their own entry, so keep the file out of version control.</comment>');
        }

        if (!$dryRun && $target->note !== '') {
            $output->writeln(sprintf('  <comment>%s</comment>', $target->note));
        }
    }

    private function renderUninstall(OutputInterface $output, ?string $sourceRoot, string $projectRoot, AgentPlatform $platform, bool $dryRun): void
    {
        $dst = $projectRoot . '/' . $platform->target;
        $outcome = $dryRun
            ? $this->installer->uninstallPlan($sourceRoot, $projectRoot, $platform)
            : $this->installer->uninstallSkill($sourceRoot, $projectRoot, $platform);

        $prefix = $dryRun ? '[dry-run] ' : '';
        $output->writeln(match ($outcome) {
            AgentInstaller::UNINSTALL_ABSENT => sprintf('  %-8s not installed; skip', $platform->key),
            AgentInstaller::UNINSTALL_CHANGED => sprintf('%s<comment>Kept %s: it has changed since the install, or Phel did not write it. Delete it yourself if you do not need it.</comment>', $prefix, $dst),
            AgentInstaller::UNINSTALL_RESTORED => sprintf('%s<info>Removed</info> %s skill and restored your backup: %s', $prefix, $platform->key, $dst),
            AgentInstaller::UNINSTALL_REMOVED => sprintf('%s<info>Removed</info> %s skill: %s', $prefix, $platform->key, $dst),
        });

        foreach ($this->installer->remainingBackups($projectRoot, $platform, $outcome) as $backup) {
            $output->writeln(sprintf('%s  An earlier version stays in %s', $prefix, $backup));
        }
    }

    private function renderMcpUninstall(OutputInterface $output, string $projectRoot, AgentPlatform $platform, McpConfigTarget $target, bool $dryRun, bool $mcp): void
    {
        $change = $this->mcpInstaller->uninstall($projectRoot, $target, $dryRun, $mcp);

        $prefix = $dryRun ? '[dry-run] ' : '';
        match ($change) {
            McpConfigChange::Deleted => $output->writeln(sprintf('%s<info>Removed</info> %s (it held only the phel MCP server)', $prefix, $target->path)),
            McpConfigChange::Removed => $output->writeln(sprintf('%s<info>Removed</info> the phel MCP server from %s', $prefix, $target->path)),
            McpConfigChange::Kept => $output->writeln(sprintf('%sKept the phel MCP server in %s: a phel entry was there before agent-install --mcp updated it. Add --mcp to remove it too.', $prefix, $target->path)),
            McpConfigChange::Outside => $output->writeln(sprintf('%sKept %s as it is: a link puts it outside this project. Add --mcp to remove a phel server from it.', $prefix, $target->path)),
            default => $output->writeln(sprintf('  %-8s no phel MCP server in %s; skip', $platform->key, $target->path)),
        };
    }

    /**
     * Report install state and docs version drift without writing anything, so
     * CI can gate on "your `.agents/` is behind the phel-lang you installed".
     */
    private function renderCheck(OutputInterface $output, ?string $sourceRoot, string $projectRoot): int
    {
        if ($sourceRoot === null) {
            $output->writeln('<comment>This phel has no skills or docs; only the MCP entries are checked.</comment>');

            return $this->renderMcpCheck($output, $projectRoot) ? Command::FAILURE : Command::SUCCESS;
        }

        $bundled = $this->installer->bundledDocsVersion($sourceRoot);
        $installed = $this->installer->installedDocsVersion($projectRoot);

        foreach ($this->registry->keys() as $key) {
            $target = $this->registry->get($key)->target;
            $output->writeln(sprintf(
                '  %-8s %s %s',
                $key,
                is_file($projectRoot . '/' . $target) ? '<info>installed</info>' : 'absent   ',
                $target,
            ));
        }

        $mcpStale = $this->renderMcpCheck($output, $projectRoot);

        if ($installed === null) {
            $output->writeln(sprintf('<comment>No .agents/ docs installed (bundled: %s).</comment>', $bundled));
            $output->writeln('Run <comment>phel agent-install --auto</comment> to install them.');
            return Command::FAILURE;
        }

        if ($installed !== $bundled) {
            $output->writeln(sprintf('<comment>Docs are stale: installed %s, bundled %s.</comment>', $installed, $bundled));
            $output->writeln('Run <comment>phel agent-install</comment> again to sync the changed files.');
            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Docs are up to date</info> (%s).', $installed));

        return $mcpStale ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * One line per MCP entry the manifest says was installed; nothing for one
     * it does not know about. Returns true when an entry is missing or
     * outdated.
     */
    private function renderMcpCheck(OutputInterface $output, string $projectRoot): bool
    {
        $stale = false;
        foreach ($this->registry->all() as $key => $platform) {
            if (!$platform->mcp instanceof McpConfigTarget) {
                continue;
            }

            $status = $this->mcpInstaller->status($projectRoot, $platform->mcp);
            if (!$status instanceof McpConfigStatus) {
                continue;
            }

            $output->writeln(sprintf('  %-8s %s %s', $key, match ($status) {
                McpConfigStatus::Current => '<info>mcp ok</info>   ',
                McpConfigStatus::PackEntry => '<info>mcp ok</info>   ',
                McpConfigStatus::Missing => '<comment>mcp gone</comment> ',
                McpConfigStatus::Outdated => '<comment>mcp stale</comment>',
                McpConfigStatus::Unreadable => '<comment>mcp broken</comment>',
            }, $platform->mcp->path . ($status === McpConfigStatus::PackEntry
                ? sprintf(' (pack entry: needs %s opened at the project root)', ucfirst($key))
                : '')));

            if ($status === McpConfigStatus::Unreadable) {
                $stale = true;
                $output->writeln(sprintf('  Fix %s by hand: %s.', $platform->mcp->path, (string) $this->mcpInstaller->readError($projectRoot, $platform->mcp)));
            } elseif ($status === McpConfigStatus::Missing || $status === McpConfigStatus::Outdated) {
                $stale = true;
                $output->writeln(sprintf('  Run <comment>phel agent-install %s --mcp</comment> to write it again.', $key));
            }
        }

        return $stale;
    }

    private function renderSyncDocs(OutputInterface $output, string $sourceRoot, string $projectRoot, bool $force, bool $dryRun, bool $withExamples): void
    {
        $dst = $projectRoot . '/' . AgentInstaller::AGENTS_DIR;
        $installedVersion = $this->installer->installedDocsVersion($projectRoot);
        $bundledVersion = $this->installer->bundledDocsVersion($sourceRoot);
        $prefix = $dryRun ? '[dry-run] ' : '';

        if ($installedVersion !== null && $installedVersion !== $bundledVersion) {
            $output->writeln(sprintf('Docs %s -> <info>%s</info>', $installedVersion, $bundledVersion));
        }

        $result = $this->installer->syncDocs($sourceRoot, $projectRoot, $force, $withExamples, $dryRun);

        $output->writeln(sprintf(
            '%s<info>Docs tree</info> %s: %d new, %d updated, %d unchanged',
            $prefix,
            $dst,
            count($result->created),
            count($result->updated) + count($result->backedUp),
            count($result->unchanged),
        ));

        foreach ($result->backedUp as $relative => $backup) {
            $output->writeln(sprintf('%sBacked up your %s -> %s', $prefix, $relative, $backup));
        }

        if ($result->skipped !== []) {
            $output->writeln(sprintf(
                '<comment>Kept %d locally modified file(s): %s</comment>',
                count($result->skipped),
                implode(', ', $result->skipped),
            ));
            if (!$force) {
                $output->writeln('<comment>Pass --force to overwrite them (your version is backed up first).</comment>');
            }
        }

        if (!$withExamples) {
            $output->writeln('<comment>Skipped examples/ (pass --with-examples to include sample apps).</comment>');
        }
    }

    private function renderRemoveDocs(OutputInterface $output, string $projectRoot, AgentDocsRemoval $docs, bool $dryRun): void
    {
        $dst = $projectRoot . '/' . AgentInstaller::AGENTS_DIR;
        $prefix = $dryRun ? '[dry-run] ' : '';
        if (!$docs->isKnown) {
            if (is_dir($dst)) {
                $output->writeln(sprintf('%s<comment>Kept %s: it has no record of a Phel install. Delete it yourself if no other tool uses it.</comment>', $prefix, $dst));
            }

            return;
        }

        if (!$dryRun) {
            $this->installer->removeDocs($projectRoot, $docs);
        }

        if ($docs->removed !== []) {
            $output->writeln(sprintf('%s<info>Removed</info> %d docs file(s) from %s', $prefix, count($docs->removed), $dst));
        }

        if ($docs->kept !== []) {
            $output->writeln(sprintf(
                '%s<comment>Kept %d docs file(s) changed since the install: %s. Delete them yourself if you do not need them.</comment>',
                $prefix,
                count($docs->kept),
                implode(', ', $docs->kept),
            ));
        }

        if ($docs->others > 0) {
            $output->writeln(sprintf('%sKept %d other file(s) in %s: no install recorded them.', $prefix, $docs->others, $dst));
        }
    }

    /**
     * @return list<string>|null platform keys, or null on invalid input
     */
    private function selectPlatforms(InputInterface $input, OutputInterface $output): ?array
    {
        if ((bool) $input->getOption(self::OPT_AUTO)) {
            $detected = $this->detectAgents();
            if ($detected === []) {
                $output->writeln('<comment>No agent traces detected; nothing to install.</comment>');
                $output->writeln(sprintf('Pass a platform (%s) or use <comment>--all</comment>.', implode(', ', $this->registry->keys())));
                return null;
            }

            $output->writeln(sprintf('Detected: <info>%s</info>', implode(', ', $detected)));
            return $detected;
        }

        if ((bool) $input->getOption(self::OPT_ALL)) {
            return $this->registry->keys();
        }

        $platform = $input->getArgument(self::ARG_PLATFORM);
        if (!is_string($platform)) {
            $detected = $this->detectAgents();
            if ($detected !== []) {
                $output->writeln(sprintf('Detected installed agents: <info>%s</info>', implode(', ', $detected)));
                $output->writeln('Run <comment>agent-install --auto</comment> to install for them, or <comment>--all</comment> for every platform.');
                return null;
            }

            $output->writeln('<error>Provide a platform or use --all / --auto</error>');
            $output->writeln(sprintf('Platforms: %s', implode(', ', $this->registry->keys())));
            return null;
        }

        if (!$this->registry->has($platform)) {
            $output->writeln(sprintf('<error>Unknown platform: %s</error>', $platform));
            $output->writeln(sprintf('Available: %s', implode(', ', $this->registry->keys())));
            return null;
        }

        return [$platform];
    }

    /**
     * @return list<string>
     */
    private function detectAgents(): array
    {
        return new AgentPlatformDetector($this->registry)->detect((string) getcwd());
    }
}
