<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Application;

use Generator;
use Phel\Api\Application\SymbolExtractor;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TypeFactory;
use Phel\Shared\Facade\CompilerFacadeInterface;
use PHPUnit\Framework\TestCase;

final class SymbolExtractorTest extends TestCase
{
    public function test_it_extracts_namespace_declaration_location(): void
    {
        $namespace = Symbol::create('phel.pprint');
        $namespace->setStartLocation(new SourceLocation('pprint.phel', 3, 5));
        $namespace->setEndLocation(new SourceLocation('pprint.phel', 3, 16));

        $form = TypeFactory::getInstance()->persistentListFromArray([Symbol::create('ns'), $namespace]);

        $facade = $this->createStub(CompilerFacadeInterface::class);
        $facade->method('readFormsWithGaps')->willReturn((static function () use ($form): Generator {
            yield $form;

            return null;
        })());

        $result = new SymbolExtractor($facade)->extract('(ns phel.pprint)', 'pprint.phel');

        self::assertSame('phel.pprint', $result['namespace']);
        self::assertNotNull($result['namespaceLocation']);
        self::assertSame('pprint.phel', $result['namespaceLocation']->uri);
        self::assertSame(3, $result['namespaceLocation']->line);
        // SourceLocation columns are 0-based, Location's are 1-based.
        self::assertSame(6, $result['namespaceLocation']->col);
        self::assertSame(17, $result['namespaceLocation']->endCol);
    }
}
