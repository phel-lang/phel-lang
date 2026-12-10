<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use BackedEnum;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;

use function implode;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function preg_replace;
use function preg_split;
use function rtrim;
use function sprintf;
use function trim;

/**
 * @internal
 */
final class PhpReflectionRenderer
{
    public function renderMethod(ReflectionMethod $method): string
    {
        return sprintf(
            '%s(%s)%s',
            $method->getName(),
            $this->renderParameters($method->getParameters()),
            $this->renderReturn($method->getReturnType()),
        );
    }

    /**
     * @param list<ReflectionParameter> $parameters
     */
    public function renderParameters(array $parameters): string
    {
        return implode(', ', $this->parameterLabels($parameters));
    }

    /**
     * One `type $name` label per parameter, each a substring of the rendered
     * method/function label so an editor can highlight the active argument.
     *
     * @param list<ReflectionParameter> $parameters
     *
     * @return list<string>
     */
    public function parameterLabels(array $parameters): array
    {
        $labels = [];
        foreach ($parameters as $parameter) {
            $type = $this->renderType($parameter->getType());
            $name = ($parameter->isVariadic() ? '...$' : '$') . $parameter->getName();
            $labels[] = $type === '' ? $name : $type . ' ' . $name;
        }

        return $labels;
    }

    /**
     * A raw `getDocComment()` result as plain text (delimiters and leading `*`
     * stripped), or an empty string when there is none. Internal PHP symbols
     * rarely carry doc comments, so this is usually empty for them.
     */
    public function cleanDoc(string|false $doc): string
    {
        if ($doc === false) {
            return '';
        }

        $lines = preg_split('/\r?\n/', $doc) ?: [];
        $cleaned = [];
        foreach ($lines as $line) {
            $line = trim($line);
            $line = preg_replace('#^/\*\*+#', '', $line) ?? $line;
            $line = preg_replace('#\*+/$#', '', $line) ?? $line;
            $line = preg_replace('#^\*\s?#', '', $line) ?? $line;
            $cleaned[] = rtrim($line);
        }

        return trim(implode("\n", $cleaned));
    }

    public function renderReturn(?ReflectionType $type): string
    {
        $rendered = $this->renderType($type);

        return $rendered === '' ? '' : ': ' . $rendered;
    }

    public function renderType(?ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return ($type->allowsNull() && $type->getName() !== 'null' && $type->getName() !== 'mixed' ? '?' : '')
                . $type->getName();
        }

        if ($type instanceof ReflectionType) {
            return $type->__toString();
        }

        return '';
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    public function classKind(ReflectionClass $reflection): string
    {
        return match (true) {
            $reflection->isInterface() => 'interface',
            $reflection->isEnum() => 'enum',
            $reflection->isTrait() => 'trait',
            $reflection->isAbstract() => 'abstract class',
            $reflection->isFinal() => 'final class',
            default => 'class',
        };
    }

    public function renderConstant(ReflectionClassConstant $constant): string
    {
        if ($constant->isEnumCase()) {
            $value = $constant->getValue();
            $suffix = $value instanceof BackedEnum ? ' = ' . $this->renderConstantValue($value->value) : '';

            return 'case ' . $constant->getName() . $suffix;
        }

        $rendered = $this->renderConstantValue($constant->getValue());

        return 'const ' . $constant->getName() . ($rendered === '' ? '' : ' = ' . $rendered);
    }

    private function renderConstantValue(mixed $value): string
    {
        return match (true) {
            is_string($value) => '"' . $value . '"',
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_int($value), is_float($value) => (string) $value,
            default => '',
        };
    }
}
