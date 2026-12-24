<?php

declare(strict_types=1);

namespace Phel\Lint\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Lint\Application\Cache\LintCache;
use Phel\Lint\Application\Config\RuleSettings;
use Phel\Lint\Application\Formatter\TextFormatter;
use Phel\Lint\Domain\Exception\LintConfigException;
use Phel\Lint\LintConfig;
use Phel\Lint\LintFacade;
use Phel\Lint\LintFactory;
use Phel\Shared\ExistingPaths;
use Phel\Shared\InvocationError;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ProjectRootResolver;
use Phel\Shared\ScalarCoercion;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function getcwd;
use function implode;
use function is_file;
use function is_string;
use function sprintf;

/**
 * `./bin/phel lint <paths>` — read-only semantic linter. Exits with:
 *   0 — no errors
 *   1 — one or more errors (warnings/infos do not fail)
 *   2 — invocation error (bad flags, no readable files, unusable config file).
 *
 * @method LintFacade  getFacade()
 * @method LintFactory getFactory()
 * @method LintConfig  getConfig()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: LintFacade::class)]
#[ServiceMap(method: 'getFactory', className: LintFactory::class)]
#[ServiceMap(method: 'getConfig', className: LintConfig::class)]
final class LintCommand extends Command
{
    use ServiceResolverAwareTrait;

    private const string COMMAND_NAME = 'lint';

    private const string ARG_PATHS = 'paths';

    private const string OPT_FORMAT = 'format';

    private const string FORMER_TEXT_FORMAT = 'human';

    private const string OPT_CONFIG = 'config';

    private const string OPT_NO_CACHE = 'no-cache';

    public function __construct()
    {
        parent::__construct(self::COMMAND_NAME);
    }

    protected function configure(): void
    {
        $this->setDescription('Run the semantic linter on one or more Phel files or directories.')
            ->setHelp(<<<'HELP'
Reports semantic issues (unresolved symbols, arity, unused bindings, ...)
without rewriting files. Exit code 1 on errors.

<info>Examples:</info>
  <comment>phel lint</comment>                  Lint the configured source dirs
  <comment>phel lint src --format=json</comment>   Machine-readable diagnostics
HELP)
            ->addArgument(
                self::ARG_PATHS,
                InputArgument::IS_ARRAY,
                'Files or directories to lint (defaults to the configured source dirs).',
                [],
            )
            ->addOption(
                self::OPT_FORMAT,
                'f',
                InputOption::VALUE_REQUIRED,
                'Output format: text, json, github.',
                TextFormatter::NAME,
            )
            ->addOption(
                self::OPT_CONFIG,
                null,
                InputOption::VALUE_REQUIRED,
                'Path to a .phel-lint.phel config (defaults to <cwd>/phel-lint.phel).',
            )
            ->addOption(
                self::OPT_NO_CACHE,
                null,
                InputOption::VALUE_NONE,
                'Disable the incremental lint cache for this run.',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $paths */
        $paths = (array) $input->getArgument(self::ARG_PATHS);
        if (!ExistingPaths::reportMissing($paths, $output)) {
            return self::INVALID;
        }

        if ($paths === []) {
            $paths = $this->defaultPaths();
        }

        $paths = ExistingPaths::filter($paths);
        if ($paths === []) {
            return InvocationError::report($output, 'No readable .phel files or directories found to lint.');
        }

        $format = ScalarCoercion::toString($input->getOption(self::OPT_FORMAT));
        if ($format === self::FORMER_TEXT_FORMAT) {
            $format = TextFormatter::NAME;
        }

        $formatters = $this->getFacade()->formatters();
        if (!$formatters->has($format)) {
            return InvocationError::report($output, sprintf(
                'Unknown format: %s. Known: %s.',
                $format,
                implode(', ', $formatters->names()),
            ));
        }

        try {
            $settings = $this->loadSettings($input);
        } catch (LintConfigException $lintConfigException) {
            return InvocationError::report($output, $lintConfigException->getMessage());
        }

        $cache = $this->maybeCache($input, $settings);

        try {
            // Load phel core so analyzeSource() resolves core symbols like
            // `defn`, `let`, etc. Without this the linter's first diagnostic
            // on any well-formed file is "cannot resolve symbol defn".
            $this->getFactory()->getRunFacade()->loadPhelNamespaces();

            $result = $this->getFacade()->lint($paths, $settings, $cache);
        } catch (Throwable $throwable) {
            return InvocationError::report($output, sprintf('Lint failed: %s', $throwable->getMessage()));
        }

        $output->write($formatters->get($format)->format($result));
        $output->writeln('');

        return $result->hasErrors() ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function defaultPaths(): array
    {
        $cmd = $this->getFactory()->getCommandFacade();

        return $cmd->getProjectSourceDirectories();
    }

    private function loadSettings(InputInterface $input): RuleSettings
    {
        $defaults = $this->getFacade()->defaultSettings();
        $configPath = $input->getOption(self::OPT_CONFIG);
        if (!is_string($configPath) || $configPath === '') {
            $configPath = $this->defaultConfigPath();
        } elseif (!is_file($configPath)) {
            throw LintConfigException::notFound($configPath);
        }

        return $this->getFacade()->loadSettings($configPath, $defaults);
    }

    private function defaultConfigPath(): string
    {
        $cwd = getcwd();
        if ($cwd === false) {
            return LintConfig::defaultConfigFilename();
        }

        $file = '/' . LintConfig::defaultConfigFilename();

        return is_file($cwd . $file) ? $cwd . $file : ProjectRootResolver::resolveFromCwd($cwd) . $file;
    }

    private function maybeCache(InputInterface $input, RuleSettings $settings): ?LintCache
    {
        if ($input->getOption(self::OPT_NO_CACHE)) {
            return null;
        }

        $cwd = getcwd();
        if ($cwd === false) {
            return null;
        }

        $root = ProjectRootResolver::resolveFromCwd($cwd);
        PhelProjectDirectory::ensure($root);
        $cacheDir = PhelProjectDirectory::path($root, LintConfig::CACHE_SUBPATH);

        return $this->getFacade()->createCache($cacheDir, $settings);
    }
}
