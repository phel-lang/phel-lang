<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Api\Definition;
use Phel\Shared\DeprecationResolver;

use function array_any;
use function array_push;
use function count;
use function implode;
use function is_string;
use function sprintf;
use function str_ends_with;

/**
 * The definitions that a form makes, as far as the text shows them:
 * what a macro of the project defines stays unseen.
 *
 * @internal
 */
final class DefinitionReader
{
    private const array KINDS = [
        'def' => Definition::KIND_DEF,
        'def-' => Definition::KIND_DEF,
        'defonce' => Definition::KIND_DEF,
        'defn' => Definition::KIND_DEFN,
        'defn-' => Definition::KIND_DEFN,
        'defmulti' => Definition::KIND_DEFN,
        'deftest' => Definition::KIND_DEFN,
        'defspec' => Definition::KIND_DEFN,
        'defbench' => Definition::KIND_DEFN,
        'deftrace' => Definition::KIND_DEFN,
        'defmacro' => Definition::KIND_DEFMACRO,
        'defmacro-' => Definition::KIND_DEFMACRO,
        'defstruct' => Definition::KIND_DEFSTRUCT,
        'defstruct*' => Definition::KIND_DEFSTRUCT,
        'defrecord' => Definition::KIND_DEFSTRUCT,
        'deftype' => Definition::KIND_DEFSTRUCT,
        'defenum' => Definition::KIND_DEFENUM,
        'definterface' => Definition::KIND_DEFINTERFACE,
        'defprotocol' => Definition::KIND_DEFPROTOCOL,
        'defexception' => Definition::KIND_DEFEXCEPTION,
    ];

    private const string FIELDS = 'the fields';

    /** The names that a form adds, with the parameters of a function and null for a value. */
    private const array DERIVED = [
        'defstruct' => ['%s?' => '[x]'],
        'defrecord' => ['->%s' => self::FIELDS, 'map->%s' => '[map]', '%s?' => '[x]'],
        'deftype' => ['->%s' => self::FIELDS, '%s?' => '[x]'],
        'defenum' => ['%s?' => '[x]'],
        'defexception' => ['%s?' => '[x]'],
        'defmulti' => ['%s-methods' => null, '%s-prefers' => null],
    ];

    /** What is written in there defines nothing, or only when a macro is used. */
    private const array CLOSED = ['quote' => true, 'comment' => true, 'defmacro' => true, 'defmacro-' => true, 'ns' => true];

    /**
     * Also those inside of another form: a `def` in a `when` or in a function
     * defines a name of the namespace, too.
     *
     * @return list<Definition>
     */
    public function definitionsIn(mixed $form, string $namespace, string $uri): array
    {
        if (!$form instanceof PersistentListInterface && !$form instanceof PersistentVectorInterface) {
            return [];
        }

        $head = $form instanceof PersistentListInterface && count($form) > 1 ? $form->get(0) : null;
        $formName = $head instanceof Symbol ? $head->getName() : '';
        $definitions = $form instanceof PersistentListInterface ? $this->definitionsOf($form, $formName, $namespace, $uri) : [];
        if (isset(self::CLOSED[$formName])) {
            return $definitions;
        }

        foreach ($form as $part) {
            array_push($definitions, ...$this->definitionsIn($part, $namespace, $uri));
        }

        return $definitions;
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<Definition>
     */
    private function definitionsOf(PersistentListInterface $form, string $formName, string $namespace, string $uri): array
    {
        $kind = self::KINDS[$formName] ?? null;
        $name = $kind === null ? null : $form->get(1);
        if ($kind === null || !$name instanceof Symbol) {
            return [];
        }

        $definition = $this->definition($form, $name, $kind, $namespace, $uri, $formName);
        $definitions = [$definition];
        foreach (self::DERIVED[$formName] ?? [] as $pattern => $parameters) {
            $definitions[] = new Definition(
                namespace: $namespace,
                name: sprintf($pattern, $definition->name),
                uri: $uri,
                line: $definition->line,
                col: $definition->col,
                kind: $parameters === null ? Definition::KIND_DEF : Definition::KIND_DEFN,
                signature: match ($parameters) {
                    null => [],
                    self::FIELDS => $definition->signature,
                    default => [$parameters],
                },
                docstring: '',
                private: false,
                deprecated: $definition->deprecated,
                derivedFrom: $definition->name,
            );
        }

        return $definition->hasMethods()
            ? [...$definitions, ...$this->methods($form, $definition->name, $namespace, $uri)]
            : $definitions;
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<Definition>
     */
    private function methods(PersistentListInterface $form, string $owner, string $namespace, string $uri): array
    {
        $methods = [];
        foreach ($form as $part) {
            // `:php/const` and what follows is for the PHP interface only.
            if ($part instanceof Keyword && $part->getFullName() === 'php/const') {
                break;
            }

            $name = $part instanceof PersistentListInterface && count($part) > 1 ? $part->get(0) : null;
            if ($part instanceof PersistentListInterface && $name instanceof Symbol) {
                $methods[] = $this->definition($part, $name, Definition::KIND_DEFN, $namespace, $uri, owner: $owner);
            }
        }

        return $methods;
    }

    /**
     * @param PersistentListInterface<mixed> $form
     */
    private function definition(
        PersistentListInterface $form,
        Symbol $name,
        string $kind,
        string $namespace,
        string $uri,
        string $formName = '',
        string $owner = '',
    ): Definition {
        $start = $name->getStartLocation() ?? $form->getStartLocation();
        $maps = $this->metadataMaps($form, $kind === Definition::KIND_DEF);

        return new Definition(
            namespace: $namespace,
            name: $name->getName(),
            uri: $uri,
            line: $start?->getLine() ?? 0,
            // Columns of the reader count from 0, those of a Definition from 1.
            col: $start instanceof SourceLocation ? $start->getColumn() + 1 : 0,
            kind: $kind,
            signature: $kind === Definition::KIND_DEF ? [] : $this->signature($form, $formName === ''),
            docstring: $this->docstring($form, $kind, $formName === ''),
            private: $this->isPrivate($name, $formName, $maps),
            deprecated: $this->deprecation($name, $maps),
            owner: $owner,
        );
    }

    /**
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<string> one entry for each arity
     */
    private function signature(PersistentListInterface $form, bool $isMethod): array
    {
        $arities = [];
        foreach ($form as $part) {
            if ($part instanceof PersistentVectorInterface) {
                $arities[] = $this->parameters($part);
                if (!$isMethod) {
                    break;
                }
            } elseif ($part instanceof PersistentListInterface && count($part) > 0) {
                $parameters = $part->get(0);
                if ($parameters instanceof PersistentVectorInterface) {
                    $arities[] = $this->parameters($parameters);
                }
            }
        }

        return $arities;
    }

    /**
     * @param PersistentVectorInterface<mixed> $vector
     */
    private function parameters(PersistentVectorInterface $vector): string
    {
        $parts = [];
        foreach ($vector as $item) {
            if ($item instanceof Symbol) {
                $parts[] = $item->getName();
            } elseif ($item instanceof Keyword) {
                $parts[] = ':' . $item->getName();
            } elseif (is_string($item)) {
                $parts[] = '"' . $item . '"';
            }
        }

        return '[' . implode(' ', $parts) . ']';
    }

    /**
     * @param PersistentListInterface<mixed> $form
     */
    private function docstring(PersistentListInterface $form, string $kind, bool $isMethod): string
    {
        if ($isMethod) {
            foreach ($form as $part) {
                if (is_string($part)) {
                    return $part;
                }
            }

            return '';
        }

        // `(def name "text")` has a value there.
        $candidate = count($form) > ($kind === Definition::KIND_DEF ? 3 : 2) ? $form->get(2) : null;

        return is_string($candidate) ? $candidate : '';
    }

    /**
     * @param list<PersistentMapInterface<mixed, mixed>> $maps
     */
    private function isPrivate(Symbol $name, string $formName, array $maps): bool
    {
        $private = Keyword::create('private');

        return str_ends_with($formName, '-')
            || $name->getMeta()?->find($private) === true
            || array_any($maps, static fn(PersistentMapInterface $meta): bool => $meta->find($private) === true);
    }

    /**
     * The `:deprecated` entry of the metadata, attached to the name
     * (`^:deprecated foo`) or in the metadata map. A string is the reason, and
     * `true` gives the literal `'deprecated'`. A docstring that mentions the word
     * means nothing.
     *
     * @param list<PersistentMapInterface<mixed, mixed>> $maps
     */
    private function deprecation(Symbol $name, array $maps): string
    {
        foreach ([$name->getMeta(), ...$maps] as $meta) {
            $reason = DeprecationResolver::reasonFromMeta($meta);
            if ($reason !== '') {
                return $reason;
            }
        }

        return '';
    }

    /**
     * The maps between the name and the parameters or the value.
     *
     * @param PersistentListInterface<mixed> $form
     *
     * @return list<PersistentMapInterface<mixed, mixed>>
     */
    private function metadataMaps(PersistentListInterface $form, bool $endsWithValue): array
    {
        $maps = [];
        $size = count($form) - ($endsWithValue ? 1 : 0);
        for ($i = 2; $i < $size; ++$i) {
            $part = $form->get($i);
            if ($part instanceof PersistentVectorInterface) {
                break;
            }

            if ($part instanceof PersistentMapInterface) {
                $maps[] = $part;
            }
        }

        return $maps;
    }
}
