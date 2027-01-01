<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Infrastructure\Cache;

use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Build\Infrastructure\Cache\CompiledCodeCache;
use Phel\Shared\SourceMap\SupersededSourceMaps;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function file;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function mkdir;
use function realpath;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class CompiledCodeCacheTest extends TestCase
{
    use RemoveDirTrait;

    private string $cacheDir;

    private string $sourceFile;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/phel-test-' . uniqid('', true);
        $this->sourceFile = $this->cacheDir . '/test.phel';
    }

    protected function tearDown(): void
    {
        SupersededSourceMaps::reset();
        $this->removeDirNowAndAtShutdown($this->cacheDir);
    }

    public function test_an_entry_is_found_for_its_key_only(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        self::assertNull($cache->find($this->sourceFile, 'test\\namespace', 'key'));

        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key'), '$x = 1;');

        self::assertNotNull($cache->find($this->sourceFile, 'test\\namespace', 'key'));
        self::assertNull($cache->find($this->sourceFile, 'test\\namespace', 'ke'));
        self::assertNull($cache->find($this->sourceFile, 'test\\namespace', 'other'));
        self::assertNull($cache->find($this->cacheDir . '/other.phel', 'test\\namespace', 'key'));
    }

    public function test_another_process_finds_all_that_goes_with_the_code(): void
    {
        $entry = new CompiledEntry(
            'key',
            ['/src/app/first.phel' => 'hash-1'],
            ['/src/app/"second" ?>.phel' => 'hash-2'],
            ['app.other' => 'key-of-other'],
            [
                'refers' => ['ñandú' => ['ns' => null, 'name' => 'app.lib']],
                'require_aliases' => [],
                'use_aliases' => ['Name' => ['ns' => null, 'name' => '\\App\\Name', 'default_alias' => true]],
            ],
            [['message' => "a form\nis deprecated", 'announced' => true]],
            ['app.lib' => ['point', 'line']],
        );

        new CompiledCodeCache($this->cacheDir)->put($this->sourceFile, 'test\\namespace', $entry, '$x = 1;');

        self::assertEquals($entry, new CompiledCodeCache($this->cacheDir)->find($this->sourceFile, 'test\\namespace', 'key'));
    }

    /**
     * The source map of the code starts on the second line.
     */
    public function test_the_entry_takes_one_line_of_the_file_with_the_code(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $entry = new CompiledEntry('key', ["/a\nb ?><b>.phel" => 'hash'], [], [], ['refers' => [], 'require_aliases' => [], 'use_aliases' => []], []);

        $cache->put($this->sourceFile, 'test\\namespace', $entry, "// /src/test.phel\n// ;;AACA\nreturn 42;");

        $path = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        self::assertSame("// /src/test.phel\n", file($path)[1] ?? null);
        self::assertSame(42, require $path);
    }

    public function test_a_file_that_another_version_wrote_is_no_entry(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key'), '$x = 1;');

        $path = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');

        foreach (['', "<?php\n\$x = 1;", '<?php // key', "<?php // key {\"before\":[]\n\$x = 1;"] as $content) {
            file_put_contents($path, $content);
            self::assertNull($cache->find($this->sourceFile, 'test\\namespace', 'key'), $content);
        }
    }

    public function test_code_that_is_not_valid_php_is_not_stored(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key'), 'not php {{{');

        self::assertFileDoesNotExist($cache->getCompiledPath($this->sourceFile, 'test\\namespace'));
    }

    public function test_source_path_spellings_share_one_entry(): void
    {
        mkdir($this->cacheDir . '/nested', 0o700, true);
        file_put_contents($this->sourceFile, '(ns test)');
        $alias = $this->cacheDir . '/nested/../test.phel';
        $cache = new CompiledCodeCache($this->cacheDir);

        $cache->put($this->sourceFile, 'test', $this->entry('key'), '$x = 1;');
        $cache->put($alias, 'test', $this->entry('key'), '$x = 1;');

        self::assertSame($cache->getCompiledPath($this->sourceFile, 'test'), $cache->getCompiledPath($alias, 'test'));
        self::assertNotNull($cache->find($alias, 'test', 'key'));
        self::assertCount(1, (array) glob($this->cacheDir . '/compiled/*.php'));
    }

    public function test_an_entry_can_be_removed_after_its_source_is_deleted(): void
    {
        mkdir($this->cacheDir . '/nested', 0o700, true);
        file_put_contents($this->sourceFile, '(ns test)');
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test', $this->entry('key'), '$x = 1;');

        unlink($this->sourceFile);
        $cache->remove($this->cacheDir . '/nested/../test.phel', 'test');

        self::assertNull($cache->find($this->sourceFile, 'test', 'key'));
        self::assertSame([], glob($this->cacheDir . '/compiled/*.php'));
    }

    public function test_file_symlinks_keep_their_caller_directory_identity(): void
    {
        mkdir($this->cacheDir . '/alias', 0o700, true);
        file_put_contents($this->sourceFile, '(ns test)');
        $alias = $this->cacheDir . '/alias/test.phel';
        if (!@symlink($this->sourceFile, $alias)) {
            self::markTestSkipped('File symlinks are unavailable.');
        }

        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test', $this->entry('key'), '$caller = "original";');
        $cache->put($alias, 'test', $this->entry('key'), '$caller = "alias";');

        self::assertStringContainsString('"original"', (string) file_get_contents($cache->getCompiledPath($this->sourceFile, 'test')));
        self::assertStringContainsString('"alias"', (string) file_get_contents($cache->getCompiledPath($alias, 'test')));
    }

    public function test_the_files_of_a_split_namespace_have_an_entry_each(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $first = $this->cacheDir . '/first.phel';
        $second = $this->cacheDir . '/second.phel';
        $cache->put($first, 'shared\\ns', $this->entry('key-1'), '$a = 1;');
        $cache->put($second, 'shared\\ns', $this->entry('key-2'), '$b = 2;');

        $cache->remove($first, 'shared\\ns');

        self::assertNull($cache->find($first, 'shared\\ns', 'key-1'));
        self::assertNotNull($cache->find($second, 'shared\\ns', 'key-2'));
    }

    public function test_the_compiled_path_shows_the_namespace(): void
    {
        $path = new CompiledCodeCache($this->cacheDir)->getCompiledPath($this->sourceFile, 'my\\test\\namespace');

        self::assertMatchesRegularExpression('#/compiled/my_test_namespace__[0-9a-f]{8}\.php$#', $path);
    }

    public function test_put_over_a_required_file_keeps_the_source_map_of_the_loaded_code(): void
    {
        $servedPath = $this->requireServedFile();

        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key-2'), "// /src/test.phel\n// ;;AAGA\n\$x = 2;");

        self::assertSame("// ;;AACA\n", SupersededSourceMaps::headerOf($servedPath)[2] ?? null);
    }

    public function test_remove_keeps_the_source_map_of_the_loaded_code(): void
    {
        $servedPath = (string) realpath($this->requireServedFile());

        new CompiledCodeCache($this->cacheDir)->remove($this->sourceFile, 'test\\namespace');

        self::assertFileDoesNotExist($servedPath);
        self::assertSame("// ;;AACA\n", SupersededSourceMaps::headerOf($servedPath)[2] ?? null);
    }

    public function test_a_path_whose_loaded_code_was_overwritten_is_not_served_again(): void
    {
        $this->requireServedFile();

        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key-2'), "// /src/test.phel\n// ;;AAGA\n\$x = 2;");

        self::assertNull($cache->find($this->sourceFile, 'test\\namespace', 'key-2'));
    }

    public function test_put_over_a_file_never_required_keeps_no_source_map(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key-1'), '$x = 1;');
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key-2'), '$x = 2;');

        self::assertFalse(SupersededSourceMaps::has($cache->getCompiledPath($this->sourceFile, 'test\\namespace')));
        self::assertNotNull($cache->find($this->sourceFile, 'test\\namespace', 'key-2'));
    }

    private function entry(string $key): CompiledEntry
    {
        return new CompiledEntry($key, [], [], [], ['refers' => [], 'require_aliases' => [], 'use_aliases' => []], []);
    }

    private function requireServedFile(): string
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', $this->entry('key-1'), "// /src/test.phel\n// ;;AACA\n\$x = 1;");

        $servedPath = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        require $servedPath;

        return $servedPath;
    }
}
