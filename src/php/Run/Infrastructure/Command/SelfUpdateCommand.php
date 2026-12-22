<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Phar;
use Phel\Run\Application\SelfUpdate\PharReplacement;
use Phel\Run\Application\SelfUpdate\PharUpdater;
use Phel\Run\Domain\Doctor\InstallMode;
use Phel\Run\Domain\Init\PhelLauncher;
use Phel\Run\Domain\SelfUpdate\Release;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceException;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceInterface;
use Phel\Run\Domain\SelfUpdate\SelfUpdateException;
use Phel\Run\Infrastructure\SelfUpdate\GithubReleaseSource;
use Phel\Shared\InvocationError;
use Phel\Shared\StandardError;
use Phel\Shared\VersionResolver;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function dirname;
use function getcwd;
use function getenv;
use function implode;
use function realpath;
use function register_shutdown_function;
use function sprintf;
use function str_contains;

use const PHP_BINARY;
use const PHP_EOL;

/**
 * @internal
 */
final class SelfUpdateCommand extends Command
{
    private const string OPT_CHECK = 'check';

    private const string OPT_MAJOR = 'major';

    private const string OPT_ROLLBACK = 'rollback';

    private const string RELEASE_PAGE = 'https://github.com/phel-lang/phel-lang/releases/tag/';

    /**
     * @param string|null $pharPath '' outside a PHAR
     */
    public function __construct(
        private readonly ReleaseSourceInterface $source = new GithubReleaseSource(),
        private readonly ?string $pharPath = null,
        private readonly ?string $currentVersion = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('self-update')
            ->setDescription('Replace phel.phar with its newest release')
            ->setHelp(<<<'HELP'
Downloads the newest release from GitHub, checks its sha256 and starts it once
before it replaces the running phel.phar. The earlier file is kept next to it.
A new major version is installed only with <info>--major</info>.

<info>Examples:</info>
  <comment>php phel.phar self-update</comment>             Install the newest release of this major version
  <comment>php phel.phar self-update --check</comment>     Exit 1 when there is one, change nothing
  <comment>php phel.phar self-update --rollback</comment>  Go back to the file the last update replaced
HELP)
            ->addOption(self::OPT_CHECK, null, InputOption::VALUE_NONE, 'Report whether a newer release exists and change nothing')
            ->addOption(self::OPT_MAJOR, null, InputOption::VALUE_NONE, 'Accept a new major version, which can break programs')
            ->addOption(self::OPT_ROLLBACK, null, InputOption::VALUE_NONE, 'Go back to the file the last update replaced');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $pharPath = $this->pharPath ?? Phar::running(false);
        if ($pharPath === '') {
            return InvocationError::report($output, 'self-update replaces phel.phar only. ' . $this->otherWayToUpdate());
        }

        $check = (bool) $input->getOption(self::OPT_CHECK);
        $major = (bool) $input->getOption(self::OPT_MAJOR);
        $rollback = (bool) $input->getOption(self::OPT_ROLLBACK);
        if ($rollback && ($check || $major)) {
            return InvocationError::report($output, '--rollback cannot be combined with --check or --major.');
        }

        // A link on PATH stays a link: the file behind it is replaced.
        $pharPath = realpath($pharPath) ?: $pharPath;
        $current = $this->currentVersion ?? VersionResolver::current();
        if (!$rollback && str_contains($current, '-beta#')) {
            return InvocationError::report($output, sprintf('This phel.phar is a development build (%s). self-update replaces releases only.', $current));
        }

        try {
            if ($check) {
                return $this->update(null, $current, $major, $pharPath, $output);
            }

            $updater = PharUpdater::lock($this->source, $pharPath, PHP_BINARY);
            if ($rollback) {
                $earlier = $updater->prepareRollback();

                return $this->replaceLast($earlier, [sprintf('Went back from Phel %s to %s.', $current, $earlier->version)], $pharPath, $output);
            }

            return $this->update($updater, $current, $major, $pharPath, $output);
        } catch (ReleaseSourceException $exception) {
            return InvocationError::report($output, OutputFormatter::escape($exception->getMessage()));
        } catch (SelfUpdateException $exception) {
            StandardError::of($output)->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($exception->getMessage())));

            return self::FAILURE;
        }
    }

    /**
     * @param PharUpdater|null $updater null to report only
     */
    private function update(?PharUpdater $updater, string $current, bool $major, string $pharPath, OutputInterface $output): int
    {
        $command = $this->commandLine($pharPath);
        $releases = $this->source->releases();
        $newest = $releases->newest();
        if (!$newest instanceof Release) {
            throw new ReleaseSourceException('GitHub lists no release with a phel.phar and its sha256.');
        }

        $target = $major ? $newest : $releases->newestInMajorOf($current);
        if (!$target instanceof Release || !$target->isNewerThan($current)) {
            $output->writeln([sprintf('Phel %s is up to date.', $current), ...$this->newMajorNotice($newest, $current, $command)]);

            return self::SUCCESS;
        }

        if (!$updater instanceof PharUpdater) {
            $output->writeln(sprintf('Phel %s is available, this is %s. Install it: <comment>%s self-update%s</comment>', $target->version, $current, $command, $major ? ' --major' : ''));

            return self::FAILURE;
        }

        StandardError::of($output)->writeln(sprintf('Downloading Phel %s', $target->version));

        return $this->replaceLast($updater->prepare($target, $current), [
            sprintf('Updated Phel from %s to %s.', $current, $target->version),
            'What changed: ' . self::RELEASE_PAGE . $target->version,
            sprintf('To go back: <comment>%s self-update --rollback</comment>', $command),
            ...($major ? [] : $this->newMajorNotice($newest, $current, $command)),
        ], $pharPath, $output);
    }

    /**
     * Replaces the running archive as the last thing this process does, since
     * no class can be loaded from it afterwards. So the text is formatted
     * before, and the last shutdown function does the rest.
     *
     * @param list<string> $lines
     */
    private function replaceLast(PharReplacement $replacement, array $lines, string $pharPath, OutputInterface $output): int
    {
        $stderr = StandardError::of($output);
        $done = $this->format($output, implode(PHP_EOL, $lines));
        $failed = $this->format($stderr, sprintf(
            '<error>Cannot replace %s. Phel %s is in %s: move it there yourself.</error>',
            OutputFormatter::escape($pharPath),
            $replacement->version,
            OutputFormatter::escape($replacement->newFile),
        ));
        $finish = static function () use ($replacement, $output, $stderr, $done, $failed): int {
            $replaced = $replacement->apply();
            ($replaced ? $output : $stderr)->write($replaced ? $done : $failed, false, OutputInterface::OUTPUT_RAW);

            return $replaced ? self::SUCCESS : self::FAILURE;
        };

        if (Phar::running(false) === '') {
            return $finish();
        }

        register_shutdown_function(static fn(): null => register_shutdown_function(static function () use ($finish): never {
            exit($finish());
        }));

        return self::SUCCESS;
    }

    private function format(OutputInterface $output, string $text): string
    {
        return ($output->getFormatter()->format($text) ?? $text) . PHP_EOL;
    }

    /**
     * @return list<string>
     */
    private function newMajorNotice(Release $newest, string $current, string $command): array
    {
        if ($newest->sharesMajorWith($current) || !$newest->isNewerThan($current)) {
            return [];
        }

        return [sprintf(
            'Phel %s is a new major version. Read %s, then run <comment>%s self-update --major</comment>',
            $newest->version,
            self::RELEASE_PAGE . $newest->version,
            $command,
        )];
    }

    private function commandLine(string $pharPath): string
    {
        return OutputFormatter::escape(
            PhelLauncher::fromPharPath($pharPath, (string) getenv('PATH'))->command(getcwd() ?: '.'),
        );
    }

    private function otherWayToUpdate(): string
    {
        return InstallMode::detect('', dirname(__DIR__, 5)) === InstallMode::Composer
            ? 'Composer installed this Phel: run composer update phel-lang/phel-lang.'
            : 'This is a source checkout: update it with git.';
    }
}
