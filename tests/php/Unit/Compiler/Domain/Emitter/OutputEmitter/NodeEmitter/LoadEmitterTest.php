<?php

declare(strict_types=1);

namespace PhelTest\Unit\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter;

use Phel\Compiler\CompilerFactory;
use Phel\Compiler\Domain\Analyzer\Ast\LoadNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\LoadEmitter;
use Phel\Lang\SourceLocation;
use Phel\Run\Runtime\PhelSourceLoader;
use PHPUnit\Framework\TestCase;

final class LoadEmitterTest extends TestCase
{
    public function test_a_statement_ends_and_a_value_does_not(): void
    {
        $call = '\\' . PhelSourceLoader::class . '::load("app.main", "main/part", callerFile: "/src/app/main.phel")';

        self::assertSame($call . ';', $this->emit(NodeEnvironment::empty()->withStatementContext()));
        self::assertSame('return ' . $call . ';', $this->emit(NodeEnvironment::empty()->withReturnContext()));
        self::assertSame($call, $this->emit(NodeEnvironment::empty()->withExpressionContext()));
    }

    private function emit(NodeEnvironment $env): string
    {
        $emitter = new LoadEmitter(new CompilerFactory()->createOutputEmitter());

        ob_start();
        $emitter->emit(new LoadNode($env, 'main/part', 'app.main', new SourceLocation('/src/app/main.phel', 1, 0)));

        return (string) ob_get_clean();
    }
}
