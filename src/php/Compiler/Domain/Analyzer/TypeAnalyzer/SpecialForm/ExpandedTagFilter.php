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
use function count;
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
    /** They are types of PHP, but not for a value that is passed to a function. */
    private const array NO_PARAMETER_TYPES = ['void', 'never'];

    /** The class would be the one that Phel makes for the function. */
    private const array CLASS_SCOPE_TYPES = ['self', 'static', 'parent'];

    /** PHP rejects them as a part of a bigger type. */
    private const array STANDALONE_TYPES = ['mixed', 'void', 'never'];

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
                $filtered = self::symbol($param, $params, $analyzer, [...self::NO_PARAMETER_TYPES, ...self::CLASS_SCOPE_TYPES]);
                if ($filtered !== $param) {
                    $result = $result->update($i, $filtered);
                }
            }
        }

        $meta = self::meta($params, $params, $analyzer, self::CLASS_SCOPE_TYPES);

        return $meta === $params->getMeta() ? $result : $result->withMeta($meta);
    }

    /**
     * @param PersistentListInterface<mixed>|PersistentVectorInterface<mixed>|Symbol $form     the symbol stands in
     * @param list<string>                                                           $rejected PHP types that are none here
     */
    public static function symbol(
        Symbol $symbol,
        Symbol|PersistentVectorInterface|PersistentListInterface $form,
        AnalyzerInterface $analyzer,
        array $rejected = self::NO_PARAMETER_TYPES,
    ): Symbol {
        $meta = self::meta($symbol, $form, $analyzer, $rejected);

        return $meta === $symbol->getMeta() ? $symbol : $symbol->withMeta($meta);
    }

    /**
     * @param PersistentVectorInterface<mixed>|Symbol                                $owner
     * @param PersistentListInterface<mixed>|PersistentVectorInterface<mixed>|Symbol $form
     * @param list<string>                                                           $rejected
     *
     * @return PersistentMapInterface<mixed, mixed>|null
     */
    private static function meta(
        Symbol|PersistentVectorInterface $owner,
        Symbol|PersistentVectorInterface|PersistentListInterface $form,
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

        $origin = $owner->getStartLocation()?->getExpansionOrigin() ?? $form->getStartLocation()?->getExpansionOrigin();
        if (!self::isDefinedHere($unknown, $analyzer)) {
            self::warn($unknown, $origin, $form->getStartLocation());
        }

        return $meta->remove($tagKey);
    }

    /**
     * The reader gives each symbol its place, and code from a template has none.
     * `defn` moves the tag of a name to the parameters, so a string that a macro
     * of the library handed on counts as typed.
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

        $names = preg_split('/[|&?()\s]+/', $written, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if ($names !== [$written]) {
            $rejected = [...$rejected, ...self::STANDALONE_TYPES];
        }

        return array_find($names, static fn(string $name): bool => !self::isType($name, $analyzer, $rejected));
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
