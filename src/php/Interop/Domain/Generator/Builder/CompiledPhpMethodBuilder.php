<?php

declare(strict_types=1);

namespace Phel\Interop\Domain\Generator\Builder;

use Phel\Interop\Domain\ReadModel\FunctionToExport;
use Phel\Shared\PhpAttributeRenderer;
use Phel\Shared\ScalarCoercion;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

use function array_any;
use function array_map;
use function implode;
use function in_array;
use function sprintf;

/**
 * @internal
 */
final readonly class CompiledPhpMethodBuilder
{
    public function __construct(
        private PhpAttributeRenderer $attributeRenderer = new PhpAttributeRenderer(),
    ) {}

    /**
     * Generates the PHP source of a single wrapper method for an exported Phel function.
     *
     * The compiled Phel function is a class whose `BOUND_TO` constant holds its
     * fully qualified Phel name; reflection on its `__invoke` method provides the
     * parameter list and return type (the `:tag` metadata is compiled into that
     * signature). These are rendered into the method template, replacing the
     * `$DOC_BLOCK$`, `$ATTRIBUTES$`, `$METHOD_NAME$`, `$SIGNATURE_ARGS$`, `$ARGS$`,
     * `$RETURN_TYPE$`, `$PHEL_NAMESPACE$` and `$PHEL_FUNCTION_NAME$` tokens, so the
     * generated method delegates to `self::callPhel(...)` at runtime.
     */
    public function build(string $phelNs, FunctionToExport $functionToExport): string
    {
        $boundTo = $this->boundTo($functionToExport);
        $refInvoke = new ReflectionClass($functionToExport->fn())->getMethod('__invoke');

        return str_replace([
            '$DOC_BLOCK$',
            '$ATTRIBUTES$',
            '$METHOD_NAME$',
            '$SIGNATURE_ARGS$',
            '$RETURN_TYPE$',
            '$RETURN$',
            '$PHEL_NAMESPACE$',
            '$PHEL_FUNCTION_NAME$',
            '$ARGS$',
        ], [
            $this->buildDocBlock($refInvoke, $functionToExport->returnTag()),
            $this->buildAttributes($functionToExport),
            $this->buildMethodName($boundTo),
            $this->buildSignatureArgs($refInvoke),
            $this->buildReturnType($refInvoke),
            in_array($this->typeToString($refInvoke->getReturnType()), ['void', 'never'], true) ? '' : 'return ',
            str_replace(['_', '\\'], ['-', '\\\\'], $phelNs),
            $this->buildPhelFunctionName($boundTo),
            $this->buildArgs($refInvoke),
        ], $this->methodTemplate());
    }

    public function methodName(FunctionToExport $functionToExport): string
    {
        return $this->buildMethodName($this->boundTo($functionToExport));
    }

    public function phelName(FunctionToExport $functionToExport): string
    {
        return $functionToExport->definedAs() ?? $this->buildPhelFunctionName($this->boundTo($functionToExport));
    }

    private function boundTo(FunctionToExport $functionToExport): string
    {
        $ref = new ReflectionClass($functionToExport->fn());

        return $ref->hasConstant('BOUND_TO') ? ScalarCoercion::toString($ref->getConstant('BOUND_TO')) : '';
    }

    /**
     * Renders the function's `:php/attr` specs as indented PHP attribute lines
     * placed directly above the generated method, or '' when none are present.
     */
    private function buildAttributes(FunctionToExport $functionToExport): string
    {
        $lines = $this->attributeRenderer->render($functionToExport->attributes());

        return implode('', array_map(
            static fn(string $line): string => '    ' . $line . "\n",
            $lines,
        ));
    }

    private function buildMethodName(string $boundTo): string
    {
        $words = explode('\\', $boundTo);
        $className = array_pop($words);
        $camelCase = $this->underscoreToCamelCase($className);

        return $this->sanitizePhpIdentifier($camelCase);
    }

    private function underscoreToCamelCase(string $string): string
    {
        $str = str_replace(' ', '', ucwords(str_replace('_', ' ', $string)));

        return lcfirst($str);
    }

    private function buildArgs(ReflectionMethod $refInvoke): string
    {
        $args = array_map(
            static fn(array $p): string => ($p['variadic'] ? '...' : '') . '$' . $p['name'],
            $this->parameters($refInvoke),
        );

        return implode(', ', $args);
    }

    private function buildSignatureArgs(ReflectionMethod $refInvoke): string
    {
        $args = array_map(
            function (array $p): string {
                $typePrefix = $p['type'] instanceof ReflectionType ? $this->render($p['type']) . ' ' : '';
                $variadic = $p['variadic'] ? '...' : '';

                return $typePrefix . $variadic . '$' . $p['name'];
            },
            $this->parameters($refInvoke),
        );

        return implode(', ', $args);
    }

    /**
     * A multi-arity fn's `__invoke` takes optional fixed params and picks the
     * arity from `func_num_args()`, so its wrapper forwards `...$args` as
     * given: passing every param would always select the widest arity.
     *
     * @return list<array{type: ?ReflectionType, variadic: bool, name: string}>
     */
    private function parameters(ReflectionMethod $refInvoke): array
    {
        $params = $refInvoke->getParameters();
        if (array_any($params, static fn(ReflectionParameter $p): bool => $p->isOptional() && !$p->isVariadic())) {
            return [['type' => null, 'variadic' => true, 'name' => 'args']];
        }

        return array_map(
            static fn(ReflectionParameter $p): array => [
                'type' => $p->getType(),
                'variadic' => $p->isVariadic(),
                'name' => $p->getName(),
            ],
            $params,
        );
    }

    /**
     * Renders an indented `@param`/`@return` docblock for the wrapper method, or ''
     * when no type information exists (so untyped fns keep their previous output).
     */
    private function buildDocBlock(ReflectionMethod $refInvoke, ?string $returnTag): string
    {
        $docLines = [];
        $knowsAnyType = false;

        foreach ($this->parameters($refInvoke) as $param) {
            $paramType = $this->typeToString($param['type']);
            $knowsAnyType = $knowsAnyType || $paramType !== 'mixed';
            $variadicPrefix = $param['variadic'] ? '...' : '';
            $docLines[] = sprintf('@param %s %s$%s', $paramType, $variadicPrefix, $param['name']);
        }

        $returnDocType = $this->returnDocType($refInvoke, $returnTag);
        $knowsAnyType = $knowsAnyType || $returnDocType !== 'mixed';

        if (!$knowsAnyType) {
            return '';
        }

        $docLines[] = '@return ' . $returnDocType;

        return "    /**\n"
            . implode('', array_map(
                static fn(string $line): string => '     * ' . $line . "\n",
                $docLines,
            ))
            . "     */\n";
    }

    private function returnDocType(ReflectionMethod $refInvoke, ?string $returnTag): string
    {
        $reflected = $this->typeToString($refInvoke->getReturnType());

        // Multi-arity fns compile to an untyped `__invoke`; their return
        // `:tag` survives only in the definition metadata.
        if ($reflected === 'mixed' && $returnTag !== null) {
            return $returnTag;
        }

        return $reflected;
    }

    private function typeToString(?ReflectionType $type): string
    {
        return $type instanceof ReflectionType ? $this->render($type) : 'mixed';
    }

    /**
     * With a leading `\`, since the wrapper has a namespace of its own.
     */
    private function render(ReflectionType $type): string
    {
        if ($type instanceof ReflectionUnionType) {
            return implode('|', array_map(
                fn(ReflectionType $part): string => $part instanceof ReflectionIntersectionType ? '(' . $this->render($part) . ')' : $this->render($part),
                $type->getTypes(),
            ));
        }

        if ($type instanceof ReflectionIntersectionType) {
            return implode('&', array_map($this->render(...), $type->getTypes()));
        }

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || in_array($type->getName(), ['self', 'static', 'parent'], true)) {
            return $type->__toString();
        }

        return ($type->allowsNull() ? '?' : '') . '\\' . $type->getName();
    }

    private function buildPhelFunctionName(string $boundTo): string
    {
        $suffix = strrchr($boundTo, '\\');

        $functionName = $suffix === false ? $boundTo : substr($suffix, 1);

        return str_replace('_', '-', $functionName);
    }

    private function sanitizePhpIdentifier(string $identifier): string
    {
        $sanitized = (string) preg_replace('/\W/', '_', $identifier);
        $sanitized = (string) preg_replace('/_+/', '_', $sanitized);
        $sanitized = trim($sanitized, '_');

        if ($sanitized === '') {
            $sanitized = 'operator';
        }

        if (is_numeric($sanitized[0])) {
            return '_' . $sanitized;
        }

        return $sanitized;
    }

    private function buildReturnType(ReflectionMethod $refInvoke): string
    {
        $returnType = $refInvoke->getReturnType();

        if (!$returnType instanceof ReflectionType) {
            return ': mixed';
        }

        return ': ' . $this->render($returnType);
    }

    private function methodTemplate(): string
    {
        return <<<'TXT'

$DOC_BLOCK$$ATTRIBUTES$    public static function $METHOD_NAME$($SIGNATURE_ARGS$)$RETURN_TYPE$
    {
        $RETURN$self::callPhel('$PHEL_NAMESPACE$', '$PHEL_FUNCTION_NAME$', $ARGS$);
    }

TXT;
    }
}
