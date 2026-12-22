<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Ast\LoadNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Lang\SourceLocation;
use PHPUnit\Framework\TestCase;

final class LoadNodeTest extends TestCase
{
    public function test_it_keeps_what_it_is_made_of(): void
    {
        $env = NodeEnvironment::empty()->withReturnContext();
        $location = new SourceLocation('test.phel', 1, 0);
        $node = new LoadNode($env, 'main/part', 'app\\main', $location);

        self::assertSame($env, $node->getEnv());
        self::assertSame('main/part', $node->getPath());
        self::assertSame('app\\main', $node->getCallerNamespace());
        self::assertSame($location, $node->getStartSourceLocation());
    }

    public function test_source_location_is_optional(): void
    {
        self::assertNull(new LoadNode(NodeEnvironment::empty(), 'util', 'app\\main')->getStartSourceLocation());
    }
}
