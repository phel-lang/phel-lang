<?php

declare(strict_types=1);

namespace PhelTest\Unit\Console\Application;

use Phel\Console\Application\ArgvInputSanitizer;
use Phel\Run\Infrastructure\Command\RunCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputOption;

use function array_slice;
use function explode;

final class ArgvInputSanitizerTest extends TestCase
{
    #[DataProvider('terminatedRunArguments')]
    public function test_an_explicit_option_terminator_preserves_the_path_and_script_arguments(array $argv): void
    {
        self::assertSame($argv, $this->sanitizer()->sanitize($argv));
    }

    public static function terminatedRunArguments(): iterable
    {
        yield 'plain path' => [['phel', 'run', '--', 'main.phel', 'a', 'b']];
        yield 'run options' => [['phel', 'run', '-t', '--', 'main.phel', '-x']];
        yield 'option looking path' => [['phel', 'run', '--', '--debug', '--', '-x']];
        yield 'deprecation looking path' => [['phel', 'run', '--', '--warn-deprecations', 'a']];
        yield 'empty tail' => [['phel', 'run', '--']];
        yield 'global option' => [['phel', '--no-ansi', 'run', '--', 'main.phel', '-x']];
        yield 'script delimiters' => [['phel', 'run', '--', 'main.phel', '--', '-x', '--']];
    }

    public function test_a_path_to_a_file_runs_it(): void
    {
        self::assertSame(
            ['phel', '-v', 'run', __FILE__, '--', 'a', '--flag'],
            $this->sanitizer()->sanitize(['phel', '-v', __FILE__, 'a', '--flag']),
        );
    }

    public function test_a_path_to_nothing_is_left_for_the_console_to_report(): void
    {
        $argv = ['phel', './nope.phel', 'a'];

        self::assertSame($argv, $this->sanitizer()->sanitize($argv));
    }

    public function test_returns_argv_unchanged_when_not_a_run_invocation(): void
    {
        $argv = ['phel', 'test', '--filter=foo'];

        self::assertSame($argv, $this->sanitizer()->sanitize($argv));
    }

    public function test_returns_argv_unchanged_when_argv_too_short(): void
    {
        $argv = ['phel'];

        self::assertSame($argv, $this->sanitizer()->sanitize($argv));
    }

    public function test_keeps_bare_run_invocation_as_is(): void
    {
        $argv = ['phel', 'run'];

        self::assertSame(['phel', 'run'], $this->sanitizer()->sanitize($argv));
    }

    public function test_collects_single_option_before_command(): void
    {
        $argv = ['phel', 'run', '-t', 'cmd'];

        self::assertSame(
            ['phel', 'run', '-t', 'cmd'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_collects_multiple_options_before_command(): void
    {
        $argv = ['phel', 'run', '-t', '--with-time', '--clear-opcache', 'cmd'];

        self::assertSame(
            ['phel', 'run', '-t', '--with-time', '--clear-opcache', 'cmd'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_only_options_without_command(): void
    {
        $argv = ['phel', 'run', '--with-time'];

        self::assertSame(
            ['phel', 'run', '--with-time'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_separates_command_args_with_double_dash(): void
    {
        $argv = ['phel', 'run', '-t', 'cmd', 'arg1', 'arg2'];

        self::assertSame(
            ['phel', 'run', '-t', 'cmd', '--', 'arg1', 'arg2'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_unknown_option_is_treated_as_command(): void
    {
        // --foo is not a known RUN_OPTION, so option collection stops and it
        // becomes the command token; the rest is forwarded after a separator.
        $argv = ['phel', 'run', '--foo', 'arg1'];

        self::assertSame(
            ['phel', 'run', '--foo', '--', 'arg1'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_command_args_following_command_without_run_options(): void
    {
        $argv = ['phel', 'run', 'cmd', 'arg1'];

        self::assertSame(
            ['phel', 'run', 'cmd', '--', 'arg1'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_collects_stack_trace_and_debug_before_the_path(): void
    {
        $argv = ['phel', 'run', '--stack-trace', '--debug', 'app.phel'];

        self::assertSame(
            ['phel', 'run', '--stack-trace', '--debug=', 'app.phel'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    /**
     * @param list<string> $argv
     * @param list<string> $expected
     */
    #[DataProvider('globalOptionsBeforeRun')]
    public function test_global_options_before_the_command_keep_script_arguments(array $argv, array $expected): void
    {
        self::assertSame($expected, $this->sanitizer()->sanitize($argv));
    }

    public static function globalOptionsBeforeRun(): iterable
    {
        yield 'no-ansi' => [
            ['phel', '--no-ansi', 'run', 'app.phel', '--flag=value', 'two'],
            ['phel', '--no-ansi', 'run', 'app.phel', '--', '--flag=value', 'two'],
        ];
        yield 'verbose with alias' => [
            ['phel', '-v', 'r', 'app.phel', '-x'],
            ['phel', '-v', 'r', 'app.phel', '--', '-x'],
        ];
        yield 'bare debug after a global option' => [
            ['phel', '--no-ansi', 'run', '--debug', 'app.phel'],
            ['phel', '--no-ansi', 'run', '--debug=', 'app.phel'],
        ];
        yield 'warn-deprecations before run' => [
            ['phel', '--warn-deprecations', 'run', 'app.phel', '--flag=value'],
            ['phel', '--warn-deprecations', 'run', 'app.phel', '--', '--flag=value'],
        ];
        yield 'not a run command' => [
            ['phel', '--no-ansi', 'test', '--filter', 'x'],
            ['phel', '--no-ansi', 'test', '--filter', 'x'],
        ];
    }

    public function test_keeps_the_filter_of_a_debug_option_given_with_a_value(): void
    {
        $argv = ['phel', 'run', '--debug=core', 'app.phel', 'arg1'];

        self::assertSame(
            ['phel', 'run', '--debug=core', 'app.phel', '--', 'arg1'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_collects_the_deprecation_flag_before_the_path(): void
    {
        $argv = ['phel', 'run', '--warn-deprecations', 'app.phel', 'arg1'];

        self::assertSame(
            ['phel', 'run', '--warn-deprecations', 'app.phel', '--', 'arg1'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    public function test_forwards_options_after_the_path_to_the_script(): void
    {
        $argv = ['phel', 'run', 'app.phel', '--debug', '--stack-trace', '--warn-deprecations', '-t'];

        self::assertSame(
            ['phel', 'run', 'app.phel', '--', '--debug', '--stack-trace', '--warn-deprecations', '-t'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryRunOption(): iterable
    {
        foreach (new RunCommand()->getDefinition()->getOptions() as $option) {
            yield '--' . $option->getName() => ['--' . $option->getName()];

            if ($option->getShortcut() !== null) {
                yield '-' . $option->getShortcut() => ['-' . $option->getShortcut()];
            }
        }
    }

    /**
     * A new option on `RunCommand` must reach Symfony as an option, not be
     * read as the path.
     */
    #[DataProvider('provideEveryRunOption')]
    public function test_collects_every_option_the_run_command_declares(string $option): void
    {
        $result = $this->sanitizer()->sanitize(['phel', 'run', $option, 'app.phel', 'arg1']);

        self::assertSame('app.phel', $result[3] ?? null, $option);
        self::assertSame(['--', 'arg1'], array_slice($result, 4), $option);
    }

    public function test_the_run_alias_is_sanitized_like_run(): void
    {
        $argv = ['phel', 'r', '--stack-trace', '--debug', 'app.phel', 'arg1'];

        self::assertSame(
            ['phel', 'r', '--stack-trace', '--debug=', 'app.phel', '--', 'arg1'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryApplicationOption(): iterable
    {
        foreach (new Application()->getDefinition()->getOptions() as $option) {
            yield '--' . $option->getName() => ['--' . $option->getName()];

            if ($option->isNegatable()) {
                yield '--no-' . $option->getName() => ['--no-' . $option->getName()];
            }

            foreach (explode('|', (string) $option->getShortcut()) as $shortcut) {
                if ($shortcut !== '') {
                    yield '-' . $shortcut => ['-' . $shortcut];
                }
            }
        }
    }

    /**
     * Symfony's own options (`-v`, `-q`, `--no-ansi`, ...) are options of every
     * command, so they are not the path either.
     */
    #[DataProvider('provideEveryApplicationOption')]
    public function test_collects_every_application_option_before_the_path(string $option): void
    {
        $result = $this->sanitizer()->sanitize(['phel', 'run', $option, 'app.phel', 'arg1']);

        self::assertSame(['phel', 'run', $option, 'app.phel', '--', 'arg1'], $result);
    }

    public function test_forwards_application_options_after_the_path_to_the_script(): void
    {
        $argv = ['phel', 'run', 'app.phel', '-v', '--no-ansi'];

        self::assertSame(
            ['phel', 'run', 'app.phel', '--', '-v', '--no-ansi'],
            $this->sanitizer()->sanitize($argv),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideShortOptionClusters(): iterable
    {
        yield '-vv' => ['-vv'];
        yield '-vvv' => ['-vvv'];
        yield '-vq' => ['-vq'];
        yield '-tvn' => ['-tvn'];
        yield '-vt' => ['-vt'];
    }

    #[DataProvider('provideShortOptionClusters')]
    public function test_collects_a_cluster_of_short_options_before_the_path(string $cluster): void
    {
        $result = $this->sanitizer()->sanitize(['phel', 'run', $cluster, 'app.phel', 'arg1']);

        self::assertSame(['phel', 'run', $cluster, 'app.phel', '--', 'arg1'], $result);
    }

    #[DataProvider('provideUnknownShortOptionClusters')]
    public function test_a_cluster_with_an_undeclared_letter_is_the_command_token(string $cluster): void
    {
        $result = $this->sanitizer()->sanitize(['phel', 'run', $cluster, 'arg1']);

        self::assertSame(['phel', 'run', $cluster, '--', 'arg1'], $result);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnknownShortOptionClusters(): iterable
    {
        yield '-vZ' => ['-vZ'];
        yield '-Zv' => ['-Zv'];
    }

    public function test_a_short_option_that_takes_a_value_consumes_the_rest_of_the_cluster(): void
    {
        $result = $this->clusterSanitizer()->sanitize(['phel', 'run', '-vbvalue', 'app.phel']);

        self::assertSame(['phel', 'run', '-vbvalue', 'app.phel'], $result);
    }

    public function test_a_trailing_short_option_with_a_required_value_takes_the_next_token(): void
    {
        $result = $this->clusterSanitizer()->sanitize(['phel', 'run', '-vb', 'value', 'app.phel', 'arg1']);

        self::assertSame(['phel', 'run', '-vb', 'value', 'app.phel', '--', 'arg1'], $result);
    }

    public function test_a_trailing_short_option_with_an_optional_value_does_not_take_the_path(): void
    {
        $result = $this->clusterSanitizer()->sanitize(['phel', 'run', '-vc', 'app.phel']);

        self::assertSame(['phel', 'run', '-v', '--copt=', 'app.phel'], $result);
    }

    private function clusterSanitizer(): ArgvInputSanitizer
    {
        $run = new Command('run');
        $run->addOption('bopt', 'b', InputOption::VALUE_REQUIRED);
        $run->addOption('copt', 'c', InputOption::VALUE_OPTIONAL);

        return new ArgvInputSanitizer($run, new Application()->getDefinition());
    }

    private function sanitizer(): ArgvInputSanitizer
    {
        return new ArgvInputSanitizer(new RunCommand(), new Application()->getDefinition());
    }
}
