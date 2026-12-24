<?php

declare(strict_types=1);

namespace PhelTest\Integration\Console;

use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function exec;
use function explode;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function random_bytes;
use function realpath;
use function simplexml_load_string;
use function sprintf;
use function substr_count;
use function sys_get_temp_dir;

use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * In a machine mode stdout carries only the machine output, so a tool can
 * parse all of it. Progress, timings, notices and what the project prints
 * while it loads go to stderr (#3525).
 */
final class MachineModeStdoutTest extends TestCase
{
    private static string $projectDir;

    public static function setUpBeforeClass(): void
    {
        self::$projectDir = realpath(sys_get_temp_dir()) . '/phel-machine-stdout-' . bin2hex(random_bytes(6));
        mkdir(self::$projectDir . '/src/app', 0o755, true);
        mkdir(self::$projectDir . '/tests/app', 0o755, true);
        mkdir(self::$projectDir . '/vendor', 0o755, true);
        file_put_contents(
            self::$projectDir . '/vendor/autoload.php',
            sprintf("<?php return require '%s/vendor/autoload.php';\n", self::repoRoot()),
        );
        file_put_contents(
            self::$projectDir . '/phel-config.php',
            "<?php\nreturn new \\Phel\\Config\\PhelConfig()\n"
            . "    ->withSrcDirs(['src'])->withTestDirs(['tests'])->withVendorDir('');\n",
        );
        file_put_contents(
            self::$projectDir . '/src/app/calc.phel',
            "(ns app.calc)\n\n(println \"loading app.calc\")\n\n(defn add\n  \"Adds two numbers.\"\n  [a b]\n  (+ a b))\n",
        );
        file_put_contents(
            self::$projectDir . '/src/app/main.phel',
            "(ns app.main\n  (:require app.calc :as calc))\n\n(println \"main says\" (calc/add 1 2))\n",
        );
        file_put_contents(
            self::$projectDir . '/tests/app/calc_test.phel',
            "(ns app.calc-test\n  (:require phel.test :refer [deftest is])\n  (:require app.calc :as calc))\n\n"
            . "(deftest adds\n  (is (= 3 (calc/add 1 2))))\n",
        );
        mkdir(self::$projectDir . '/printing/app', 0o755, true);
        file_put_contents(
            self::$projectDir . '/printing/app/prints_test.phel',
            "(ns app.prints-test\n  (:require phel.test :refer [deftest is]))\n\n"
            . "(deftest prints\n  (println \"printed by the test body\")\n"
            . "  (is (output? \"captured\" (print \"captured\")))\n"
            . "  (is (= \"inner\" (with-out-str (print \"inner\")))))\n",
        );
        mkdir(self::$projectDir . '/broken/app', 0o755, true);
        file_put_contents(
            self::$projectDir . '/broken/app/passes_test.phel',
            "(ns app.passes-test\n  (:require phel.test :refer [deftest is]))\n\n(deftest passes\n  (is (= 1 1)))\n",
        );
        file_put_contents(
            self::$projectDir . '/broken/app/broken_test.phel',
            "(ns app.broken-test\n  (:require phel.test :refer [deftest is]))\n\n(deftest broken\n  (is (= 1 (undefined-fn))))\n",
        );
    }

    public static function tearDownAfterClass(): void
    {
        exec('rm -rf ' . escapeshellarg(self::$projectDir));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function provideJsonModes(): iterable
    {
        yield 'analyze' => [['analyze', 'src/app/main.phel'], 'loading app.calc'];
        yield 'lint --format=json' => [['lint', '--format=json', 'src/app/main.phel'], 'loading app.calc'];
        yield 'doc --format=json' => [['doc', '--format=json', '--ns=app.calc', 'add'], 'loading app.calc'];
        yield 'profile --format=json' => [['profile', '--format=json', 'src/app/main.phel'], 'main says 3'];
        yield 'index -o' => [['index', 'src', '-o', 'index.json'], 'Index persisted to: index.json'];
        yield 'mutate --format=json' => [['mutate', '--format=json', 'src/app/calc.phel'], 'Mutating 1 file(s)'];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideJsonModes')]
    public function test_stdout_is_one_json_document_and_the_rest_goes_to_stderr(array $args, string $onStderr): void
    {
        $result = $this->phel($args);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString($onStderr, $result->stderr);
    }

    public function test_profile_fails_on_stderr_when_the_json_report_cannot_be_written(): void
    {
        $path = self::$projectDir . '/missing-dir/report.json';
        $result = $this->phel(['profile', '--format=json', '-o', $path, 'src/app/main.phel']);

        self::assertSame(1, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringContainsString('Cannot write JSON report to ' . $path, $result->stderr);
        self::assertStringNotContainsString('JSON report written', $result->stdout . $result->stderr);
        self::assertFileDoesNotExist($path);
    }

    public function test_mutate_json_sends_what_the_project_prints_while_loading_to_stderr(): void
    {
        $result = $this->phel(['mutate', '--format=json', 'src/app/calc.phel']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringNotContainsString('loading app.calc', $result->stdout);
        self::assertStringContainsString('loading app.calc', $result->stderr);
    }

    public function test_the_deprecated_mutate_reporter_alias_still_selects_the_format_and_says_so_once_on_stderr(): void
    {
        $result = $this->phel(['mutate', '--reporter=json', 'src/app/calc.phel']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, substr_count($result->stderr, '--reporter is deprecated; use --format instead.'), $result->stderr);
    }

    public function test_junit_xml_without_output_file_is_one_xml_document(): void
    {
        $result = $this->phel(['test', '--reporter=junit-xml']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertNotFalse(simplexml_load_string($result->stdout), $result->stdout);
        self::assertStringEndsWith('</testsuites>', trim($result->stdout));
        self::assertStringContainsString('Time: ', $result->stderr);
    }

    public function test_tap_ends_with_its_plan_line(): void
    {
        $result = $this->phel(['test', '--reporter=tap']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringStartsWith('TAP version 13', $result->stdout);
        self::assertStringEndsWith("\n1..1", trim($result->stdout));
        self::assertStringContainsString('Time: ', $result->stderr);
    }

    public function test_junit_xml_sends_what_a_test_body_prints_to_stderr(): void
    {
        $result = $this->phel(['test', '--reporter=junit-xml', 'printing/app/prints_test.phel']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        $xml = simplexml_load_string($result->stdout);
        self::assertNotFalse($xml, $result->stdout);
        self::assertSame('2', (string) $xml['tests']);
        self::assertSame('0', (string) $xml['failures']);
        self::assertStringContainsString('printed by the test body', $result->stderr);
        self::assertStringNotContainsString('captured', $result->stderr);
        self::assertStringNotContainsString('inner', $result->stderr);
    }

    public function test_tap_sends_what_a_test_body_prints_to_stderr(): void
    {
        $result = $this->phel(['test', '--reporter=tap', 'printing/app/prints_test.phel']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertSame(
            ['TAP version 13', 'ok 1 - prints', 'ok 2 - prints', '1..2'],
            explode("\n", trim($result->stdout)),
        );
        self::assertStringContainsString('printed by the test body', $result->stderr);
        self::assertStringNotContainsString('captured', $result->stderr);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideJunitRuns(): iterable
    {
        yield 'serial' => [[]];
        yield 'parallel' => [['--parallel=2']];
    }

    public function test_junit_writes_to_a_local_file_url(): void
    {
        $path = $this->projectFileUrl('report.xml');
        $result = $this->phel(['test', '--reporter=junit-xml', '-o', $path]);
        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertNotFalse(simplexml_load_string((string) file_get_contents(self::$projectDir . '/report.xml')));
    }

    /**
     * @param list<string> $extraArgs
     */
    #[DataProvider('provideJunitRuns')]
    public function test_junit_rejects_an_invalid_destination_before_loading_tests(array $extraArgs): void
    {
        $paths = ['missing/report.xml', 'tests/app', 'phel-config.php/report.xml'];
        $paths[] = $this->projectFileUrl('missing/report.xml');

        foreach ($paths as $path) {
            $result = $this->phel(['test', '--reporter=junit-xml', ...$extraArgs, '-o', $path, 'printing/app/prints_test.phel']);
            self::assertSame(2, $result->exitCode, $result->stderr . $result->stdout);
            self::assertSame('', $result->stdout);
            self::assertStringContainsString($path, $result->stderr);
            self::assertStringContainsString('JUnit', $result->stderr);
            self::assertStringNotContainsString('Warning', $result->stderr);
        }
    }

    /**
     * @param list<string> $extraArgs
     */
    #[DataProvider('provideJunitRuns')]
    public function test_junit_reports_a_write_failure_after_tests_start(array $extraArgs): void
    {
        $mode = $extraArgs === [] ? 'serial' : 'parallel';
        $path = $mode . '.xml';
        $file = "broken/app/{$mode}_test.phel";
        file_put_contents(
            self::$projectDir . '/' . $file,
            "(ns app.{$mode}-test (:require phel.test :refer [deftest is]))\n(deftest report (is (php/mkdir \"{$path}\")))\n",
        );
        $result = $this->phel(['test', '--reporter=junit-xml', ...$extraArgs, '-o', $path, $file]);
        self::assertDirectoryExists(self::$projectDir . '/' . $path);
        self::assertSame(2, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringContainsString($path, $result->stderr);
        self::assertStringContainsString('JUnit', $result->stderr);
        self::assertStringNotContainsString('Warning', $result->stderr);
    }

    /**
     * @param list<string> $extraArgs
     */
    #[DataProvider('provideJunitRuns')]
    public function test_junit_xml_reports_a_test_file_that_does_not_compile(array $extraArgs): void
    {
        $result = $this->phel(['test', '--reporter=junit-xml', ...$extraArgs, 'broken/app/passes_test.phel', 'broken/app/broken_test.phel']);

        self::assertSame(1, $result->exitCode, $result->stderr . $result->stdout);
        $xml = simplexml_load_string($result->stdout);
        self::assertNotFalse($xml, $result->stdout);
        self::assertSame('2', (string) $xml['tests']);
        self::assertSame('1', (string) $xml['errors']);
        self::assertMatchesRegularExpression('/Failed to compile \\S*broken/', $result->stderr);
    }

    public function test_tap_reports_a_test_file_that_does_not_compile(): void
    {
        $result = $this->phel(['test', '--reporter=tap', 'broken/app/passes_test.phel', 'broken/app/broken_test.phel']);

        self::assertSame(1, $result->exitCode, $result->stderr . $result->stdout);
        $lines = explode("\n", trim($result->stdout));
        self::assertSame(['TAP version 13', 'ok 1 - passes', "not ok 2 - app.broken-test: Cannot resolve symbol 'undefined-fn'"], array_slice($lines, 0, 3));
        self::assertSame('1..2', array_last($lines));
        self::assertStringContainsString('Failed to compile', $result->stderr);
        self::assertStringContainsString('broken_test.phel', $result->stderr);
    }

    public function test_junit_xml_to_a_file_leaves_what_a_test_body_prints_on_stdout(): void
    {
        $result = $this->phel(['test', '--reporter=junit-xml', '-o', 'junit.xml', 'printing/app/prints_test.phel']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringContainsString('printed by the test body', $result->stdout);
    }

    public function test_the_default_reporter_keeps_its_timing_on_stdout(): void
    {
        $result = $this->phel(['test']);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        self::assertStringContainsString('Time: ', $result->stdout);
    }

    public function test_api_daemon_answers_with_json_lines_only(): void
    {
        $request = json_encode([
            'id' => 1,
            'method' => 'analyzeSource',
            'params' => [
                'source' => "(ns app.main\n  (:require app.calc :as calc))\n",
                'uri' => self::$projectDir . '/src/app/main.phel',
            ],
        ], JSON_THROW_ON_ERROR);

        $result = $this->phel(['api-daemon'], $request . "\n");

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        foreach (explode("\n", trim($result->stdout)) as $line) {
            json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }

        self::assertStringContainsString('loading app.calc', $result->stderr);
    }

    public function test_mcp_answers_with_json_lines_only(): void
    {
        $request = json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ],
                'name' => 'analyze',
                'arguments' => ['path' => 'src/app/main.phel'],
            ],
        ], JSON_THROW_ON_ERROR);

        // stdin stays open until the reply: closed stdin starts the shutdown grace.
        $result = $this->phel(['mcp'], $request . "\n", 1);

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        $lines = explode("\n", trim($result->stdout));
        self::assertCount(1, $lines, $result->stdout);
        $reply = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $reply['id']);
        // What app.calc prints while it loads stays in the worker child's own output.
        self::assertFalse($reply['result']['isError'], $lines[0]);
    }

    /**
     * @param list<string> $args
     */
    private function phel(array $args, ?string $stdin = null, ?int $closeStdinAfterLines = null): Subprocess
    {
        return Subprocess::run(
            [PHP_BINARY, self::repoRoot() . '/bin/phel', ...$args],
            self::$projectDir,
            $stdin,
            null,
            $closeStdinAfterLines,
        );
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 4);
    }

    private function projectFileUrl(string $name): string
    {
        return 'file:///' . ltrim(str_replace('\\', '/', self::$projectDir), '/') . '/' . $name;
    }
}
