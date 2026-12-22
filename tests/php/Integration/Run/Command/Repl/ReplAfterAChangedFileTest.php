<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Repl;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\TestCase;

use function array_diff_key;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function getenv;
use function mkdir;
use function random_bytes;
use function sprintf;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * The start of a REPL reads the `ns` form of each file that changed since the
 * last scan. It stays in `user`, where its helpers are.
 */
final class ReplAfterAChangedFileTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-repl-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/src/app', 0o700, true);
        file_put_contents($this->directory . '/phel-config.php', "<?php\nreturn (new \\Phel\\Config\\PhelConfig())->withSrcDirs(['src'])->withTestDirs([]);\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_it_requires_a_file_that_was_just_saved(): void
    {
        foreach (['one', 'two', 'three'] as $text) {
            file_put_contents($this->directory . '/src/app/page.phel', sprintf('(ns app.page) (defn text [] "%s")', $text));

            $output = $this->repl("(require 'app.page)\n(println *ns* (app.page/text))\n");

            self::assertStringContainsString('user ' . $text, $output);
            self::assertStringNotContainsString('Cannot resolve', $output);
        }
    }

    private function repl(string $input): string
    {
        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'repl'],
            $this->directory,
            stdin: $input,
            // A cache of its own, since the tests share one otherwise.
            env: array_diff_key(getenv(), ['PHEL_CACHE_DIR' => '', 'PHEL_TEST_SHARED_CACHE_DIR' => '']),
        );

        return $result->stdout . $result->stderr;
    }
}
