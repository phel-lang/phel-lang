<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\Application\SymbolExtractor;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Api\Location;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * A use through an `:as` alias or a `:refer` counts as a reference to the
 * required namespace, and every reference spans the name.
 */
final class ReferenceKeyTest extends TestCase
{
    public function test_alias_qualified_referred_and_bare_uses_share_the_required_key(): void
    {
        $references = $this->references(
            "(ns app.main\n  (:require app.calc :as calc :refer [add])\n  (:require [app.util :as u]))\n"
            . '(calc/add 1 (app.calc/add 2 (add 3 (u/helper 4))))',
        );

        self::assertSame(
            [[2, 39, 2, 42], [4, 7, 4, 10], [4, 23, 4, 26], [4, 30, 4, 33]],
            $this->spans($references['app.calc/add'] ?? []),
            'the add in :refer, calc/add, app.calc/add and the referred add, each spanning `add`',
        );
        self::assertSame([[4, 39, 4, 45]], $this->spans($references['app.util/helper'] ?? []));
        self::assertArrayNotHasKey('calc/add', $references);
        self::assertArrayNotHasKey('u/helper', $references);
    }

    public function test_a_bare_name_belongs_to_the_file_namespace(): void
    {
        $references = $this->references("(ns app.calc)\n(defn add [a b] (+ a b))\n(add 1 2)");

        self::assertSame([[2, 7, 2, 10], [3, 2, 3, 5]], $this->spans($references['app.calc/add'] ?? []));
    }

    public function test_a_span_counts_characters_not_bytes(): void
    {
        $references = $this->references("(ns app.calc)\n(defn café [a] a)\n(café 1)");

        self::assertSame([[2, 7, 2, 11], [3, 2, 3, 6]], $this->spans($references['app.calc/café'] ?? []));
    }

    /**
     * @return array<string, list<Location>>
     */
    private function references(string $source): array
    {
        Phel::bootstrap(__DIR__);

        return new SymbolExtractor(new CompilerFacade())->extract($source, 't.phel')['uses']['names'];
    }

    /**
     * @param list<Location> $locations
     *
     * @return list<array{int, int, int, int}>
     */
    private function spans(array $locations): array
    {
        return array_map(static fn(Location $l): array => [$l->line, $l->col, $l->endLine, $l->endCol], $locations);
    }
}
