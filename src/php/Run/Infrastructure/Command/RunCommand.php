<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Gacela\Framework\ServiceResolver\ServiceMap;
use Gacela\Framework\ServiceResolverAwareTrait;
use Phel\Phel;
use Phel\Run\RunFacade;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\InvocationError;
use Phel\Shared\Munge;
use Phel\Shared\ResourceUsageFormatter;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function function_exists;
use function is_array;
use function is_string;
use function sprintf;
use function str_contains;
use function str_ends_with;

/**
 * @method RunFacade getFacade()
 *
 * @internal
 */
#[ServiceMap(method: 'getFacade', className: RunFacade::class)]
final class RunCommand extends Command
{
    use ServiceResolverAwareTrait;

    protected function configure(): void
    {
        $this->setName('run')
            ->setAliases(['r'])
            ->setDescription('Runs a script')
            ->setHelp(<<<'HELP'
Compiles and runs a Phel file or namespace (auto-detects the entry point
when omitted). Arguments after the path are passed to the script as *argv*.

<info>Examples:</info>
  <comment>phel run</comment>                    Run the auto-detected entry point
  <comment>phel run src/main.phel arg1 arg2</comment>   Run a file with arguments
  <comment>phel src/main.phel arg1 arg2</comment>   The same: a path needs no command name

A file that starts with <comment>#!/usr/bin/env phel</comment> and is executable runs by itself.
HELP)
            ->addArgument(
                'path',
                InputArgument::OPTIONAL,
                'The file path or namespace to execute (auto-detects main.phel or core.phel if omitted)',
                null,
                fn(): array => $this->getFacade()->getAllNamespaces(),
            )->addArgument(
                'argv',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Optional arguments',
                [],
            )->addOption(
                'with-time',
                't',
                InputOption::VALUE_NONE,
                'With time awareness',
            )->addOption(
                'clear-opcache',
                null,
                InputOption::VALUE_NONE,
                'Clears OPCache before running',
            )->addOption(
                'debug',
                null,
                InputOption::VALUE_OPTIONAL,
                'Enable line-by-line debug tracing to ./phel-debug.log (optional: Phel file filter using --debug="core")',
                false,
            );

        StackTraceOption::addTo($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $debugOption = $input->getOption('debug');
        if ($debugOption !== false) {
            $phelFileFilter = is_string($debugOption) && $debugOption !== '' ? $debugOption : null;
            $this->getFacade()->enableDebugLineTap($phelFileFilter);

            if ($output->isVerbose()) {
                $output->writeln('<info>Debug tracing enabled. Logging to: ./phel-debug.log</info>');
                if ($phelFileFilter !== null) {
                    $output->writeln(sprintf('<info>  Filtering Phel file: %s</info>', $phelFileFilter));
                }
            }
        }

        if ($input->getOption('clear-opcache') && function_exists('opcache_reset')) {
            @opcache_reset();
        }

        try {
            /** @var string|null $path */
            $path = $input->getArgument('path');

            if ($path === null || $path === '') {
                $path = $this->getFacade()->autoDetectEntryPoint();
                if ($path === null) {
                    return InvocationError::report($output, 'No entry point found. Create src/main.phel or specify a path.');
                }

                if ($output->isVerbose()) {
                    $output->writeln(sprintf('<info>Auto-detected entry point: %s</info>', $path));
                }
            }

            /** @var list<string>|string|null $rawArgv */
            $rawArgv = $input->getArgument('argv');
            $userArgv = is_array($rawArgv) ? $rawArgv : [];

            Phel::setupRuntimeArgs($path, $userArgv);

            if (file_exists($path)) {
                $this->getFacade()->runFile($path);
            } else {
                $namespace = Munge::canonicalNs($path);
                if (!$this->getFacade()->namespaceExists($namespace)) {
                    return InvocationError::report($output, $this->namesAFile($path)
                        ? 'Path not found: ' . $path
                        : sprintf('Namespace "%s" not found in any source directory.', $path));
                }

                $this->getFacade()->runNamespace($namespace);
            }

            if ($input->getOption('with-time')) {
                $output->writeln(new ResourceUsageFormatter()->resourceUsageSinceStartOfRequest());
            }

            $this->getFacade()->disableDebugLineTap();

            return self::SUCCESS;
        } catch (CompilerException $e) {
            $this->getFacade()->writeLocatedException($output, $e);
        } catch (Throwable $e) {
            $this->getFacade()->writeStackTrace($output, $e, StackTraceOption::isEnabled($input));
        } finally {
            $this->getFacade()->disableDebugLineTap();
        }

        return self::FAILURE;
    }

    private function namesAFile(string $path): bool
    {
        return str_contains($path, '/') || str_ends_with($path, '.phel') || str_ends_with($path, '.cljc');
    }
}
