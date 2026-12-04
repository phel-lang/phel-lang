<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Shared\Printer\Printer;

use function is_string;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

/**
 * Turns a def's `:arglists` metadata into displayable signatures.
 *
 * `DefArglistBuilder` stores a list of parameter vectors, one per arity, as
 * Clojure does: `([f & colls])` or `([] [a] [a b & more])`. Printed, that is
 * the string shape {@see self::parse()} reads.
 *
 * @internal
 */
final readonly class ArglistSignatureParser
{
    /**
     * @return list<string>
     */
    public static function fromMeta(mixed $arglists, string $name): array
    {
        if ($arglists instanceof PersistentListInterface || $arglists instanceof PersistentVectorInterface) {
            return self::parse(Printer::readable()->print($arglists), $name);
        }

        return is_string($arglists) ? self::parse($arglists, $name) : [];
    }

    /**
     * @return list<string>
     */
    public static function parse(string $arglists, string $name): array
    {
        $trimmed = trim($arglists);
        if ($trimmed === '') {
            return [];
        }

        $vectors = str_starts_with($trimmed, '(')
            ? self::splitVectors(trim(substr($trimmed, 1, -1)))
            : [$trimmed];

        $signatures = [];
        foreach ($vectors as $vector) {
            // Exactly one bracket off each end. `trim($vector, '[]')` would eat
            // the brackets of a destructuring parameter too, turning
            // `[[a b] [c d]]` into `a b] [c d`.
            $params = trim(substr(trim($vector), 1, -1));

            $signatures[] = $params === ''
                ? sprintf('(%s)', $name)
                : sprintf('(%s %s)', $name, $params);
        }

        return $signatures;
    }

    /**
     * Splits `[] [a] [[a b] c]` into its top-level vectors.
     *
     * Bracket depth rather than a split on `] [`, because a destructuring
     * parameter nests: `[[a b] c]` is one arity, not two.
     *
     * @return list<string>
     */
    private static function splitVectors(string $input): array
    {
        $vectors = [];
        $depth = 0;
        $start = 0;
        $inString = false;

        for ($i = 0, $length = strlen($input); $i < $length; ++$i) {
            $char = $input[$i];

            if ($inString) {
                if ($char === '\\') {
                    ++$i;
                } elseif ($char === '"') {
                    $inString = false;
                }

                continue;
            }

            if ($char === '"') {
                $inString = true;
                continue;
            }

            if ($char === '[') {
                if ($depth === 0) {
                    $start = $i;
                }

                ++$depth;
                continue;
            }

            if ($char === ']') {
                --$depth;
                if ($depth === 0) {
                    $vectors[] = substr($input, $start, $i - $start + 1);
                }
            }
        }

        // An unbalanced string means the metadata is not the shape this parser
        // knows. Reporting nothing lets the caller keep its existing fallback
        // rather than publishing a mangled signature.
        return !$inString && $depth === 0 && $vectors !== [] ? $vectors : [];
    }
}
