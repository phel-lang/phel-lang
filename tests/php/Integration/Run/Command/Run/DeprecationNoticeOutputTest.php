<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\IsolatedBuildCacheTrait;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function basename;
use function bin2hex;
use function dirname;
use function escapeshellarg;
use function explode;
use function file;
use function file_put_contents;
use function glob;
use function json_decode;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Drives the real `bin/phel` as a subprocess and pins what a user sees on
 * stderr, because the noise this fixes was produced by PHP rather than by
 * Phel: `trigger_error()` rendered every notice twice and stamped the
 * `@internal` class that raised it onto each line (#3262).
 */
final class DeprecationNoticeOutputTest extends TestCase
{
    use IsolatedBuildCacheTrait;
    use RemoveDirTrait;

    private string $repoRoot;

    private string $projectDir;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 6);
        $this->projectDir = sys_get_temp_dir() . '/phel-deprecation-notice-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/src', 0o755, true);

        mkdir($this->projectDir . '/vendor', 0o755, true);
        file_put_contents(
            $this->projectDir . '/vendor/autoload.php',
            sprintf("<?php return require '%s/vendor/autoload.php';\n", $this->repoRoot),
        );

        file_put_contents(
            $this->projectDir . '/phel-config.php',
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "use Phel\\Config\\PhelConfig;\n\n"
            . "return new PhelConfig()->withSrcDirs(['src'])->withVendorDir('');\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectDir);
    }

    /**
     * Both spellings run: the notice must not send a user to one that does not compile.
     */
    #[DataProvider('provideLowerCaseHostNames')]
    public function test_the_notice_names_a_spelling_that_works(string $old, string $advice, string $use, string $new, string $output): void
    {
        file_put_contents($this->projectDir . '/vendor/autoload.php', sprintf(<<<'PHP'
<?php
namespace acme\tools {
    function run(): string { return 'ran'; }
    function Upper(): string { return 'upper'; }
    final class Box { public const SIZE = 3; public static function make(): string { return 'box'; } }
    final class small { public static function make(): string { return 'small'; } }
}
namespace { return require '%s/vendor/autoload.php'; }
PHP, $this->repoRoot));

        file_put_contents($this->projectDir . '/src/old.phel', "(ns app.old)\n(defstruct Point [x])\n(defenum Color :red :green)\n(print {$old})\n");
        [$exitCode, $stdout, $stderr] = $this->runPhel(['run', 'src/old.phel']);
        self::assertSame([0, $output], [$exitCode, trim($stdout)], $stderr);
        self::assertStringContainsString($advice . '. The backslash form', $stderr);

        file_put_contents($this->projectDir . '/src/new.phel', "(ns app.new{$use})\n(defstruct Point [x])\n(defenum Color :red :green)\n(print {$new})\n");
        [$exitCode, $stdout, $stderr] = $this->runPhel(['run', 'src/new.phel']);
        self::assertSame([0, $output], [$exitCode, trim($stdout)], $stderr);
        self::assertStringNotContainsString('deprecated', $stderr);
    }

    public function test_the_notice_does_not_load_the_class_it_names(): void
    {
        file_put_contents($this->projectDir . '/vendor/NeedsMissing.php', "<?php\nnamespace opt\\tools;\nfinal class NeedsMissing extends \\Not\\Installed {}\n");
        file_put_contents($this->projectDir . '/vendor/autoload.php', sprintf(<<<'PHP'
<?php
spl_autoload_register(static fn(string $class) => $class === 'opt\tools\NeedsMissing' ? require __DIR__ . '/NeedsMissing.php' : null);
return require '%s/vendor/autoload.php';
PHP, $this->repoRoot));
        file_put_contents($this->projectDir . '/src/main.phel', "(ns app.main)\n(defn unused [] (new \\opt\\tools\\NeedsMissing))\n(print \"ok\")\n");

        [$exitCode, $stdout, $stderr] = $this->runPhel(['run', 'src/main.phel']);

        self::assertSame([0, 'ok'], [$exitCode, trim($stdout)], $stderr);
        self::assertStringContainsString("e.g. 'opt.tools.NeedsMissing'", $stderr);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function provideLowerCaseHostNames(): iterable
    {
        $dotted = "use dot ('.') instead, e.g. ";
        $box = '(:use acme.tools.Box :as Box)';

        yield 'a class' => ['(php/get_class (new \\acme\\tools\\Box))', $dotted . "'acme.tools.Box', and import it to reach a member: '{$box}'", '', '(php/get_class (new acme.tools.Box))', 'acme\\tools\\Box'];
        yield 'a static method' => ['(\\acme\\tools\\Box/make)', $dotted . "'acme.tools.Box', and import it to reach a member: '{$box}'", ' ' . $box, '(Box/make)', 'box'];
        yield 'a constant' => ['\\acme\\tools\\Box/SIZE', "import the class with '{$box}' and write 'Box/SIZE'", ' ' . $box, 'Box/SIZE', '3'];
        yield 'a lower-case class' => ['(\\acme\\tools\\small/make)', "import it to reach a member: '(:use acme.tools.small :as Small)'", ' (:use acme.tools.small :as Small)', '(Small/make)', 'small'];
        yield 'a function' => ['(\\acme\\tools\\run)', "write the PHP function as 'php/acme.tools.run'", '', '(php/acme.tools.run)', 'ran'];
        yield 'an upper-case function' => ['(\\acme\\tools\\Upper)', "write the PHP function as 'php/acme.tools.Upper'", '', '(php/acme.tools.Upper)', 'upper'];
        yield 'a member of a type of the same file' => ['(.-name \\app\\old\\Color/red)', "write 'Color/red'", '', '(.-name Color/red)', 'red'];
        yield 'a type of the same file' => ['(.-x (new \\app\\old\\Point 1))', $dotted . "'app.old.Point'", '', '(.-x (new app.new.Point 1))', '1'];
    }

    public function test_one_deprecated_separator_prints_one_notice_naming_the_users_file(): void
    {
        $this->writeSeparatorNs();

        [$exitCode, $stdout, $stderr] = $this->runPhel(['run', 'src/main.phel']);
        [, , $warmStderr] = $this->runPhel(['run', 'src/main.phel']);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame("hi\n", $stdout);
        // The path is the one the user typed, openable from where they ran.
        $expected = "deprecated: Backslash ('\\') namespace separator in symbol 'dep\\main' at src/main.phel:1;"
            . " use dot ('.') instead, e.g. 'dep.main'."
            . ' The backslash form will be removed in a future release.';
        self::assertSame($expected, trim($stderr));
        self::assertSame($expected, trim($warmStderr));
    }

    public function test_the_notice_names_no_phel_internal_file_and_no_synthetic_source(): void
    {
        $this->writeSeparatorNs();

        [, , $stderr] = $this->runPhel(['run', 'src/main.phel']);

        self::assertStringStartsWith('deprecated: ', trim($stderr));
        self::assertCount(1, explode("\n", trim($stderr)));
        self::assertStringNotContainsString('ErrorNotice.php', $stderr);
        self::assertStringNotContainsString('string:1', $stderr);
    }

    public function test_an_opt_in_deprecation_stays_silent_without_the_flag(): void
    {
        $this->writeSuperseded();

        [$exitCode, $stdout, $stderr] = $this->runPhel(['run', 'src/superseded.phel']);

        self::assertSame(0, $exitCode, $stderr);
        self::assertSame("hi\n", $stdout);
        self::assertSame('', trim($stderr));
    }

    public function test_an_opt_in_deprecation_prints_one_notice_with_the_flag(): void
    {
        $this->writeSuperseded();

        [$exitCode, , $stderr] = $this->runPhel(['run', '--warn-deprecations', 'src/superseded.phel']);

        self::assertSame(0, $exitCode, $stderr);
        self::assertCount(1, explode("\n", trim($stderr)));
        self::assertStringStartsWith("deprecated: Definition 'phel.core/to-php-array'", trim($stderr));
        self::assertStringContainsString(' used at src/superseded.phel:2 ', $stderr);
    }

    public function test_a_file_the_run_does_not_load_reports_nothing_cold_or_warm(): void
    {
        $this->writeSource('main.phel', "(ns dep.main)\n(println \"hi\")\n");
        $this->writeSource('unloaded.phel', "(ns dep\\unloaded)\n");

        [$coldExit, $coldStdout, $coldStderr] = $this->runPhel(['run', 'src/main.phel']);
        [, , $warmStderr] = $this->runPhel(['run', 'src/main.phel']);

        self::assertSame(0, $coldExit, $coldStderr);
        self::assertSame("hi\n", $coldStdout);
        self::assertSame('', trim($coldStderr));
        self::assertSame('', trim($warmStderr));
        self::assertSame([], $this->cachedDeprecationsOf('main.phel'));
    }

    public function test_a_loaded_file_reports_its_own_notice_cold_and_warm(): void
    {
        $this->writeSource('main.phel', "(ns dep.main\n  (:require dep.lib))\n(println \"hi\")\n");
        $this->writeSource('lib.phel', "(ns dep\\lib)\n");
        $this->writeSource('unloaded.phel', "(ns dep\\unloaded)\n");

        [$coldExit, , $coldStderr] = $this->runPhel(['run', 'src/main.phel']);
        [, , $warmStderr] = $this->runPhel(['run', 'src/main.phel']);

        self::assertSame(0, $coldExit, $coldStderr);
        foreach ([$coldStderr, $warmStderr] as $stderr) {
            self::assertCount(1, explode("\n", trim($stderr)), $stderr);
            self::assertStringContainsString("symbol 'dep\\lib'", $stderr);
        }

        self::assertSame([], $this->cachedDeprecationsOf('main.phel'));
        self::assertCount(1, $this->cachedDeprecationsOf('lib.phel'));
    }

    private function writeSeparatorNs(): void
    {
        $this->writeSource('main.phel', "(ns dep\\main)\n(println \"hi\")\n");
    }

    /**
     * A deprecated *definition*, which is what the opt-in channel still carries:
     * the four superseded syntax forms became hard errors at 1.0.0 (#2877).
     */
    private function writeSuperseded(): void
    {
        $this->writeSource('superseded.phel', "(ns dep.superseded)\n(to-php-array [1 2])\n(println \"hi\")\n");
    }

    private function writeSource(string $name, string $code): void
    {
        file_put_contents($this->projectDir . '/src/' . $name, $code);
    }

    /**
     * @return list<array{message: string, announced: bool}>
     */
    private function cachedDeprecationsOf(string $name): array
    {
        $files = (array) glob($this->projectDir . '/.phel/cache/compiled/dep.' . basename($name, '.phel') . '__*.php');
        self::assertCount(1, $files);
        [, , , $entry] = explode(' ', (string) file((string) $files[0])[0], 4);

        return json_decode($entry, true, flags: JSON_THROW_ON_ERROR)['deprecations'];
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout and stderr
     */
    private function runPhel(array $arguments): array
    {
        $args = '';
        foreach ($arguments as $argument) {
            $args .= ' ' . escapeshellarg($argument);
        }

        $cmd = 'cd ' . escapeshellarg($this->projectDir)
            . ' && php -d memory_limit=256M ' . escapeshellarg($this->repoRoot . '/bin/phel') . $args;

        $process = Subprocess::run($cmd);

        return [$process->exitCode, $process->stdout, $process->stderr];
    }
}
