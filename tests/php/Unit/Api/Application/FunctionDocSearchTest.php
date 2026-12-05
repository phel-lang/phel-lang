<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Phel\Api\Application\FunctionDocSearch;
use PHPUnit\Framework\TestCase;

final class FunctionDocSearchTest extends TestCase
{
    private const array STANDARD_LIBRARY = ['phel.core', 'phel.string'];

    public function test_ns_names_win_and_short_bundled_names_expand(): void
    {
        self::assertSame(
            ['phel.core', 'app.calc'],
            FunctionDocSearch::searchedNamespaces(['core', 'app.calc'], ['app.main'], self::STANDARD_LIBRARY),
        );
    }

    public function test_extra_namespaces_are_searched_beside_the_standard_library(): void
    {
        self::assertSame(
            ['phel.core', 'phel.string', 'app.main'],
            FunctionDocSearch::searchedNamespaces([], ['app.main'], self::STANDARD_LIBRARY),
        );
    }

    public function test_nothing_named_leaves_the_default(): void
    {
        self::assertSame([], FunctionDocSearch::searchedNamespaces([], [], self::STANDARD_LIBRARY));
    }
}
