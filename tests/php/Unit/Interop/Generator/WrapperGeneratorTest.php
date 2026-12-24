<?php

declare(strict_types=1);

namespace PhelTest\Unit\Interop\Generator;

use Phel\Interop\Domain\Generator\Builder\CompiledPhpClassBuilder;
use Phel\Interop\Domain\Generator\Builder\CompiledPhpMethodBuilder;
use Phel\Interop\Domain\Generator\Builder\WrapperRelativeFilenamePathBuilder;
use Phel\Interop\Domain\Generator\WrapperGenerator;
use Phel\Interop\Domain\Generator\WrapperGeneratorInterface;
use Phel\Interop\Domain\ReadModel\FunctionToExport;
use Phel\Lang\FnInterface;
use Phel\Shared\VersionResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WrapperGeneratorTest extends TestCase
{
    public function test_two_functions_for_one_method_are_refused(): void
    {
        $functions = [
            new FunctionToExport(new class() implements FnInterface {
                public const BOUND_TO = 'my_app\\calc\\is_even';

                public function __invoke(): void {}
            }),
            new FunctionToExport(new class() implements FnInterface {
                public const BOUND_TO = 'my_app\\calc\\is_even?';

                public function __invoke(): void {}
            }),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot export is-even and is-even? of my-app.calc: both become the PHP method isEven().');

        $this->createWrapperGenerator()->generateCompiledPhp('my_app\\calc', $functions);
    }

    public function test_generate_compiled_php(): void
    {
        $generator = $this->createWrapperGenerator();
        $phelNs = 'custom_namespace\\file_name_example';

        $functionToExport = new FunctionToExport(new class() implements FnInterface {
            public const BOUND_TO = 'custom_namespace\\file_name_example\\phel_function_example';

            public function __invoke(int $a, int ...$b): int|float
            {
                return $a + array_sum($b);
            }
        });

        $wrapper = $generator->generateCompiledPhp($phelNs, [$functionToExport]);

        self::assertSame('CustomNamespace/FileNameExample.php', $wrapper->relativeFilenamePath());

        $expectedCompiledPhp = <<<'TXT'
<?php declare(strict_types=1);

namespace PhelGenerated\CustomNamespace;

use Phel\Interop\PhelCallerTrait;

\Phel::assertBuiltWith('$PHEL_VERSION$');

/**
 * THIS FILE IS AUTO-GENERATED, DO NOT CHANGE ANYTHING IN THIS FILE
 */
final class FileNameExample
{
    use PhelCallerTrait;

    /**
     * @param int $a
     * @param int ...$b
     * @return int|float
     */
    public static function phelFunctionExample(int $a, int ...$b): int|float
    {
        return self::callPhel('custom-namespace\\file-name-example', 'phel-function-example', $a, ...$b);
    }

}
TXT;
        self::assertSame(
            str_replace('$PHEL_VERSION$', VersionResolver::current(), $expectedCompiledPhp),
            $wrapper->compiledPhp(),
        );
    }

    private function createWrapperGenerator(): WrapperGeneratorInterface
    {
        return new WrapperGenerator(
            new CompiledPhpClassBuilder(
                prefixNamespace: 'PhelGenerated',
                methodBuilder: new CompiledPhpMethodBuilder(),
            ),
            new WrapperRelativeFilenamePathBuilder(),
        );
    }
}
