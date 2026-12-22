<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Infrastructure\Cache;

use Phel\Build\Infrastructure\Cache\CompiledCodeCache;
use Phel\Shared\SourceMap\SupersededSourceMaps;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function sprintf;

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

    public function test_get_returns_null_for_unknown_source(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        self::assertNull($cache->get('/unknown/file.phel', 'abc123'));
    }

    public function test_source_path_spellings_share_one_persisted_entry(): void
    {
        mkdir($this->cacheDir . '/nested', 0o700, true);
        file_put_contents($this->sourceFile, '(ns test)');
        $alias = $this->cacheDir . '/nested/../test.phel';
        $cache = new CompiledCodeCache($this->cacheDir);

        $cache->put($this->sourceFile, 'test', 'hash', '$x = 1;');

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test');
        self::assertSame($compiledPath, $cache->getCompiledPath($alias, 'test'));
        self::assertTrue($cache->has($alias));
        self::assertSame($compiledPath, $cache->get($alias, 'hash'));

        $cache->put($alias, 'test', 'hash', '$x = 1;');
        $cache->save();
        self::assertCount(1, glob($this->cacheDir . '/compiled/*.php'));

        $fresh = new CompiledCodeCache($this->cacheDir);
        self::assertSame($compiledPath, $fresh->get($alias, 'hash'));
        $fresh->invalidate($alias);
        self::assertFalse($fresh->has($this->sourceFile));
    }

    public function test_source_alias_can_be_invalidated_after_the_file_is_deleted(): void
    {
        mkdir($this->cacheDir . '/nested', 0o700, true);
        file_put_contents($this->sourceFile, '(ns test)');
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test', 'hash', '$x = 1;');

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test');

        unlink($this->sourceFile);
        $cache->invalidate($this->cacheDir . '/nested/../test.phel');

        self::assertFalse($cache->has($this->sourceFile));
        self::assertFileDoesNotExist($compiledPath);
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
        $cache->put($this->sourceFile, 'test', 'hash', '$caller = "original";');
        $cache->put($alias, 'test', 'hash', '$caller = "alias";');

        $original = $cache->get($this->sourceFile, 'hash');
        $linked = $cache->get($alias, 'hash');
        self::assertIsString($original);
        self::assertIsString($linked);
        self::assertNotSame($original, $linked);
        self::assertStringContainsString('"original"', (string) file_get_contents($original));
        self::assertStringContainsString('"alias"', (string) file_get_contents($linked));
    }

    public function test_get_returns_null_for_wrong_hash(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'original_hash', '// compiled code');

        self::assertNull($cache->get($this->sourceFile, 'different_hash'));
    }

    public function test_get_returns_path_for_valid_entry(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'source_hash', '// compiled code');

        $result = $cache->get($this->sourceFile, 'source_hash');

        self::assertNotNull($result);
        self::assertFileExists($result);
    }

    public function test_put_stores_compiled_code(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $phpCode = '$x = 1 + 2;';

        $cache->put($this->sourceFile, 'test\\namespace', 'hash', $phpCode);

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        self::assertFileExists($compiledPath);
        self::assertStringContainsString($phpCode, (string) file_get_contents($compiledPath));
    }

    public function test_put_adds_php_header(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '$x = 1;');

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        // The source map starts on the second line, so the hash goes on the first.
        self::assertSame("<?php // hash\n\$x = 1;", file_get_contents($compiledPath));
    }

    /**
     * A process writes the file at once and the index when it ends.
     */
    public function test_get_returns_null_for_the_code_a_stopped_process_left(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test', 'old', '$x = 1;');
        $cache->save();
        new CompiledCodeCache($this->cacheDir)->put($this->sourceFile, 'test', 'new', '$x = 2;');

        $next = new CompiledCodeCache($this->cacheDir);

        self::assertNull($next->get($this->sourceFile, 'old'));
        self::assertTrue($next->has($this->sourceFile), 'known, so the files that depend on it are compiled again, too');
        $next->put($this->sourceFile, 'test', 'old', '$x = 1;');
        self::assertNotNull($next->get($this->sourceFile, 'old'));
    }

    public function test_invalidate_removes_entry(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $cache->invalidate($this->sourceFile);

        self::assertNull($cache->get($this->sourceFile, 'hash'));
    }

    public function test_invalidate_deletes_file(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        self::assertFileExists($compiledPath);

        $cache->invalidate($this->sourceFile);

        self::assertFileDoesNotExist($compiledPath);
    }

    public function test_a_failed_source_keeps_an_entry_that_is_not_served(): void
    {
        $writer = new CompiledCodeCache($this->cacheDir);
        $writer->put($this->sourceFile, 'test\\namespace', 'hash', '// code');
        $writer->save();

        $cache = new CompiledCodeCache($this->cacheDir);
        self::assertFalse($cache->hasFailed($this->sourceFile, 'hash'));
        $cache->markFailed($this->sourceFile, 'test\\namespace', 'hash');
        $cache->save();

        $next = new CompiledCodeCache($this->cacheDir);
        self::assertTrue($next->has($this->sourceFile));
        self::assertTrue($next->hasFailed($this->sourceFile, 'hash'));
        self::assertFalse($next->hasFailed($this->sourceFile, 'other hash'));
        self::assertNull($next->get($this->sourceFile, 'hash'));
    }

    public function test_a_source_can_fail_before_it_was_ever_compiled(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->markFailed($this->sourceFile, 'test\\namespace', 'hash');
        $cache->save();

        self::assertTrue(new CompiledCodeCache($this->cacheDir)->has($this->sourceFile));
    }

    public function test_clear_keeps_a_file_this_process_was_served(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $servedPath = $cache->get($this->sourceFile, 'hash');

        $cache->clear();

        self::assertIsString($servedPath);
        self::assertFileExists($servedPath);
        self::assertNull($cache->get($this->sourceFile, 'hash'));
    }

    public function test_clear_after_invalidate_keeps_a_file_this_process_was_served(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $servedPath = $cache->get($this->sourceFile, 'hash');

        $cache->invalidate($this->sourceFile);
        $cache->clear();

        self::assertIsString($servedPath);
        self::assertFileExists($servedPath);
    }

    public function test_invalidate_keeps_a_file_this_process_was_served(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $servedPath = $cache->get($this->sourceFile, 'hash');

        $cache->invalidate($this->sourceFile);
        $cache->save();

        self::assertNotNull($servedPath);
        self::assertFileExists($servedPath);
        self::assertNull($cache->get($this->sourceFile, 'hash'));
        self::assertNull(new CompiledCodeCache($this->cacheDir)->get($this->sourceFile, 'hash'));
    }

    public function test_put_over_a_required_file_keeps_the_source_map_of_the_loaded_code(): void
    {
        $servedPath = $this->requireServedFile();

        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash2', "// /src/test.phel\n// ;;AAGA\n\$x = 2;");

        self::assertSame("// ;;AACA\n", SupersededSourceMaps::headerOf($servedPath)[2] ?? null);
    }

    public function test_get_does_not_serve_a_path_whose_loaded_code_was_overwritten(): void
    {
        $this->requireServedFile();

        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash2', "// /src/test.phel\n// ;;AAGA\n\$x = 2;");

        self::assertNull($cache->get($this->sourceFile, 'hash2'));
    }

    public function test_put_over_a_file_never_required_keeps_no_source_map(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash1', '$x = 1;');
        $cache->put($this->sourceFile, 'test\\namespace', 'hash2', '$x = 2;');

        self::assertFalse(SupersededSourceMaps::has($cache->getCompiledPath($this->sourceFile, 'test\\namespace')));
        self::assertNotNull($cache->get($this->sourceFile, 'hash2'));
    }

    public function test_invalidate_only_removes_targeted_file(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache->put($fileA, 'shared\\ns', 'hashA', '// A');
        $cache->put($fileB, 'shared\\ns', 'hashB', '// B');

        $cache->invalidate($fileA);

        self::assertNull($cache->get($fileA, 'hashA'));
        self::assertNotNull($cache->get($fileB, 'hashB'));
    }

    public function test_invalidate_then_put_other_file_does_not_resurrect_invalidated_entry(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache->put($fileA, 'shared\\ns', 'hashA', '// A');
        $cache->put($fileB, 'shared\\ns', 'hashB', '// B');

        $cache->invalidate($fileA);
        $cache->put($fileB, 'shared\\ns', 'hashB2', '// B2');

        // After invalidating A and putting B again, A must stay invalidated;
        // earlier the disk merge in saveEntries() would resurrect A's entry.
        self::assertFalse($cache->has($fileA));
        self::assertNull($cache->get($fileA, 'hashA'));
    }

    public function test_invalidated_entry_does_not_resurrect_across_new_instance_after_put(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache1->put($fileA, 'shared\\ns', 'hashA', '// A');
        $cache1->put($fileB, 'shared\\ns', 'hashB', '// B');
        $cache1->invalidate($fileA);
        $cache1->put($fileB, 'shared\\ns', 'hashB2', '// B2');
        $cache1->save();

        $cache2 = new CompiledCodeCache($this->cacheDir);

        self::assertFalse($cache2->has($fileA));
        self::assertNotNull($cache2->get($fileB, 'hashB2'));
    }

    public function test_clear_removes_all_entries(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache->put($fileA, 'namespace\\one', 'hash1', '// code 1');
        $cache->put($fileB, 'namespace\\two', 'hash2', '// code 2');

        $cache->clear();

        self::assertNull($cache->get($fileA, 'hash1'));
        self::assertNull($cache->get($fileB, 'hash2'));
    }

    public function test_clear_deletes_all_files(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache->put($fileA, 'namespace\\one', 'hash1', '// code 1');
        $cache->put($fileB, 'namespace\\two', 'hash2', '// code 2');

        $path1 = $cache->getCompiledPath($fileA, 'namespace\\one');
        $path2 = $cache->getCompiledPath($fileB, 'namespace\\two');

        $cache->clear();

        self::assertFileDoesNotExist($path1);
        self::assertFileDoesNotExist($path2);
    }

    public function test_get_compiled_path_munges_namespace_and_includes_source_fingerprint(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        $path = $cache->getCompiledPath($this->sourceFile, 'my\\test\\namespace');

        self::assertStringContainsString('my_test_namespace__', $path);
        self::assertStringEndsWith('.php', $path);
    }

    public function test_two_files_sharing_a_namespace_get_distinct_cache_files(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';

        $pathA = $cache->getCompiledPath($fileA, 'shared\\ns');
        $pathB = $cache->getCompiledPath($fileB, 'shared\\ns');

        self::assertNotSame($pathA, $pathB);
    }

    public function test_two_files_sharing_a_namespace_do_not_clobber_each_other(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache->put($fileA, 'shared\\ns', 'hashA', '$a = 1;');
        $cache->put($fileB, 'shared\\ns', 'hashB', '$b = 2;');

        $pathA = $cache->get($fileA, 'hashA');
        $pathB = $cache->get($fileB, 'hashB');

        self::assertNotNull($pathA);
        self::assertNotNull($pathB);
        self::assertStringContainsString('$a = 1;', (string) file_get_contents($pathA));
        self::assertStringContainsString('$b = 2;', (string) file_get_contents($pathB));
    }

    public function test_get_returns_null_when_file_deleted_externally(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash', '// code');

        $compiledPath = $cache->getCompiledPath($this->sourceFile, 'test\\namespace');
        unlink($compiledPath);

        self::assertNull($cache->get($this->sourceFile, 'hash'));
    }

    public function test_cache_persists_across_instances(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir);
        $cache1->put($this->sourceFile, 'test\\namespace', 'hash', '// code');
        $cache1->save();

        $cache2 = new CompiledCodeCache($this->cacheDir);

        self::assertNotNull($cache2->get($this->sourceFile, 'hash'));
    }

    public function test_cache_persists_across_instances_with_same_version(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir, 'v1.0.0');
        $cache1->put($this->sourceFile, 'test\\namespace', 'hash', '// code');
        $cache1->save();

        $cache2 = new CompiledCodeCache($this->cacheDir, 'v1.0.0');

        self::assertNotNull($cache2->get($this->sourceFile, 'hash'));
    }

    public function test_cache_invalidates_when_phel_version_changes(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir, 'v1.0.0');
        $cache1->put($this->sourceFile, 'test\\namespace', 'hash', '// code');
        $cache1->save();

        $cache2 = new CompiledCodeCache($this->cacheDir, 'v2.0.0');

        self::assertNull($cache2->get($this->sourceFile, 'hash'));
    }

    public function test_lru_eviction_removes_oldest_entries(): void
    {
        // Seed entries in one process, then let a fresh instance evict.
        // Entries are only evictable once a *later* process inherits them
        // from disk without touching them; the producing process protects
        // its own working set (see test_entries_touched_this_process_are_not_evicted).
        $seed = new CompiledCodeCache($this->cacheDir, '', 5);
        for ($i = 1; $i <= 5; ++$i) {
            $seed->put($this->cacheDir . sprintf('/ns%d.phel', $i), 'ns' . $i, 'hash' . $i, '// code ' . $i);
        }

        $seed->save();

        $cache = new CompiledCodeCache($this->cacheDir, '', 5);

        // Access ns3 to mark it recently used in this process
        $cache->get($this->cacheDir . '/ns3.phel', 'hash3');

        // Add a 6th entry — should evict the oldest untouched entry (ns1)
        $cache->put($this->cacheDir . '/ns6.phel', 'ns6', 'hash6', '// code 6');

        self::assertNull($cache->get($this->cacheDir . '/ns1.phel', 'hash1'));
        self::assertNotNull($cache->get($this->cacheDir . '/ns3.phel', 'hash3'));
        self::assertNotNull($cache->get($this->cacheDir . '/ns6.phel', 'hash6'));
    }

    public function test_lru_eviction_deletes_files(): void
    {
        $seed = new CompiledCodeCache($this->cacheDir, '', 3);
        $seed->put($this->cacheDir . '/ns1.phel', 'ns1', 'hash1', '// code 1');
        $seed->put($this->cacheDir . '/ns2.phel', 'ns2', 'hash2', '// code 2');
        $seed->put($this->cacheDir . '/ns3.phel', 'ns3', 'hash3', '// code 3');
        $seed->save();

        $path1 = $seed->getCompiledPath($this->cacheDir . '/ns1.phel', 'ns1');
        self::assertFileExists($path1);

        $cache = new CompiledCodeCache($this->cacheDir, '', 3);
        $cache->put($this->cacheDir . '/ns4.phel', 'ns4', 'hash4', '// code 4');

        self::assertFileDoesNotExist($path1);
    }

    public function test_entries_touched_this_process_are_not_evicted(): void
    {
        // A build `(load ...)`s its secondaries into the cache and the
        // SecondaryFileHarvester reads them back at the end of the same run.
        // Even when the run exceeds maxEntries, none of its own entries may
        // be dropped, or the build would ship a `(load ...)` with no sibling.
        $cache = new CompiledCodeCache($this->cacheDir, '', 3);

        for ($i = 1; $i <= 6; ++$i) {
            $cache->put($this->cacheDir . sprintf('/ns%d.phel', $i), 'ns' . $i, 'hash' . $i, '// code ' . $i);
        }

        for ($i = 1; $i <= 6; ++$i) {
            self::assertNotNull(
                $cache->get($this->cacheDir . sprintf('/ns%d.phel', $i), 'hash' . $i),
                sprintf('Entry ns%d produced this process must survive eviction', $i),
            );
        }
    }

    public function test_no_eviction_when_under_max_entries(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir, '', 10);

        for ($i = 1; $i <= 5; ++$i) {
            $cache->put($this->cacheDir . sprintf('/ns%d.phel', $i), 'ns' . $i, 'hash' . $i, '// code ' . $i);
        }

        for ($i = 1; $i <= 5; ++$i) {
            self::assertNotNull($cache->get($this->cacheDir . sprintf('/ns%d.phel', $i), 'hash' . $i));
        }
    }

    public function test_puts_do_not_write_index_until_flush(): void
    {
        // Deferred-flush guarantee: a cold build of N namespaces writes the
        // index exactly once at shutdown, not once per put. Until save() the
        // on-disk index file must not exist, yet in-memory reads still hit.
        $cache = new CompiledCodeCache($this->cacheDir);
        $indexFile = $this->cacheDir . '/compiled-index.php';

        for ($i = 1; $i <= 5; ++$i) {
            $cache->put($this->cacheDir . sprintf('/ns%d.phel', $i), 'ns' . $i, 'hash' . $i, '// code ' . $i);
            self::assertFileDoesNotExist($indexFile, sprintf('index must not be written on put #%d', $i));
            self::assertNotNull(
                $cache->get($this->cacheDir . sprintf('/ns%d.phel', $i), 'hash' . $i),
                'in-memory entry must be readable before flush',
            );
        }

        $cache->save();

        self::assertFileExists($indexFile, 'index is written once at flush');
    }

    public function test_single_flush_persists_all_put_entries(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir);
        for ($i = 1; $i <= 5; ++$i) {
            $cache1->put($this->cacheDir . sprintf('/ns%d.phel', $i), 'ns' . $i, 'hash' . $i, '// code ' . $i);
        }

        $cache1->save();

        // A fresh instance reads only what the single flush wrote; all five
        // entries must be present.
        $cache2 = new CompiledCodeCache($this->cacheDir);
        for ($i = 1; $i <= 5; ++$i) {
            self::assertNotNull(
                $cache2->get($this->cacheDir . sprintf('/ns%d.phel', $i), 'hash' . $i),
                sprintf('entry ns%d must survive the single flush', $i),
            );
        }
    }

    public function test_invalidate_is_reflected_after_flush(): void
    {
        $cache1 = new CompiledCodeCache($this->cacheDir);
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';
        $cache1->put($fileA, 'shared\\ns', 'hashA', '// A');
        $cache1->put($fileB, 'shared\\ns', 'hashB', '// B');
        $cache1->invalidate($fileA);
        $cache1->save();

        $cache2 = new CompiledCodeCache($this->cacheDir);

        self::assertFalse($cache2->has($fileA), 'invalidated entry must not be flushed to disk');
        self::assertNotNull($cache2->get($fileB, 'hashB'), 'untouched entry must survive the flush');
    }

    public function test_flush_preserves_entries_written_by_another_instance(): void
    {
        // Concurrent-merge guarantee: two instances each put a distinct entry
        // and flush. The second flush read-merges the first instance's on-disk
        // entry, so the final index is the union (no lost entries) — the same
        // path two parallel `phel test` workers exercise across processes.
        $fileA = $this->cacheDir . '/a.phel';
        $fileB = $this->cacheDir . '/b.phel';

        $cacheA = new CompiledCodeCache($this->cacheDir);
        $cacheB = new CompiledCodeCache($this->cacheDir);

        $cacheA->put($fileA, 'ns\\a', 'hashA', '// A');
        $cacheB->put($fileB, 'ns\\b', 'hashB', '// B');

        $cacheA->save();
        $cacheB->save();

        $fresh = new CompiledCodeCache($this->cacheDir);
        self::assertNotNull($fresh->get($fileA, 'hashA'), 'first instance entry must survive the second flush');
        self::assertNotNull($fresh->get($fileB, 'hashB'), 'second instance entry must be present');
    }

    public function test_put_environment_and_get_environment_round_trip(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $envData = [
            'refers' => ['map' => ['ns' => null, 'name' => 'phel.core']],
            'require_aliases' => ['str' => ['ns' => null, 'name' => 'phel\\string']],
            'use_aliases' => ['Exception' => ['ns' => null, 'name' => 'Exception']],
        ];

        $cache->putEnvironment('test\\namespace', $envData);

        self::assertSame($envData, $cache->getEnvironment('test\\namespace'));
    }

    public function test_get_environment_returns_null_when_no_env_file(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        self::assertNull($cache->getEnvironment('nonexistent\\namespace'));
    }

    public function test_get_environment_path_munges_namespace(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);

        $path = $cache->getEnvironmentPath('my\\test\\namespace');

        self::assertStringContainsString('my_test_namespace.env.php', $path);
    }

    public function test_put_environment_persists_across_instances(): void
    {
        $envData = [
            'refers' => ['x' => ['ns' => null, 'name' => 'foo']],
            'require_aliases' => [],
            'use_aliases' => [],
        ];

        $cache1 = new CompiledCodeCache($this->cacheDir);
        $cache1->putEnvironment('test\\namespace', $envData);

        $cache2 = new CompiledCodeCache($this->cacheDir);

        self::assertSame($envData, $cache2->getEnvironment('test\\namespace'));
    }

    public function test_put_environment_with_empty_data(): void
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $envData = [
            'refers' => [],
            'require_aliases' => [],
            'use_aliases' => [],
        ];

        $cache->putEnvironment('test\\namespace', $envData);

        self::assertSame($envData, $cache->getEnvironment('test\\namespace'));
    }

    private function requireServedFile(): string
    {
        $cache = new CompiledCodeCache($this->cacheDir);
        $cache->put($this->sourceFile, 'test\\namespace', 'hash1', "// /src/test.phel\n// ;;AACA\n\$x = 1;");

        $servedPath = $cache->get($this->sourceFile, 'hash1');
        self::assertNotNull($servedPath);
        require $servedPath;

        return $servedPath;
    }
}
