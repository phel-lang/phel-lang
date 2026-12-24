<?php

declare(strict_types=1);

namespace Phel\Interop\Domain\Generator\Builder;

use Phel\Interop\Domain\ReadModel\FunctionToExport;
use Phel\Shared\VersionResolver;
use RuntimeException;

use function sprintf;
use function str_replace;
use function strtolower;

/**
 * @internal
 */
final readonly class CompiledPhpClassBuilder
{
    public function __construct(
        private string $prefixNamespace,
        private CompiledPhpMethodBuilder $methodBuilder,
    ) {}

    /**
     * @param list<FunctionToExport> $functionsToExport
     */
    public function build(string $phelNs, array $functionsToExport): string
    {
        return str_replace([
            '$NAMESPACE$',
            '$CLASS_NAME$',
            '$METHODS$',
            '$PHEL_VERSION$',
        ], [
            $this->buildNamespace($phelNs),
            $this->buildClassName($phelNs),
            $this->buildCompiledPhpMethods($phelNs, $functionsToExport),
            VersionResolver::current(),
        ], $this->classTemplate());
    }

    /**
     * Derives the PHP namespace for the wrapper from the Phel namespace.
     *
     * The last Phel segment names the class (built separately in buildClassName());
     * the remaining segments become the PHP namespace after PascalCase conversion,
     * prepended with the configured prefix namespace when one is set.
     */
    private function buildNamespace(string $phelNs): string
    {
        $phelNsWords = $this->splitNamespace($phelNs);
        array_pop($phelNsWords);
        $pascalWords = array_map($this->underscoreToPascalCase(...), $phelNsWords);
        $normalizedNamespace = implode('\\', $pascalWords);

        if ($this->prefixNamespace === '' || $this->prefixNamespace === '0') {
            return $normalizedNamespace;
        }

        return $this->prefixNamespace . '\\' . $normalizedNamespace;
    }

    private function buildClassName(string $phelNs): string
    {
        $words = $this->splitNamespace($phelNs);
        $className = array_pop($words) ?? $phelNs;

        return $this->underscoreToPascalCase($className);
    }

    /**
     * @return list<string>
     */
    private function splitNamespace(string $phelNs): array
    {
        return explode('.', str_replace('\\', '.', $phelNs));
    }

    /**
     * @param list<FunctionToExport> $functionsToExport
     */
    private function buildCompiledPhpMethods(string $phelNs, array $functionsToExport): string
    {
        $this->assertOneFunctionForEachMethod($phelNs, $functionsToExport);

        $compiledMethods = '';
        foreach ($functionsToExport as $functionToExport) {
            $compiledMethods .= $this->methodBuilder->build($phelNs, $functionToExport);
        }

        return $compiledMethods;
    }

    /**
     * `add` and `add?` both become `add()`, and PHP does not load such a class.
     *
     * @param list<FunctionToExport> $functionsToExport
     */
    private function assertOneFunctionForEachMethod(string $phelNs, array $functionsToExport): void
    {
        $names = [];
        foreach ($functionsToExport as $functionToExport) {
            $method = $this->methodBuilder->methodName($functionToExport);
            $name = $this->methodBuilder->phelName($functionToExport);
            $other = $names[strtolower($method)] ?? null;
            if ($other !== null) {
                throw new RuntimeException(sprintf(
                    'Cannot export %1$s and %2$s of %3$s: both become the PHP method %4$s(). Rename one of them, or export only one.',
                    $other,
                    $name,
                    str_replace(['_', '\\'], ['-', '.'], $phelNs),
                    $method,
                ));
            }

            $names[strtolower($method)] = $name;
        }
    }

    private function underscoreToPascalCase(string $string): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));
    }

    private function classTemplate(): string
    {
        return <<<'TXT'
<?php declare(strict_types=1);

namespace $NAMESPACE$;

use Phel\Interop\PhelCallerTrait;

\Phel::assertBuiltWith('$PHEL_VERSION$');

/**
 * THIS FILE IS AUTO-GENERATED, DO NOT CHANGE ANYTHING IN THIS FILE
 */
final class $CLASS_NAME$
{
    use PhelCallerTrait;
$METHODS$
}
TXT;
    }
}
