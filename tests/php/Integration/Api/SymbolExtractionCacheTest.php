<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\Application\SymbolExtractionCache;
use Phel\Api\Application\SymbolExtractor;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Api\Definition;
use PHPUnit\Framework\TestCase;

use function array_map;

final class SymbolExtractionCacheTest extends TestCase
{
    public function test_a_changed_file_is_extracted_again_and_an_unchanged_one_is_not(): void
    {
        Phel::bootstrap(__DIR__);
        $extractor = new SymbolExtractor(new CompilerFacade());
        $file = '/cache-test/' . __FUNCTION__ . '.phel';

        $first = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn a [] 1)", $file);
        $again = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn a [] 1)", $file);
        $changed = SymbolExtractionCache::extract($extractor, "(ns t)\n(defn b [] 2)", $file);

        self::assertSame($first, $again);
        self::assertSame(['t/b'], array_map(static fn(Definition $d): string => $d->fullName(), $changed['definitions']));
    }
}
