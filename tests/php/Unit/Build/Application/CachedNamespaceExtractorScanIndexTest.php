<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel;
use Phel\Build\Application\CachedNamespaceExtractor;
use Phel\Build\Application\NamespaceExtractor;
use Phel\Build\Domain\Extractor\ExcludedScanPaths;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Build\Infrastructure\Cache\PhpScanIndexCache;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\CountingScanFileStream;
use PhelTest\Support\NullNamespaceCache;
use PhelTest\Support\Paths;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function dirname;

final class CachedNamespaceExtractorScanIndexTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    private string $cacheFile;

    /** @var list<PhpScanIndexCache> */
    private array $caches = [];

    protected function setUp(): void
    {
        // realpath: on macOS the temp dir is a symlink, and a path that does
        // not exist yet cannot be resolved, so a scan key would otherwise
        // differ between "before the directory existed" and "after".
        $this->dir = realpath(sys_get_temp_dir()) . '/phel-scan-index-test-' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->cacheFile = $this->dir . '/.cache/scan-index.php';
        mkdir(dirname($this->cacheFile));
    }

    protected function tearDown(): void
    {
        // Each cache flushes on shutdown, after tearDown, and would recreate
        // `.cache/` in the removed directory: flush them first.
        foreach ($this->caches as $cache) {
            $cache->save();
        }

        $this->removeDir($this->dir);
    }

    public function test_warm_run_serves_from_persisted_index_without_walking(): void
    {
        $this->writePhel('main.phel', '(ns app\\main)');
        touch($this->dir, time() - 10);

        $callCount = 0;
        // A fresh extractor + cache per "process", sharing only the on-disk file.
        $coldCache = $this->scanIndexCache();
        $coldResult = $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        self::assertSame(1, $callCount, 'Cold run must walk and extract the single file.');
        self::assertCount(1, $coldResult);

        // Second process: same tree, fresh in-memory caches, persisted index present.
        $callCount = 0;
        $warmResult = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(0, $callCount, 'Warm run must not invoke the inner extractor (no walk).');
        self::assertSame('app\\main', $warmResult[0]->getNamespace());
    }

    public function test_an_unreadable_directory_hides_only_itself_until_it_can_be_read(): void
    {
        foreach (['aaa', 'locked', 'zzz'] as $name) {
            mkdir($this->dir . '/' . $name);
            $this->writePhel($name . '/file.phel', '(ns app.' . $name . ')');
            touch($this->dir . '/' . $name, time() - 10);
        }

        touch($this->dir . '/.cache', time() - 10);
        touch($this->dir, time() - 10);
        $callCount = 0;
        chmod($this->dir . '/locked', 0);
        clearstatcache();
        try {
            if (is_readable($this->dir . '/locked')) {
                self::markTestSkipped('chmod has no effect (running as root or on Windows)');
            }

            $cache = $this->scanIndexCache();
            $locked = $this->makeExtractor($cache, $callCount)->getNamespacesFromDirectories([$this->dir]);
            $cache->save();
        } finally {
            chmod($this->dir . '/locked', 0777);
        }

        clearstatcache();
        $unlocked = $this->makeExtractor($this->scanIndexCache(), $callCount)->getNamespacesFromDirectories([$this->dir]);

        self::assertEqualsCanonicalizing(['app.aaa', 'app.zzz'], $this->namespacesOf($locked));
        self::assertEqualsCanonicalizing(['app.aaa', 'app.locked', 'app.zzz'], $this->namespacesOf($unlocked));
    }

    public function test_fifty_file_warm_scan_opens_no_directories(): void
    {
        for ($group = 0; $group < 5; ++$group) {
            mkdir($this->dir . '/group' . $group);
            for ($file = 0; $file < 10; ++$file) {
                $this->writePhel('group' . $group . '/file' . $file . '.phel', '(ns app.group' . $group . '.file' . $file . ')');
            }

            touch($this->dir . '/group' . $group, time() - 10);
        }

        touch($this->dir . '/.cache', time() - 10);
        touch($this->dir, time() - 10);
        clearstatcache();
        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $cold = $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount);

        CountingScanFileStream::$directoryOpens = 0;
        CountingScanFileStream::$stats = 0;
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', CountingScanFileStream::class);
        try {
            clearstatcache();
            $result = $warm->getNamespacesFromDirectories([$this->dir]);
        } finally {
            stream_wrapper_restore('file');
        }

        self::assertCount(50, $result);
        self::assertEquals($cold, $result);
        self::assertGreaterThanOrEqual(50, CountingScanFileStream::$stats, 'Indexed file stamps are still checked.');
        self::assertSame(0, CountingScanFileStream::$directoryOpens, 'Warm validation must not recursively recount files.');
    }

    public function test_added_file_invalidates_even_within_same_second(): void
    {
        $this->writePhel('main.phel', '(ns app\\main)');

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        // Add a second file but pin the directory mtime back to the cold value,
        // simulating an add within the same 1s mtime window. The recent
        // directory stamp must still invalidate.
        $dirMtime = (int) filemtime($this->dir);
        $this->writePhel('extra.phel', '(ns app\\extra)');
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(2, $callCount, 'A same-second addition must force a fresh walk.');
        self::assertCount(2, $result);
    }

    public function test_an_empty_nested_directory_is_indexed_and_detects_a_new_source(): void
    {
        mkdir($this->dir . '/empty');
        $this->writePhel('main.phel', '(ns app.main)');
        touch($this->dir . '/empty', time() - 10);
        touch($this->dir, time() - 10);
        clearstatcache();
        $rootMtime = filemtime($this->dir);
        $callCount = 0;
        $cache = $this->scanIndexCache();
        $this->makeExtractor($cache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $cache->save();

        $entry = $cache->get(Paths::native($this->dir));
        self::assertNotNull($entry);
        self::assertArrayHasKey(Paths::native($this->dir . '/empty'), $entry->perDir);
        $this->writePhel('empty/new.cljc', '(ns app.new)');
        touch($this->dir, $rootMtime);
        clearstatcache();

        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(2, $callCount);
        self::assertContains('app.new', $this->namespacesOf($result));
    }

    public function test_a_new_nested_directory_is_found_without_a_root_mtime_change(): void
    {
        mkdir($this->dir . '/existing');
        $this->writePhel('main.phel', '(ns app.main)');
        touch($this->dir . '/existing', time() - 10);
        touch($this->dir, time() - 10);
        clearstatcache();
        $rootMtime = filemtime($this->dir);
        $callCount = 0;
        $cache = $this->scanIndexCache();
        $this->makeExtractor($cache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $cache->save();

        mkdir($this->dir . '/existing/new');
        $this->writePhel('existing/new/lib.phel', '(ns app.lib)');
        touch($this->dir, $rootMtime);
        clearstatcache();
        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(2, $callCount);
        self::assertContains('app.lib', $this->namespacesOf($result));
    }

    public function test_a_directory_changed_after_the_walk_is_not_saved_as_a_clean_scan(): void
    {
        $this->writePhel('main.phel', '(ns app.main)');
        touch($this->dir, time() - 10);
        clearstatcache();
        $inner = $this->createStub(NamespaceExtractorInterface::class);
        $inner->method('getNamespaceFromFile')->willReturnCallback(function (string $path): NamespaceInformation {
            $this->writePhel('late.phel', '(ns app.late)');
            touch($this->dir, time() + 60);
            clearstatcache();

            return new NamespaceInformation($path, 'app.main', [], true);
        });
        $cache = $this->scanIndexCache();
        $cold = new CachedNamespaceExtractor(
            $inner,
            new NullNamespaceCache(),
            new TopologicalNamespaceSorter(),
            new ExcludedScanPaths([dirname($this->cacheFile)]),
            $cache,
        );
        self::assertCount(1, $cold->getNamespacesFromDirectories([$this->dir]));
        $cache->save();
        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(2, $callCount);
        self::assertContains('app.late', $this->namespacesOf($result));
    }

    public function test_removed_file_invalidates_even_within_same_second(): void
    {
        $this->writePhel('main.phel', '(ns app\\main)');
        $this->writePhel('extra.phel', '(ns app\\extra)');

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        $dirMtime = (int) filemtime($this->dir);
        unlink($this->dir . '/extra.phel');
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(1, $callCount, 'A same-second removal must force a fresh walk.');
        self::assertCount(1, $result);
    }

    public function test_in_place_edit_invalidates_via_per_file_mtime(): void
    {
        $this->writePhel('main.phel', '(ns app\\main)');

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        // Edit in place: dir mtime + file count are unchanged, but the file's
        // own mtime advances. The per-file mtime check must invalidate so the
        // changed ns/deps are never served stale.
        $dirMtime = (int) filemtime($this->dir);
        file_put_contents($this->dir . '/main.phel', '(ns app\\main (:require app\\dep))');
        touch($this->dir . '/main.phel', time() + 5);
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(1, $callCount, 'In-place edit must force a re-walk via per-file mtime mismatch.');
    }

    /**
     * The rewrite keeps the file's mtime, the directory's mtime and the file
     * count, so only the time the scan started can tell it apart (#3537). The
     * future mtime stands in for "the same second as the scan", without racing
     * the clock.
     */
    public function test_same_second_rewrite_is_not_served_from_the_scan_index(): void
    {
        $file = $this->dir . '/main.phel';
        $sameSecond = time() + 60;
        file_put_contents($file, '(ns app\\main (:require app\\does-not-exist))');
        touch($file, $sameSecond);

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        $dirMtime = (int) filemtime($this->dir);
        file_put_contents($file, '(ns app\\main)');
        touch($file, $sameSecond);
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $result = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(1, $callCount, 'A racily clean scan must be walked again, not served.');
        self::assertSame([], $result[0]->getDependencies());
    }

    public function test_different_dir_sets_do_not_cross_contaminate(): void
    {
        $other = $this->dir . '/other';
        mkdir($other, 0777, true);
        $this->writePhel('main.phel', '(ns app\\main)');
        $this->writePhel('other/lib.phel', '(ns app\\lib)');
        touch($other, time() - 10);
        touch($this->dir, time() - 10);

        $callCount = 0;
        $cache = $this->scanIndexCache();
        $extractor = $this->makeExtractor($cache, $callCount);

        $a = $extractor->getNamespacesFromDirectories([$this->dir]);
        $b = $extractor->getNamespacesFromDirectories([$other]);
        $cache->save();

        // The other dir lives under $this->dir, so scanning $this->dir also
        // surfaces lib.phel; the point is each dir-set key resolves to its own
        // persisted entry without serving the wrong set.
        $namespacesA = array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $a);

        self::assertContains('app\\main', $namespacesA);
        self::assertSame(
            ['app\\lib'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $b),
            'Scanning only the other dir must yield only its own namespace.',
        );

        // Warm run for the narrower dir-set must serve exactly that set.
        $callCount = 0;
        $warmB = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$other]);

        self::assertSame(0, $callCount, 'Warm narrower dir-set must be served from its own persisted entry.');
        self::assertSame(
            ['app\\lib'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $warmB),
        );
    }

    public function test_a_configured_directory_created_after_the_scan_invalidates_the_index(): void
    {
        // Sibling roots, so a change under one is invisible to the other's
        // fingerprint: exactly the layout of `src-dirs` next to `test-dirs`.
        $src = $this->dir . '/src';
        $tests = $this->dir . '/tests';
        mkdir($src, 0777, true);
        $this->writePhel('src/main.phel', '(ns app\\main)');

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $cold = $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$src, $tests]);
        $coldCache->save();
        self::assertSame(['app\\main'], array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $cold));

        // The test directory did not exist at scan time; it does now, with a file.
        mkdir($tests, 0777, true);
        $this->writePhel('tests/main_test.phel', '(ns app\\main-test)');

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$src, $tests]);

        self::assertGreaterThan(0, $callCount, 'A directory that appeared after the scan must force a re-walk.');
        self::assertContains(
            'app\\main-test',
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $warm),
        );
    }

    public function test_a_still_missing_directory_keeps_the_index_valid(): void
    {
        $src = $this->dir . '/src';
        $missing = $this->dir . '/never-created';
        mkdir($src, 0777, true);
        $this->writePhel('src/main.phel', '(ns app\\main)');
        touch($src, time() - 10);

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$src, $missing]);
        $coldCache->save();

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$src, $missing]);

        self::assertSame(0, $callCount, 'A directory that is still absent changes nothing; the index must be served.');
        self::assertSame(['app\\main'], array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $warm));
    }

    /**
     * A lenient scan skips the bad file and stores the rest. A strict scan
     * (`phel build`) never reads the index, so it still sees the file it has
     * to fail on.
     */
    public function test_a_scan_that_skipped_a_bad_ns_form_is_reused_and_a_strict_scan_still_fails(): void
    {
        Phel::bootstrap(__DIR__);
        $this->writePhel('main.phel', '(ns app.main)');
        $this->writePhel('bad.phel', '(ns app.bad (:require [phel.string :refer :all]))');
        touch($this->dir, time() - 10);
        clearstatcache();

        $cache = $this->scanIndexCache();
        $extractor = new CachedNamespaceExtractor(
            new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo()),
            new NullNamespaceCache(),
            new TopologicalNamespaceSorter(),
            new ExcludedScanPaths([dirname($this->cacheFile)]),
            $cache,
        );

        $infos = $extractor->getNamespacesFromDirectories([$this->dir]);
        $cache->save();

        self::assertSame(['app.main'], $this->namespacesOf($infos));

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);
        self::assertSame(0, $callCount, 'The next process must serve the stored scan.');
        self::assertSame(['app.main'], $this->namespacesOf($warm));

        $this->expectException(CompilerException::class);
        $extractor->getNamespacesFromDirectories([$this->dir], failOnInvalidNsForm: true);
    }

    public function test_a_scan_that_skipped_a_file_with_no_ns_form_is_reused(): void
    {
        $this->writePhel('main.phel', '(ns app.main)');
        $this->writePhel('stray.phel', "(def x 1)\n");
        touch($this->dir, time() - 10);

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $cold = $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        self::assertSame(2, $callCount);
        self::assertSame(['app.main'], $this->namespacesOf($cold));
        self::assertFileExists($this->cacheFile);

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(0, $callCount, 'An unchanged skipped file must not stop the index being served.');
        self::assertSame(['app.main'], $this->namespacesOf($warm));
    }

    /**
     * The skipped file is stamped like a read one, so gaining an `ns` form in
     * place (same directory mtime, same file count) still forces a new walk
     * (#3484).
     */
    public function test_a_skipped_file_that_gains_an_ns_form_is_found_on_the_next_scan(): void
    {
        $this->writePhel('main.phel', '(ns app.main)');
        $this->writePhel('stray.phel', "(def x 1)\n");

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        $dirMtime = (int) filemtime($this->dir);
        file_put_contents($this->dir . '/stray.phel', "(ns app.stray)\n(def x 1)\n");
        touch($this->dir . '/stray.phel', time() - 5);
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(2, $callCount, 'A changed skipped file must force a re-walk.');
        self::assertContains('app.stray', $this->namespacesOf($warm));
    }

    public function test_a_file_that_keeps_failing_is_read_again_only_when_it_changes(): void
    {
        $this->writePhel('main.phel', '(ns app.main)');
        $this->writePhel('stray.phel', "(def x 1)\n");
        touch($this->dir, time() - 10);

        $callCount = 0;
        $coldCache = $this->scanIndexCache();
        $this->makeExtractor($coldCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $coldCache->save();

        $dirMtime = (int) filemtime($this->dir);
        file_put_contents($this->dir . '/stray.phel', "(def x 2)\n");
        touch($this->dir . '/stray.phel', time() - 5);
        touch($this->dir, $dirMtime);
        clearstatcache();

        $callCount = 0;
        $changedCache = $this->scanIndexCache();
        $this->makeExtractor($changedCache, $callCount)->getNamespacesFromDirectories([$this->dir]);
        $changedCache->save();
        self::assertSame(2, $callCount, 'The edit must be read once.');

        $callCount = 0;
        $warm = $this->makeExtractor($this->scanIndexCache(), $callCount)
            ->getNamespacesFromDirectories([$this->dir]);

        self::assertSame(0, $callCount, 'The still-broken but unchanged file must not be read again.');
        self::assertSame(['app.main'], $this->namespacesOf($warm));
    }

    public function test_a_strict_scan_reads_a_file_broken_in_the_same_second_as_the_cached_scan(): void
    {
        Phel::bootstrap(__DIR__);
        $this->writePhel('main.phel', '(ns app.main)');
        $mtime = (int) filemtime($this->dir . '/main.phel');

        $extractor = new CachedNamespaceExtractor(
            new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo()),
            new NullNamespaceCache(),
            new TopologicalNamespaceSorter(),
            new ExcludedScanPaths([dirname($this->cacheFile)]),
            $this->scanIndexCache(),
        );
        $extractor->getNamespacesFromDirectories([$this->dir]);

        $this->writePhel('main.phel', '(ns app.main (:require [phel.string :refer :all]))');
        touch($this->dir . '/main.phel', $mtime);
        clearstatcache();

        $this->expectException(CompilerException::class);
        $extractor->getNamespacesFromDirectories([$this->dir], failOnInvalidNsForm: true);
    }

    /**
     * Backdated, so the scan that follows does not see a file written in the
     * second it started, which it would rightly refuse to trust (#3537).
     */
    private function scanIndexCache(): PhpScanIndexCache
    {
        $cache = new PhpScanIndexCache($this->cacheFile);
        $this->caches[] = $cache;

        return $cache;
    }

    private function writePhel(string $name, string $content): void
    {
        file_put_contents($this->dir . '/' . $name, $content);
        touch($this->dir . '/' . $name, time() - 10);
    }

    /**
     * @param list<NamespaceInformation> $infos
     *
     * @return list<string>
     */
    private function namespacesOf(array $infos): array
    {
        return array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $infos);
    }

    /**
     * Build an extractor whose inner extractor derives `NamespaceInformation`
     * from the actual file content and counts how often it is invoked, so a
     * skipped walk is observable via a zero call count. A file with no `ns`
     * form throws, as the real extractor does.
     */
    private function makeExtractor(PhpScanIndexCache $scanIndexCache, int &$callCount): CachedNamespaceExtractor
    {
        $inner = $this->createStub(NamespaceExtractorInterface::class);
        $inner->method('getNamespaceFromFile')->willReturnCallback(
            static function (string $path) use (&$callCount): NamespaceInformation {
                ++$callCount;
                $content = (string) file_get_contents($path);
                if (preg_match('/\(ns\s+([^\s\)]+)/', $content, $m) !== 1) {
                    throw ExtractorException::cannotExtractNamespaceFromPath($path);
                }

                $deps = [];
                if (preg_match('/:require\s+([^\s\)]+)/', $content, $dm)) {
                    $deps[] = $dm[1];
                }

                return new NamespaceInformation($path, $m[1], $deps, true);
            },
        );

        return new CachedNamespaceExtractor(
            $inner,
            new NullNamespaceCache(),
            new TopologicalNamespaceSorter(),
            new ExcludedScanPaths([dirname($this->cacheFile)]),
            $scanIndexCache,
        );
    }

}
