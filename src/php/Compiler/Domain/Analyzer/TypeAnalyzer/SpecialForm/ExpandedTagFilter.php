<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\PhpClassLike;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;
use Phel\Shared\TagResolver;

use function array_filter;
use function array_find;
use function array_intersect;
use function array_unique;
use function count;
use function explode;
use function in_array;
use function is_string;
use function ltrim;
use function preg_split;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;

use const PREG_SPLIT_NO_EMPTY;

/**
 * Leaves out a type tag that a macro wrote and that names no type. In 1.0.0 a
 * template lost its tags, so a macro with the hints of Clojure code, such as
 * `^long` or `^Number`, has to go on compiling in every 1.x. Without the tag it
 * does what it did there. A tag that somebody typed at this place keeps its
 * error ({@see TypeTagGuard}).
 *
 * @internal
 */
final class ExpandedTagFilter
{
    /**
     * Words of PHP that are no type for a function: it always gives a value, and
     * its class is one that Phel makes.
     */
    private const array NO_FUNCTION_TYPES = ['void', 'never', 'self', 'static', 'parent'];

    private const array NO_PROPERTY_TYPES = [...self::NO_FUNCTION_TYPES, 'callable'];

    private const array NO_INTERFACE_ARGUMENT_TYPES = ['void', 'never', 'static', 'parent'];

    /**
     * @param PersistentVectorInterface<mixed> $params
     *
     * @return PersistentVectorInterface<mixed>
     */
    public static function paramVector(PersistentVectorInterface $params, AnalyzerInterface $analyzer): PersistentVectorInterface
    {
        $result = $params;
        for ($i = 0, $n = count($params); $i < $n; ++$i) {
            $param = $params->get($i);
            if ($param instanceof Symbol) {
                $filtered = self::symbol($param, $params, $analyzer, self::NO_FUNCTION_TYPES);
                if ($filtered !== $param) {
                    $result = $result->update($i, $filtered);
                }
            }
        }

        $meta = self::meta($params, $params, $analyzer, self::NO_FUNCTION_TYPES);

        return $meta === $params->getMeta() ? $result : $result->withMeta($meta);
    }

    /**
     * A tag that the compiler itself puts on a function, judged already. With the
     * place of the parameters it does not look like one that a macro wrote, and an
     * error about it says where.
     *
     * @param PersistentVectorInterface<mixed> $params
     */
    public static function settled(Symbol|string $tag, PersistentVectorInterface $params): Symbol
    {
        $symbol = $tag instanceof Symbol ? clone $tag : Symbol::createForNamespace(null, $tag);

        return $symbol
            ->setStartLocation($params->getStartLocation() ?? SourceLocation::unknown())
            ->setEndLocation($params->getEndLocation());
    }

    /**
     * @param PersistentListInterface<mixed> $def
     */
    public static function definitionName(Symbol $name, PersistentListInterface $def, AnalyzerInterface $analyzer): Symbol
    {
        return self::symbol($name, $def, $analyzer, self::NO_FUNCTION_TYPES);
    }

    /**
     * @param PersistentVectorInterface<mixed> $fields
     */
    public static function structField(Symbol $field, PersistentVectorInterface $fields, AnalyzerInterface $analyzer): Symbol
    {
        return self::symbol($field, $fields, $analyzer, self::NO_PROPERTY_TYPES);
    }

    /**
     * @param PersistentVectorInterface<mixed> $arguments
     */
    public static function interfaceArgument(Symbol $argument, PersistentVectorInterface $arguments, AnalyzerInterface $analyzer): Symbol
    {
        return self::symbol($argument, $arguments, $analyzer, self::NO_INTERFACE_ARGUMENT_TYPES);
    }

    /**
     * @param PersistentListInterface<mixed> $method
     */
    public static function interfaceMethodName(Symbol $name, PersistentListInterface $method, AnalyzerInterface $analyzer): Symbol
    {
        return self::symbol($name, $method, $analyzer, ['parent']);
    }

    /**
     * @param PersistentListInterface<mixed>|PersistentVectorInterface<mixed> $form     the symbol stands in
     * @param list<string>                                                    $rejected PHP types that are none here
     */
    private static function symbol(
        Symbol $symbol,
        PersistentVectorInterface|PersistentListInterface $form,
        AnalyzerInterface $analyzer,
        array $rejected,
    ): Symbol {
        $meta = self::meta($symbol, $form, $analyzer, $rejected);

        return $meta === $symbol->getMeta() ? $symbol : $symbol->withMeta($meta);
    }

    /**
     * @param PersistentVectorInterface<mixed>|Symbol                         $owner
     * @param PersistentListInterface<mixed>|PersistentVectorInterface<mixed> $form
     * @param list<string>                                                    $rejected
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    private static function meta(
        Symbol|PersistentVectorInterface $owner,
        PersistentVectorInterface|PersistentListInterface $form,
        AnalyzerInterface $analyzer,
        array $rejected,
    ): ?PersistentMapInterface {
        $meta = $owner->getMeta();
        $tagKey = Keyword::create('tag');
        $tag = $meta?->find($tagKey);
        if (!$meta instanceof PersistentMapInterface || $tag === null || !self::isExpanded($tag, $owner)) {
            return $meta;
        }

        $canonical = TagCanonicalizer::symbol(Symbol::create('x')->withMeta($meta), $analyzer)->getMeta()?->find($tagKey);
        $unknown = self::unknownName($canonical, $analyzer, $rejected);
        if ($unknown === null) {
            return $meta;
        }

        if (!self::isDefinedHere($unknown, $analyzer)) {
            $origin = $owner->getStartLocation()?->getExpansionOrigin() ?? $form->getStartLocation()?->getExpansionOrigin();
            self::warn($unknown, $origin, $form->getStartLocation());
        }

        return $meta->remove($tagKey);
    }

    /**
     * The reader gives each symbol its place, and code from a template has none.
     * A string has no place, so there it is the one of the form with the tag.
     *
     * @param PersistentVectorInterface<mixed>|Symbol $owner
     */
    private static function isExpanded(mixed $tag, Symbol|PersistentVectorInterface $owner): bool
    {
        if ($tag instanceof Symbol || $tag instanceof PersistentListInterface || $tag instanceof PersistentVectorInterface) {
            return !$tag->getStartLocation() instanceof SourceLocation;
        }

        $location = $owner->getStartLocation();
        if (!$location instanceof SourceLocation) {
            return true;
        }

        $origin = $location->getExpansionOrigin();

        return $origin instanceof SourceLocation && !DeprecationWarnings::isBundledStdlibSource($origin->getFile());
    }

    /**
     * @param list<string> $rejected
     */
    private static function unknownName(mixed $tag, AnalyzerInterface $analyzer, array $rejected): ?string
    {
        if ($tag instanceof PersistentListInterface || $tag instanceof PersistentVectorInterface) {
            foreach ($tag as $member) {
                $unknown = self::unknownName($member, $analyzer, $rejected);
                if ($unknown !== null) {
                    return $unknown;
                }
            }

            return null;
        }

        $written = $tag instanceof Symbol ? $tag->getFullName() : $tag;
        if (!is_string($written) || in_array($written, ['Object', 'java.lang.Object'], true)) {
            return null;
        }

        if (!self::isValidUnion($written)) {
            return $written;
        }

        return array_find(
            preg_split('/[|&?()\s]+/', $written, flags: PREG_SPLIT_NO_EMPTY) ?: [],
            static fn(string $name): bool => !self::isType($name, $analyzer, $rejected),
        );
    }

    /**
     * PHP does not compile `?mixed`, `?int|string`, `int|int` or `bool|false`.
     */
    private static function isValidUnion(string $type): bool
    {
        $names = explode('|', strtolower(ltrim($type, '?')));
        if ($names === [strtolower($type)]) {
            return true;
        }

        return array_intersect($names, ['mixed', 'void', 'never']) === []
            && count(array_unique($names)) === count($names)
            && (!str_starts_with($type, '?') || (count($names) === 1 && $names !== ['null']))
            && (!in_array('bool', $names, true) || array_intersect($names, ['true', 'false']) === []);
    }

    /**
     * @param list<string> $rejected
     */
    private static function isType(string $name, AnalyzerInterface $analyzer, array $rejected): bool
    {
        if (in_array(strtolower($name), TypeTagGuard::PHP_TYPES, true)) {
            return !in_array(strtolower($name), $rejected, true);
        }

        $class = ltrim(str_replace('.', '\\', $name), '\\');

        return isset(TagResolver::TYPE_ALIASES[$name])
            || TypeTagGuard::isDeclaring($class, $analyzer)
            || (!str_contains($class, '/') && PhpClassLike::exists($class));
    }

    /**
     * The form with the tag declares the type, too, which PHP knows only later.
     */
    private static function isDefinedHere(string $name, AnalyzerInterface $analyzer): bool
    {
        return str_starts_with($name, '\\' . new Munge()->encodePhpNs($analyzer->getNamespace()) . '\\');
    }

    private static function warn(string $name, ?SourceLocation $origin, ?SourceLocation $call): void
    {
        if (!$origin instanceof SourceLocation) {
            return;
        }

        // A type below this place is one, only too late for this function.
        $files = array_filter([$origin->getFile(), $call?->getFile() ?? '']);
        if (array_find($files, static fn(string $file): bool => TagCanonicalizer::declaresType($file, $name)) !== null) {
            return;
        }

        $suggestion = TypeTagGuard::CLOJURE_PRIMITIVES[strtolower($name)] ?? null;
        CompilerWarnings::warnOnceForSource(
            $origin->getFile(),
            sprintf('expanded-tag/%d/%s', $origin->getLine(), $name),
            sprintf(
                'The macro at %s:%d writes the tag ^%s, which is no type here. It is left out%s',
                $origin->getFile(),
                $origin->getLine(),
                ltrim($name, '\\'),
                $suggestion === null ? '' : sprintf(". Did you mean '%s'?", $suggestion),
            ),
        );
    }
}
