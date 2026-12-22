<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Shared\Facade\CompilerFacadeInterface;
use PhelTest\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_replace;

final class CompiledTargetPathResolverTest extends TestCase
{
    public function test_a_namespace_is_placed_by_its_name(): void
    {
        self::assertSame(Paths::native('my_app/main.php'), $this->resolver()->resolve('my-app.main'));
    }

    /**
     * Where the built file of the namespace looks for it.
     */
    #[DataProvider('provideLoads')]
    public function test_what_a_namespace_loads_is_placed_by_its_path(string $namespace, string $path, string $target): void
    {
        self::assertSame($target, $this->resolver()->resolveLoaded($namespace, $path));
    }

    public static function provideLoads(): iterable
    {
        yield 'beside it' => ['app.main', 'main_extra', 'app/main_extra.php'];
        yield 'below it' => ['app.main', 'main/part', 'app/main/part.php'];
        yield 'a name with a dash' => ['my-app.main', 'main/a-part', 'my_app/main/a-part.php'];
        yield 'of a namespace with one part' => ['main', 'main/part', 'main/part.php'];
        yield 'from the root' => ['app.site.main', '/shared/extra', 'shared/extra.php'];
        yield 'with a way back' => ['app.main', 'main/../extra', 'app/extra.php'];
        yield 'a backslash is part of a name' => ['app.main', 'a\\b', 'app/a\\b.php'];
    }

    public function test_a_path_does_not_leave_the_output_directory(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('(load "main/../../../extra")');

        $this->resolver()->resolveLoaded('app.main', 'main/../../../extra');
    }

    private function resolver(): CompiledTargetPathResolver
    {
        $compilerFacade = $this->createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('encodeNs')->willReturnCallback(
            static fn(string $ns): string => str_replace(['.', '-'], ['\\', '_'], $ns),
        );

        return new CompiledTargetPathResolver($compilerFacade);
    }
}
