<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandParallel;

use Phel\Run\Application\Test\ParallelTestOrchestrator;
use Phel\Run\Application\Test\TestTimings;
use Phel\Run\Domain\Test\TestCommandOptions;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function explode;
use function file_get_contents;
use function json_decode;
use function mkdir;
use function putenv;
use function random_bytes;
use function strpos;
use function sys_get_temp_dir;
use function trim;

final class ParallelStartOrderTest extends TestCase
{
    use RemoveDirTrait;

    private const string LOG_ENV = 'PHEL_TEST_STARTED_LOG';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-start-order-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        putenv(self::LOG_ENV . '=' . $this->dir . '/started.log');
    }

    protected function tearDown(): void
    {
        putenv(self::LOG_ENV);
        $this->removeDir($this->dir);
    }

    public function test_namespaces_start_from_the_longest_and_report_in_input_order(): void
    {
        $this->timings()->record(['app.fatal-test' => 1.0, 'app.stray-test' => 5.0, 'app.ok-test' => 3.0]);

        $report = $this->runNamespaces([], 'app.fatal-test', 'app.ok-test', 'app.stray-test');

        self::assertSame(
            ['app.stray-test', 'app.ok-test', 'app.fatal-test'],
            array_values(array_unique($this->started())),
        );
        self::assertLessThan(
            strpos($report, 'Worker died while running app.stray-test'),
            strpos($report, 'Worker died while running app.fatal-test'),
        );
    }

    public function test_a_run_records_the_time_the_worker_measured(): void
    {
        $this->runNamespaces([], 'app.b-test', 'app.a-test');

        self::assertSame(['app.a-test' => 0.25, 'app.b-test' => 0.25], $this->recorded());
    }

    public function test_a_run_of_picked_tests_records_nothing(): void
    {
        $this->timings()->record(['app.a-test' => 7.0]);

        $this->runNamespaces([TestCommandOptions::FILTERS => ['one-test']], 'app.a-test');

        self::assertSame(['app.a-test' => 7.0], $this->recorded());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runNamespaces(array $options, string ...$namespaces): string
    {
        $output = new BufferedOutput();
        $orchestrator = new ParallelTestOrchestrator(
            PHP_BINARY,
            __DIR__ . '/Fixtures/misbehaving-worker.php',
            timings: $this->timings(),
        );
        $orchestrator->run(
            array_map(static fn(string $ns): NamespaceInformation => new NamespaceInformation('/app/' . $ns . '.phel', $ns, []), $namespaces),
            $options,
            1,
            $output,
        );

        return $output->fetch();
    }

    /**
     * @return list<string>
     */
    private function started(): array
    {
        return explode("\n", trim((string) file_get_contents($this->dir . '/started.log')));
    }

    /**
     * @return array<string, float>
     */
    private function recorded(): array
    {
        return json_decode((string) file_get_contents($this->dir . '/test-timings.json'), true);
    }

    private function timings(): TestTimings
    {
        return new TestTimings($this->dir . '/test-timings.json');
    }
}
