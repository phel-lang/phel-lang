<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lsp\Application\Handler;

use Phel\Lsp\Application\Handler\SymbolResolver;
use Phel\Shared\Api\Definition;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;
use PHPUnit\Framework\TestCase;

final class SymbolResolverTest extends TestCase
{
    public function test_a_guess_is_the_first_definition_with_that_name(): void
    {
        $first = $this->definition('app.one', 'join');
        $index = new ProjectIndex(['app.one/join' => $first, 'app.two/join' => $this->definition('app.two', 'join')]);
        $resolver = new SymbolResolver($this->createStub(ApiFacadeInterface::class));

        self::assertSame($first, $resolver->guess('join', $index));
        self::assertNull($resolver->guess('other', $index));
    }

    private function definition(string $namespace, string $name): Definition
    {
        return new Definition($namespace, $name, '/project/a.phel', 1, 1, Definition::KIND_DEFN, [], '', false);
    }
}
