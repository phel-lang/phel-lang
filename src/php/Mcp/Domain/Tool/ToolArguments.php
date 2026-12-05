<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Tool;

use function array_is_list;
use function array_key_exists;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;

/**
 * Typed reads of a `tools/call` `arguments` object. A wrong type or range
 * throws {@see InvalidToolArgumentException}, which the server reports as a
 * tool result with `isError`.
 *
 * @internal
 */
final readonly class ToolArguments
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(
        private array $values,
    ) {}

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->values) && $this->values[$name] !== null;
    }

    public function requiredString(string $name): string
    {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            throw new InvalidToolArgumentException(sprintf('Missing required argument "%s".', $name));
        }

        if (!is_string($value)) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s" must be a string.', $name));
        }

        return $value;
    }

    public function optionalString(string $name): ?string
    {
        return $this->has($name) ? $this->requiredString($name) : null;
    }

    public function requiredInt(string $name, int $min, int $max): int
    {
        $value = $this->values[$name] ?? null;
        if ($value === null) {
            throw new InvalidToolArgumentException(sprintf('Missing required argument "%s".', $name));
        }

        // JSON has one number type: accept 2.0 for 2, reject 2.5.
        if (is_float($value) && $value === (float) (int) $value) {
            $value = (int) $value;
        }

        if (!is_int($value)) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s" must be an integer.', $name));
        }

        if ($value < $min || $value > $max) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s" must be between %d and %d, got %d.', $name, $min, $max, $value));
        }

        return $value;
    }

    public function optionalInt(string $name, int $default, int $min, int $max): int
    {
        return $this->has($name) ? $this->requiredInt($name, $min, $max) : $default;
    }

    /**
     * @return list<string>
     */
    public function requiredStringList(string $name): array
    {
        $list = $this->optionalStringList($name);
        if ($list === []) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s" must list at least one entry.', $name));
        }

        return $list;
    }

    /**
     * @return list<string>
     */
    public function optionalStringList(string $name): array
    {
        if (!$this->has($name)) {
            return [];
        }

        $value = $this->values[$name];
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidToolArgumentException(sprintf('Argument "%s" must be an array of strings.', $name));
        }

        $strings = [];
        foreach ($value as $entry) {
            if (!is_string($entry) || $entry === '') {
                throw new InvalidToolArgumentException(sprintf('Argument "%s" must be an array of non-empty strings.', $name));
            }

            $strings[] = $entry;
        }

        return $strings;
    }
}
