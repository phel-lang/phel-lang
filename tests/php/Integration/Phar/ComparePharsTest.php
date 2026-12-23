<?php

declare(strict_types=1);

namespace PhelTest\Integration\Phar;

use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function copy;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function hash_file;
use function mkdir;
use function pack;
use function random_bytes;
use function strlen;
use function strpos;
use function substr;
use function substr_replace;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * `attest-release.yml` signs a released archive when this script finds the same
 * in the one that it has rebuilt.
 */
final class ComparePharsTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-compare-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->change('released.phar', <<<'PHP'
            $phar['src/a.php'] = str_repeat('<?php echo 1;', 50);
            $phar['src/b.php'] = '<?php echo 2;';
            $phar->setMetadata(['composer' => '2.11.4']);
            PHP);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_the_compression_does_not_count(): void
    {
        copy($this->directory . '/released.phar', $this->directory . '/rebuilt.phar');
        $this->change('rebuilt.phar', '$phar->compressFiles(Phar::GZ);');
        $this->setTimes('released.phar');
        $this->setTimes('rebuilt.phar');

        self::assertNotSame(hash_file('sha256', $this->directory . '/released.phar'), hash_file('sha256', $this->directory . '/rebuilt.phar'));

        $result = $this->compare('rebuilt.phar');
        self::assertSame([0, "Same content: 2 files\n"], [$result->exitCode, $result->stdout], $result->stderr);
    }

    public function test_other_file_times_are_a_difference(): void
    {
        copy($this->directory . '/released.phar', $this->directory . '/rebuilt.phar');
        $this->setTimes('rebuilt.phar');

        $result = $this->compare('rebuilt.phar');
        self::assertSame([1, "Different: 2\n  /src/a.php\n  /src/b.php\n"], [$result->exitCode, $result->stdout], $result->stderr);
    }

    #[DataProvider('differences')]
    public function test_a_difference_is_named(string $change, string $named): void
    {
        copy($this->directory . '/released.phar', $this->directory . '/rebuilt.phar');
        $this->change('rebuilt.phar', $change);

        $result = $this->compare('rebuilt.phar');
        self::assertSame(1, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringContainsString($named, $result->stdout);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function differences(): iterable
    {
        yield 'other content' => ["\$phar['src/b.php'] = '<?php echo 3;';", "\n  /src/b.php\n"];
        yield 'one file more' => ["\$phar['src/c.php'] = '<?php';", '/src/c.php (only in the second)'];
        yield 'one file less' => ["unset(\$phar['src/b.php']);", '/src/b.php (only in the first)'];
        yield 'other permissions' => ["\$phar['src/b.php']->chmod(0o777);", "\n  /src/b.php\n"];
        yield 'metadata of a file' => ["\$phar['src/b.php']->setMetadata('x');", "\n  /src/b.php\n"];
        yield 'metadata of the archive' => ["\$phar->setMetadata(['composer' => '2.8.12']);", "\n  the metadata\n"];
        yield 'what runs first' => ["\$phar->setStub('<?php echo 1; __HALT_COMPILER();');", "\n  the stub\n"];
    }

    public function test_a_file_that_is_no_archive_is_not_the_same(): void
    {
        file_put_contents($this->directory . '/broken.phar', 'no archive');

        self::assertSame(2, $this->compare('broken.phar')->exitCode);
        self::assertSame(2, $this->compare('missing.phar')->exitCode);
    }

    private function compare(string $file): Subprocess
    {
        return Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 4) . '/build/compare-phars.php', 'released.phar', $file],
            $this->directory,
        );
    }

    /**
     * PHP gives every file it compresses the current time, and has no way to set
     * it. This writes one time into the manifest and signs the archive again.
     */
    private function setTimes(string $file): void
    {
        $path = $this->directory . '/' . $file;
        $archive = (string) file_get_contents($path);
        foreach (['src/a.php', 'src/b.php'] as $name) {
            $afterNameAndSize = (int) strpos($archive, $name) + strlen($name) + 4;
            $archive = substr_replace($archive, pack('V', 1_700_000_000), $afterNameAndSize, 4);
        }

        $signed = substr($archive, 0, -40);
        file_put_contents($path, $signed . hash('sha256', $signed, true) . substr($archive, -8));
    }

    private function change(string $file, string $code): void
    {
        $result = Subprocess::run(
            [PHP_BINARY, '-d', 'phar.readonly=0', '-r', '$phar = new Phar($argv[1]); ' . $code, $file],
            $this->directory,
        );
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
    }
}
