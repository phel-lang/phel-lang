<?php

declare(strict_types=1);

namespace Phel\Shared\Api;

use function in_array;
use function strlen;

/**
 * @phpstan-type SerializedDefinition array{
 *     namespace: string,
 *     name: string,
 *     uri: string,
 *     line: int,
 *     col: int,
 *     kind: string,
 *     signature: list<string>,
 *     docstring: string,
 *     private: bool,
 *     deprecated: string,
 *     derivedFrom: string,
 *     owner: string,
 * }
 */
final readonly class Definition
{
    public const string KIND_DEFN = 'defn';

    public const string KIND_DEF = 'def';

    public const string KIND_DEFMACRO = 'defmacro';

    public const string KIND_DEFSTRUCT = 'defstruct';

    public const string KIND_DEFPROTOCOL = 'defprotocol';

    public const string KIND_DEFINTERFACE = 'definterface';

    public const string KIND_DEFENUM = 'defenum';

    public const string KIND_DEFEXCEPTION = 'defexception';

    public const string KIND_UNKNOWN = 'unknown';

    /**
     * @param list<string> $signature
     * @param string       $deprecated  reason recorded in the `:deprecated` metadata,
     *                                  or `''` when the definition is not deprecated;
     *                                  a bare `^:deprecated` yields `'deprecated'`
     * @param string       $derivedFrom the name in the source when the form makes this one from it, as
     *                                  `Point` for `->Point`, or `''`
     * @param string       $owner       the protocol or the interface that declares this method, or `''`
     */
    public function __construct(
        public string $namespace,
        public string $name,
        public string $uri,
        public int $line,
        public int $col,
        public string $kind,
        public array $signature,
        public string $docstring,
        public bool $private,
        public string $deprecated = '',
        public string $derivedFrom = '',
        public string $owner = '',
    ) {}

    /**
     * Whether the name is one of a PHP class, too, as in `(Point. 1 2)` and `^Point p`.
     */
    public function isType(): bool
    {
        return in_array($this->kind, [self::KIND_DEFSTRUCT, self::KIND_DEFENUM, self::KIND_DEFINTERFACE, self::KIND_DEFEXCEPTION], true);
    }

    /**
     * Whether other forms implement methods of it.
     */
    public function hasMethods(): bool
    {
        return $this->kind === self::KIND_DEFPROTOCOL || $this->kind === self::KIND_DEFINTERFACE;
    }

    public function isDeprecated(): bool
    {
        return $this->deprecated !== '';
    }

    /**
     * The name at the place of the definition: `Point` for `->Point`.
     */
    public function writtenName(): string
    {
        return $this->derivedFrom === '' ? $this->name : $this->derivedFrom;
    }

    /**
     * What this definition is called once the written name is another one:
     * `->Dot` for `->Point` and `Dot`.
     */
    public function nameAfter(string $writtenName): string
    {
        if ($this->derivedFrom === '') {
            return $writtenName;
        }

        return str_ends_with($this->name, $this->derivedFrom)
            ? substr($this->name, 0, -strlen($this->derivedFrom)) . $writtenName
            : $writtenName . substr($this->name, strlen($this->derivedFrom));
    }

    /**
     * The written name that gives this definition the new one: `Dot` for
     * `->Point` and `->Dot`. Null when no name does, as for `Dot`.
     */
    public function writtenNameFor(string $newName): ?string
    {
        $added = strlen($this->nameAfter(''));
        $writtenName = $added > 0 && str_ends_with($this->name, $this->derivedFrom) ? substr($newName, $added) : substr($newName, 0, strlen($newName) - $added);

        return $writtenName !== '' && $this->nameAfter($writtenName) === $newName ? $writtenName : null;
    }

    public function fullName(): string
    {
        return $this->namespace . '/' . $this->name;
    }

    /**
     * @return SerializedDefinition
     */
    public function toArray(): array
    {
        return [
            'namespace' => $this->namespace,
            'name' => $this->name,
            'uri' => $this->uri,
            'line' => $this->line,
            'col' => $this->col,
            'kind' => $this->kind,
            'signature' => $this->signature,
            'docstring' => $this->docstring,
            'private' => $this->private,
            'deprecated' => $this->deprecated,
            'derivedFrom' => $this->derivedFrom,
            'owner' => $this->owner,
        ];
    }
}
