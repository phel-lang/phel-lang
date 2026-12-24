<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel;
use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassNameNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\PhpClassLike;
use Phel\Compiler\Domain\Analyzer\TypeClass;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;
use Phel\Shared\TagResolver;

use function array_find;
use function count;
use function file_get_contents;
use function in_array;
use function is_file;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function trim;

/**
 * Rewrites a declared `:tag` so a bare name the current namespace imported
 * with `:use` becomes the rooted class it names (`^Moment` under
 * `(:use DateTimeImmutable :as Moment)` becomes `\DateTimeImmutable`), and so
 * does a type the namespace declares or refers (`^point` in `app` becomes
 * `\app\point`) and one behind an alias (`^shapes/point`): an evaluated form
 * has no `namespace` line to resolve a bare name against.
 *
 * It runs where a tag is declared (fn params and return tag, `let`/`loop`
 * bindings, `def` meta, `foreach`, `defstruct` fields, `definterface`
 * members), while the owning namespace is the analyser's current one. The
 * rewritten tag is what the AST and the definition's meta carry, so a reader
 * in another namespace, an inlined body or a later compilation sees the
 * class the definition meant, never whatever its own `:use` table says.
 *
 * A tag with no imported member comes back as the same object, so an
 * untagged or scalar-tagged form costs one meta lookup.
 *
 * @internal
 */
final class TagCanonicalizer
{
    public static function symbol(Symbol $symbol, AnalyzerInterface $analyzer): Symbol
    {
        $meta = $symbol->getMeta();
        if (!$meta instanceof PersistentMapInterface) {
            return $symbol;
        }

        $canonical = self::meta($meta, $analyzer, $symbol->getStartLocation()?->getFile());

        return $canonical === $meta ? $symbol : $symbol->withMeta($canonical);
    }

    /**
     * The params' tags and the vector's own (return) tag.
     *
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
                $canonical = self::symbol($param, $analyzer);
                if ($canonical !== $param) {
                    $result = $result->update($i, $canonical);
                }
            }
        }

        $meta = $params->getMeta();
        $canonicalMeta = $meta instanceof PersistentMapInterface ? self::meta($meta, $analyzer, $params->getStartLocation()?->getFile()) : null;
        if ($result === $params && $canonicalMeta === $meta) {
            return $params;
        }

        return $result->withMeta($canonicalMeta)->copyLocationFrom($params);
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $meta
     *
     * @return PersistentMapInterface<mixed, mixed>
     */
    public static function meta(PersistentMapInterface $meta, AnalyzerInterface $analyzer, ?string $file = null): PersistentMapInterface
    {
        $key = Keyword::create('tag');
        $tag = $meta->find($key);
        $canonical = self::tag($tag, $analyzer, $file);

        return $canonical === $tag ? $meta : $meta->put($key, $canonical);
    }

    /**
     * A symbol tag stays a symbol and a string tag a string, so the meta
     * keeps its shape. A composite tag (a list is a union, a vector an
     * intersection) keeps its collection type and has each member rewritten:
     * the emitter joins those members as written, so an import left bare
     * would name a class in the generated file's own namespace.
     */
    private static function tag(mixed $tag, AnalyzerInterface $analyzer, ?string $file): mixed
    {
        if ($tag instanceof PersistentListInterface) {
            return self::unionTag($tag, $analyzer, $file);
        }

        if ($tag instanceof PersistentVectorInterface) {
            return self::intersectionTag($tag, $analyzer, $file);
        }

        $qualified = $tag instanceof Symbol ? self::qualifiedTag($tag, $analyzer) : null;
        if ($qualified instanceof Symbol) {
            return $qualified;
        }

        $name = $tag instanceof Symbol ? $tag->getName() : $tag;
        if (!is_string($name) || $name === '') {
            return $tag;
        }

        $expanded = TagResolver::expandImports($name, self::imports($analyzer, $name, $file ?? ($tag instanceof Symbol ? $tag->getStartLocation()?->getFile() : null)));
        if ($expanded === $name) {
            return $tag;
        }

        return $tag instanceof Symbol
            ? Symbol::create($expanded)->copyLocationFrom($tag)
            : $expanded;
    }

    /**
     * `^shapes/point`, and `^my-app.shapes.point` with a dash, which no PHP name has.
     */
    private static function qualifiedTag(Symbol $tag, AnalyzerInterface $analyzer): ?Symbol
    {
        $fullName = ltrim($tag->getFullName(), '?');
        if ($tag->getNamespace() === null && !str_contains($fullName, '-')) {
            return null;
        }

        $env = NodeEnvironment::empty();
        $resolved = $analyzer->resolve(Symbol::create($fullName)->copyLocationFrom($tag), $env);
        $class = TypeClass::reread($resolved, $env) ?? $resolved;

        return $class instanceof PhpClassNameNode
            ? Symbol::create((str_starts_with($tag->getFullName(), '?') ? '?' : '') . $class->getAbsolutePhpName())->copyLocationFrom($tag)
            : null;
    }

    /**
     * @param PersistentListInterface<mixed> $tag
     *
     * @return PersistentListInterface<mixed>
     */
    private static function unionTag(PersistentListInterface $tag, AnalyzerInterface $analyzer, ?string $file): PersistentListInterface
    {
        $members = $tag->toArray();
        $changed = false;
        foreach ($members as $i => $member) {
            $canonical = self::tag($member, $analyzer, $file);
            if ($canonical !== $member) {
                $members[$i] = $canonical;
                $changed = true;
            }
        }

        if (!$changed) {
            return $tag;
        }

        return Phel::list($members)
            ->withMeta($tag->getMeta())
            ->copyLocationFrom($tag);
    }

    /**
     * @param PersistentVectorInterface<mixed> $tag
     *
     * @return PersistentVectorInterface<mixed>
     */
    private static function intersectionTag(PersistentVectorInterface $tag, AnalyzerInterface $analyzer, ?string $file): PersistentVectorInterface
    {
        $result = $tag;
        for ($i = 0, $n = count($tag); $i < $n; ++$i) {
            $member = $tag->get($i);
            $canonical = self::tag($member, $analyzer, $file);
            if ($canonical !== $member) {
                $result = $result->update($i, $canonical);
            }
        }

        return $result === $tag
            ? $tag
            : $result->withMeta($tag->getMeta())->copyLocationFrom($tag);
    }

    private static function mayNameOwnClass(string $type): bool
    {
        return $type !== ''
            && !str_contains($type, '\\')
            && !str_contains($type, '.')
            && !in_array($type, TypeTagGuard::PHP_TYPES, true)
            && !isset(TagResolver::TYPE_ALIASES[$type]);
    }

    /**
     * Whether the file declares a type with this name, further down or in the
     * form with the tag: `(defstruct Attribute [^?Attribute parent])`.
     */
    private static function declaresType(string $file, string $type): bool
    {
        $source = is_file($file) ? (string) file_get_contents($file) : '';
        $code = preg_replace('/(\\\\.)|"(?:[^"\\\\]|\\\\.)*+"|;[^\n]*/s', '$1', $source) ?? $source;

        return preg_match(
            '/\((?:def(?:struct|record|type|exception|enum|protocol)|definterface)\*?\s+(?:\^\S+\s+)*' . preg_quote($type, '/') . '[\s\[)]/',
            $code,
        ) === 1;
    }

    /**
     * A namespace loaded from the compiled-code cache declares its classes
     * without the analyser seeing them, so a name of `$tag` whose class is
     * already loaded counts as declared too. A name that is none of these and
     * names a PHP class is that class, as in `(DateTimeImmutable. "now")`.
     *
     * @return array<string, string>
     */
    private static function imports(AnalyzerInterface $analyzer, string $tag, ?string $file): array
    {
        $namespace = $analyzer->getNamespace();
        $munge = new Munge();
        $refers = $analyzer->getRefers($namespace);
        $ownClass = static fn(string $type): string => $munge->encodePhpNs($namespace) . '\\' . $munge->encode($type);
        $referredClass = static fn(string $type): ?string => isset($refers[$type])
            ? $munge->encodePhpNs($refers[$type]->getName()) . '\\' . $munge->encode($type)
            : null;

        $imports = [];
        foreach ($analyzer->getPhpClasses($namespace) as $type) {
            $imports[$type->getName()] = $ownClass($type->getName());
        }

        foreach (preg_split('/[|&]/', $tag) ?: [] as $part) {
            $type = ltrim(trim($part, " ()\t"), '?');
            if (!self::mayNameOwnClass($type)) {
                continue;
            }

            if (isset($imports[$type])) {
                continue;
            }

            $class = array_find([$ownClass($type), $referredClass($type)], static fn(?string $it): bool => $it !== null && PhpClassLike::exists($it));
            if ($class === null && $file !== null && PhpClassLike::exists($type)) {
                // The class of a type further down does not exist yet.
                $class = self::declaresType($file, $type) ? $ownClass($type) : $type;
            }

            if ($class !== null) {
                $imports[$type] = $class;
            }
        }

        foreach ($analyzer->getUseAliases($namespace) as $alias => $fullName) {
            $imports[$alias] = $fullName->getName();
        }

        return $imports;
    }
}
