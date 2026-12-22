<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Run;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\SharedCompiledLibrary;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;
use function var_export;

use const PHP_BINARY;

/**
 * `(load ...)` takes the same file on the first run, from the cache and in each
 * command.
 */
final class LoadTheSameFileTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-load-same-' . bin2hex(random_bytes(6));
        $this->write('vendor/autoload.php', sprintf('<?php return require %s;', var_export(dirname(__DIR__, 6) . '/vendor/autoload.php', true)));
        $this->write('phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src', 'lib'])->withTestDirs(['tests']);\n");
        SharedCompiledLibrary::copyTo($this->directory . '/.phel/cache');
    }

    protected function tearDown(): void
    {
        SharedCompiledLibrary::keepFrom($this->directory . '/.phel/cache');
        $this->removeDir($this->directory);
    }

    public function test_a_script_takes_its_own_part_first(): void
    {
        $this->write('scripts/solo.phel', '(ns solo.main) (load "solo/part") (println part)');
        $this->write('scripts/solo/part.phel', '(in-ns solo.main) (def part "of the script")');
        $this->write('src/solo/solo/part.phel', '(in-ns solo.main) (def part "of the project")');

        self::assertSame("of the script\n", $this->phel('run', 'scripts/solo.phel'), 'compiled');
        self::assertSame("of the script\n", $this->phel('run', 'scripts/solo.phel'), 'from the cache');

        unlink($this->directory . '/scripts/solo/part.phel');
        self::assertSame("of the project\n", $this->phel('run', 'scripts/solo.phel'), 'compiled');
        self::assertSame("of the project\n", $this->phel('run', 'scripts/solo.phel'), 'from the cache');
    }

    public function test_a_file_in_another_source_directory_is_found_by_each_command(): void
    {
        $this->write('src/app/main.phel', '(ns app.main) (load "main/part") (load "/shared/extra") (defn text [] (str part extra)) (println (text))');
        $this->write('lib/app/main/part.phel', '(in-ns app.main) (def part "part")');
        $this->write('lib/shared/extra.phel', '(in-ns app.main) (def extra "+extra")');
        $this->write('tests/main_test.phel', '(ns tests.main-test (:require phel.test :refer [deftest is]) (:require app.main :as m)) (deftest t (is (= "part+extra" (m/text))))');

        self::assertStringContainsString('Passed: 1', $this->phel('test'), 'compiled');
        self::assertStringContainsString('Passed: 1', $this->phel('test'), 'from the cache');
        self::assertSame("part+extra\n", $this->phel('run', 'src/app/main.phel'));
        self::assertStringContainsString('part+extra', $this->phel('eval', '(do (require (quote app.main)) nil)'));
    }

    public function test_load_file_of_a_copy_takes_the_parts_of_the_copy(): void
    {
        foreach (['src/app', 'copy'] as $place) {
            $this->write($place . '/main.phel', '(ns app.main) (load "main/part") (println part)');
            $this->write($place . '/main/part.phel', sprintf('(in-ns app.main) (def part "%s")', $place));
        }

        self::assertStringStartsWith("src/app\ncopy\n", $this->phel('eval', '(do (load-file "src/app/main.phel") (load-file "copy/main.phel") nil)'));
    }

    /**
     * As Clojure writes it (#4311).
     */
    public function test_a_part_can_quote_the_namespace(): void
    {
        $this->write('src/app/main.phel', '(ns app.main) (load "main/part") (println part)');
        $this->write('src/app/main/part.phel', "(in-ns 'app.main) (def part :part)");

        self::assertSame(":part\n", $this->phel('run', 'src/app/main.phel'), 'compiled');
        self::assertSame(":part\n", $this->phel('run', 'src/app/main.phel'), 'from the cache');
        self::assertStringContainsString('No lint issues found', $this->phel('lint'));
    }

    /**
     * It has no value, as in Clojure.
     */
    public function test_a_load_can_stand_where_a_value_does(): void
    {
        $this->write('src/app/main.phel', '(ns app.main) (def loaded [(load "main/part") (if (load "main/part") 1 2)]) (println loaded part)');
        $this->write('src/app/main/part.phel', '(in-ns app.main) (def part "part")');

        self::assertSame("[nil 2] part\n", $this->phel('run', 'src/app/main.phel'), 'compiled');
        self::assertSame("[nil 2] part\n", $this->phel('run', 'src/app/main.phel'), 'from the cache');
    }

    private function phel(string ...$arguments): string
    {
        $result = Subprocess::run([PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', ...$arguments], $this->directory, env: Subprocess::ownStateEnvironment());
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);

        return $result->stdout;
    }

    private function write(string $path, string $content): void
    {
        $file = $this->directory . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }

        file_put_contents($file, $content);
    }
}
