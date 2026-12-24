<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Test\TestCommandParallel;

use Phel\Run\Application\Test\ParallelTestOrchestrator;
use Phel\Run\Application\Test\TestTimings;
use Phel\Run\Domain\Test\TestCommandOptions;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_map;
use function array_unique;
use function array_values;
use function bin2hex;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function putenv;
use function random_bytes;
use function sys_get_temp_dir;
use function trim;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;

final class ParallelStartOrderTest extends TestCase
{
    use RemoveDirTrait;

    private const string LOG_ENV = 'PHEL_TEST_STARTED_LOG';

    private string $dir;

    private ?int $timeoutSeconds = null;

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
        $this->givenTimes(['app.fatal-test' => 1.0, 'app.stray-test' => 5.0, 'app.ok-test' => 3.0]);

        $report = $this->runNamespaces([], 'app.fatal-test', 'app.ok-test', 'app.stray-test');

        self::assertSame(
            ['app.stray-test', 'app.ok-test', 'app.fatal-test'],
            array_values(array_unique($this->started())),
        );
        self::assertMatchesRegularExpression('/running app\.fatal-test.*running app\.stray-test/s', $report);
    }

    public function test_a_required_namespace_starts_first_through_one_without_tests(): void
    {
        $this->givenTimes(['app.a-test' => 0.1, 'app.c-test' => 9.0]);
        $required = new NamespaceInformation('/app/a.phel', 'app.a-test', []);
        $library = new NamespaceInformation('/app/b.phel', 'app.b', ['app.a-test']);
        $dependent = new NamespaceInformation('/app/c.phel', 'app.c-test', ['app.b']);

        $this->orchestrator()->run([$required, $dependent], [$required, $library, $dependent], [], 1, new BufferedOutput());

        self::assertSame(['app.a-test', 'app.c-test'], $this->started());
    }

    public function test_a_run_without_a_namespace_to_start_ends_with_the_empty_totals(): void
    {
        $output = new BufferedOutput();

        $outcome = $this->orchestrator()->run([], [new NamespaceInformation('/app/b.phel', 'app.b', [])], [], 4, $output);

        self::assertTrue($outcome->ok);
        self::assertSame(0, $outcome->total);
        self::assertStringContainsString('Total:   0', $output->fetch());
    }

    public function test_a_run_records_the_time_the_worker_measured(): void
    {
        $this->runNamespaces([], 'app.b-test', 'app.a-test');

        self::assertSame(['app.a-test' => 0.25, 'app.b-test' => 0.25], $this->recorded());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function partialRuns(): iterable
    {
        yield 'filter' => [[TestCommandOptions::FILTERS => ['one-test']]];
        yield 'exclude' => [[TestCommandOptions::EXCLUDE => ['slow']]];
        yield 'last failed' => [[TestCommandOptions::ONLY_TESTS => ['app.a-test/one']]];
        yield 'repeat' => [[TestCommandOptions::REPEAT => 5]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('partialRuns')]
    public function test_a_run_that_is_not_a_whole_one_keeps_the_longer_time(array $options): void
    {
        $this->givenTimes(['app.a-test' => 7.0]);

        $this->runNamespaces($options, 'app.a-test');

        self::assertSame(['app.a-test' => 7.0], $this->recorded());
    }

    /**
     * Which namespace a new worker gets first depends on the times, so it must
     * not pay for starting PHP and loading the library.
     */
    public function test_the_limit_starts_when_the_library_is_loaded(): void
    {
        $this->timeoutSeconds = 5;

        $report = $this->runNamespaces([], 'app.slow-start-test');

        self::assertStringNotContainsString('Timed out', $report);
        self::assertStringContainsString('Passed:  1', $report);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runNamespaces(array $options, string ...$namespaces): string
    {
        $output = new BufferedOutput();
        $infos = array_map(static fn(string $ns): NamespaceInformation => new NamespaceInformation('/app/' . $ns . '.phel', $ns, []), $namespaces);
        $this->orchestrator()->run(
            $infos,
            $infos,
            $options,
            1,
            $output,
            $this->timeoutSeconds,
        );

        return $output->fetch();
    }

    private function orchestrator(): ParallelTestOrchestrator
    {
        return new ParallelTestOrchestrator(
            PHP_BINARY,
            __DIR__ . '/Fixtures/misbehaving-worker.php',
            timings: $this->timings(),
        );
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

    /**
     * @param array<string, float> $seconds
     */
    private function givenTimes(array $seconds): void
    {
        file_put_contents($this->dir . '/test-timings.json', json_encode($seconds, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function timings(): TestTimings
    {
        return new TestTimings($this->dir . '/test-timings.json');
    }
}
