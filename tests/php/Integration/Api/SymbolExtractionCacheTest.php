<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\Application\ProjectIndexer;
use Phel\Api\Application\SymbolExtractionCache;
use Phel\Api\Application\SymbolExtractor;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Api\Definition;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function array_keys;
use function array_map;
use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class SymbolExtractionCacheTest extends TestCase
{
    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
    }

    public function test_a_changed_file_is_extracted_again_and_an_unchanged_one_is_not(): void
    {
        $extractor = new SymbolExtractor(new CompilerFacade());
        $file = '/cache-test/' . __FUNCTION__ . '.phel';

        $first = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn a [] 1)", $file);
        $again = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn a [] 1)", $file);
        $changed = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn b [] 2)", $file);

        self::assertSame($first, $again);
        self::assertSame(['t/b'], array_map(static fn(Definition $d): string => $d->fullName(), $changed['definitions']));
    }

    public function test_an_index_pass_forgets_files_it_no_longer_sees(): void
    {
        $dir = sys_get_temp_dir() . '/phel-extract-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/kept.phel', "(ns kept)\n(defn k [] 1)");
        file_put_contents($dir . '/gone.phel', "(ns gone)\n(defn g [] 1)");
        $indexer = new ProjectIndexer(new SymbolExtractor(new CompilerFacade()));

        try {
            $indexer->index([$dir]);
            unlink($dir . '/gone.phel');
            $indexer->index([$dir]);

            $cached = (array) new ReflectionProperty(SymbolExtractionCache::class, 'byFile')->getValue();
            self::assertContains(realpath($dir) . '/kept.phel', array_keys($cached));
            self::assertNotContains(realpath($dir) . '/gone.phel', array_keys($cached));

            $other = $dir . '-other';
            mkdir($other);
            file_put_contents($other . '/o.phel', "(ns o)\n(defn o [] 1)");
            $indexer->index([$other]);
            $cached = (array) new ReflectionProperty(SymbolExtractionCache::class, 'byFile')->getValue();
            unlink($other . '/o.phel');
            rmdir($other);
            self::assertContains(realpath($dir) . '/kept.phel', array_keys($cached), 'indexing another root keeps this one');
        } finally {
            @unlink($dir . '/kept.phel');
            @unlink($dir . '/gone.phel');
            rmdir($dir);
        }
    }
}
