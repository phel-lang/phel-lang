<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Phel\Run\Application\Test\Coverage\CoverageDriver;
use Phel\Run\Application\Test\Coverage\CoverageReport;
use Phel\Run\Application\Test\Coverage\HtmlCoverageRenderer;
use Symfony\Component\Console\Output\OutputInterface;

use function file_put_contents;
use function is_dir;
use function is_string;
use function mkdir;
use function sprintf;
use function strpos;
use function strtolower;
use function substr;
use function time;

/**
 * @internal
 */
final class TestCoverageOutput
{
    private const string DEFAULT_HTML_COVERAGE_DIR = 'var/coverage';

    public function renderCoverage(
        OutputInterface $output,
        CoverageReport $report,
        string $format,
        mixed $outputPath,
    ): void {
        // pcov collects only under `pcov.directory`, which defaults to a directory
        // of the project; Phel executes its compiled PHP from the system temp
        // directory, so the default silently yields an empty report (#3270).
        if ($report->files() === [] && $report->driverName() === CoverageDriver::PCOV) {
            $output->writeln(
                '<comment>pcov instruments only files under pcov.directory, and Phel runs its compiled '
                . 'PHP from the system temp directory. Re-run with `php -d pcov.directory=/ ...` to collect it.</comment>',
            );
        }

        // "html:<dir>" carries the report directory in the format value itself.
        $colonPos = strpos($format, ':');
        $formatSuffix = $colonPos === false ? '' : substr($format, $colonPos + 1);
        $format = strtolower($colonPos === false ? $format : substr($format, 0, $colonPos));
        $format = $format === '' ? 'text' : $format;

        if ($format === 'html') {
            $directory = $formatSuffix !== ''
                ? $formatSuffix
                : ((is_string($outputPath) && $outputPath !== '') ? $outputPath : self::DEFAULT_HTML_COVERAGE_DIR);
            $this->writeHtmlCoverage($output, $report, $directory);
            return;
        }

        $this->writeReport(
            $output,
            $format === 'clover' ? $report->toClover(time()) : $report->toText(),
            $outputPath,
        );
    }

    public function isPerTestCoverage(string $format): bool
    {
        return strtolower($format) === 'per-test';
    }

    /**
     * Writes a rendered coverage report to `$outputPath` when one was given,
     * otherwise to the console.
     */
    public function writeReport(OutputInterface $output, string $content, mixed $outputPath): void
    {
        if (is_string($outputPath) && $outputPath !== '') {
            if (@file_put_contents($outputPath, $content) === false) {
                $output->writeln(sprintf('<error>Cannot write coverage report to %s</error>', $outputPath));
                return;
            }

            $output->writeln(sprintf('Coverage report written to %s', $outputPath));
            return;
        }

        $output->writeln($content);
    }

    private function writeHtmlCoverage(OutputInterface $output, CoverageReport $report, string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            $output->writeln(sprintf('<error>Cannot create coverage report directory %s</error>', $directory));
            return;
        }

        foreach (new HtmlCoverageRenderer()->render($report) as $pageName => $html) {
            if (@file_put_contents($directory . '/' . $pageName, $html) === false) {
                $output->writeln(sprintf('<error>Cannot write coverage page %s</error>', $directory . '/' . $pageName));
                return;
            }
        }

        $output->writeln(sprintf('HTML coverage report written to %s', $directory . '/index.html'));
    }
}
