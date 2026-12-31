<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

/**
 * Builders for the parts every tool definition repeats.
 *
 * @internal
 */
final class ToolSchema
{
    /**
     * An object schema (JSON Schema 2020-12, the MCP default) that accepts
     * only the listed properties.
     *
     * @param array<string, array<string, mixed>> $properties
     * @param list<string>                        $required
     *
     * @return array<string, mixed>
     */
    public static function object(array $properties, array $required = []): array
    {
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? (object) [] : $properties,
            'additionalProperties' => false,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * The input of `resolve` and `references`: a symbol as seen from a namespace.
     *
     * @return array<string, mixed>
     */
    public static function symbolQuery(): array
    {
        return self::object([
            'namespace' => self::string('The namespace the symbol is used in or defined in, e.g. "app.main".'),
            'symbol' => self::string('The symbol, bare ("greet") or qualified by its full namespace ("app.greeter/greet"), not by an alias.'),
        ], ['namespace', 'symbol']);
    }

    /**
     * @return array{type: string, description: string}
     */
    public static function string(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }

    /**
     * @return array{type: string, minimum: int, maximum?: int, default?: int, description: string}
     */
    public static function integer(string $description, int $minimum, ?int $maximum = null, ?int $default = null): array
    {
        $schema = ['type' => 'integer', 'minimum' => $minimum];
        if ($maximum !== null) {
            $schema['maximum'] = $maximum;
        }

        if ($default !== null) {
            $schema['default'] = $default;
        }

        return $schema + ['description' => $description];
    }

    /**
     * @return array{type: string, items: array{type: string, minLength: int}, description: string}
     */
    public static function stringList(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'string', 'minLength' => 1], 'description' => $description];
    }

    /**
     * Tool annotations. Read-only is for a tool that provably runs no project
     * code (it reads source text or a catalog): it does not modify its
     * environment and works on the project alone (`openWorldHint` false). A
     * tool that loads or evaluates project code can do whatever that code
     * does, so it carries the defaults of an open, destructive tool.
     *
     * @return array<string, bool|string>
     */
    public static function annotations(string $title, bool $readOnly): array
    {
        return $readOnly
            ? ['title' => $title, 'readOnlyHint' => true, 'openWorldHint' => false]
            : ['title' => $title, 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true];
    }
}
