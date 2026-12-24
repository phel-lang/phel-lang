<?php

declare(strict_types=1);

namespace Phel\Console\Infrastructure\Command;

use Gacela\Console\Infrastructure\Command\CacheWarmCommand as GacelaCacheWarmCommand;
use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Gacela words its own help for `bin/gacela` and a `gacela.php` file; Phel
 * users run `phel` and always have the file cache enabled.
 *
 * @internal
 */
final class CacheWarmCommand extends Command
{
    #[Override]
    protected function configure(): void
    {
        $this->setName('cache:warm')
            ->setDescription('Pre-resolve all module classes and warm the cache for production')
            ->addOption('clear', 'c', InputOption::VALUE_NONE, 'Clear existing cache before warming')
            ->addOption('attributes', 'a', InputOption::VALUE_NONE, 'Pre-scan and cache #[ServiceMap] and #[Plugin] attributes')
            ->setHelp(<<<'HELP'
                This command pre-resolves all module classes (Facades, Factories, Configs, and Providers)
                and populates the module cache for optimal production performance.

                <info>What it does:</info>
                  - Discovers all modules in your application
                  - Resolves each module's Facade, Factory, Config, and Provider classes
                  - Generates optimized cache files for class resolution
                  - Optionally pre-scans #[ServiceMap] attributes to avoid reflection overhead,
                    and the #[Plugin] classes that join plugin stacks to avoid a scan at runtime
                  - Reports statistics about the warming process

                <info>When to use:</info>
                  - During deployment to production
                  - After adding new modules
                  - After major refactoring
                  - When you want to optimize bootstrap performance

                <info>Options:</info>
                  --clear, -c        Clear existing cache before warming (recommended for fresh start)
                  --attributes, -a   Pre-scan and cache #[ServiceMap] and #[Plugin] attributes for improved performance

                <info>Examples:</info>
                  # Warm cache with existing data
                  <comment>phel cache:warm</comment>

                  # Clear and warm cache from scratch
                  <comment>phel cache:warm --clear</comment>

                  # Warm cache with attribute pre-scanning (recommended for production)
                  <comment>phel cache:warm --clear --attributes</comment>

                To remove the compiled-code and temp caches instead, run <comment>phel cache:clear</comment>.
                HELP);
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return new GacelaCacheWarmCommand()->run(
            new ArrayInput(['--clear' => $input->getOption('clear') === true, '--attributes' => $input->getOption('attributes') === true]),
            $output,
        );
    }
}
