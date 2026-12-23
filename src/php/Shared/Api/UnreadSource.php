<?php

declare(strict_types=1);

namespace Phel\Shared\Api;

use function in_array;
use function ltrim;
use function mb_strlen;
use function preg_match_all;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strlen;

use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * A file that nobody can vouch for, because one of its forms is broken: what
 * looks like a string can be code and the other way round.
 */
final readonly class UnreadSource
{
    /**
     * @param string       $text       the whole file, since a missing quote is in front of the form that cannot be read
     * @param Location     $brokenForm the form to repair; it is in another file when that one has the `ns` form for this text
     * @param list<string> $namespaces all that the text can use, with dots
     * @param bool         $hasAliases false when the `ns` form is broken, so that nobody knows what a name in the text stands for
     */
    public function __construct(
        public string $uri,
        public string $text,
        public Location $brokenForm,
        public array $namespaces,
        public bool $hasAliases = true,
    ) {}

    /**
     * Whether the text can hold a use of the name that the index does not know.
     *
     * @param string              $namespace   with dots, empty when the `ns` form of its file cannot be read either
     * @param array<string, true> $knownPlaces `line:column` of each use of such a name that the index has for this file
     * @param bool                $isType      whether the name is one of a PHP class, too
     */
    public function mayUse(string $namespace, string $name, array $knownPlaces, bool $isType = false): bool
    {
        $isReachable = $namespace === '' ? !$this->hasAliases : in_array($namespace, $this->namespaces, true);

        return $isReachable && $this->mentions($name, $this->hasAliases ? $knownPlaces : [], $isType);
    }

    /**
     * @param array<string, true> $knownPlaces
     */
    private function mentions(string $name, array $knownPlaces, bool $isType): bool
    {
        if (!str_contains($this->text, $name)) {
            return false;
        }

        $lines = preg_split('/\r?\n|\r/', $this->text);
        foreach ($lines === false ? [] : $lines as $i => $line) {
            // Such a line is a comment or part of a string.
            if (str_starts_with(ltrim($line), ';')) {
                continue;
            }

            foreach ($this->columnsOf($name, $line, $isType) as $column) {
                if (!isset($knownPlaces[($i + 1) . ':' . $column])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `total` in `total`, `calc/total`, `'total` and `#'total`, but not in
     * `subtotal`, `total-of` or `:total`. A type is also named in `(Suit. 1)`,
     * `Suit/hearts`, `^?Suit` and `app.cards.Suit`.
     *
     * @return list<int> counted from 1
     */
    private function columnsOf(string $name, string $line, bool $isType): array
    {
        $columns = [];
        preg_match_all('/[^\s()\[\]{}"`,@;~^]+/', $line, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word, $offset]) {
            $symbol = ltrim($word, "#'");
            if (str_starts_with($symbol, ':')) {
                continue;
            }

            $offset += strlen($word) - strlen($symbol);
            foreach ($isType ? $this->typesIn($symbol) : $this->nameIn($symbol) as $start => $part) {
                if ($part === $name) {
                    $columns[] = 1 + mb_strlen(substr($line, 0, $offset + $start));
                }
            }
        }

        return $columns;
    }

    /**
     * @return array<int, string> `total` of `calc/total`, by its offset
     */
    private function nameIn(string $symbol): array
    {
        $slash = strpos($symbol, '/');

        return $slash === false ? [$symbol] : [$slash + 1 => substr($symbol, $slash + 1)];
    }

    /**
     * @return array<int, string> each part that can name a type, by its offset
     */
    private function typesIn(string $symbol): array
    {
        $parts = [];
        preg_match_all('~[^/.\\\\?]+\??~', $symbol, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$part, $offset]) {
            $parts[$offset] = $part;
        }

        return $parts;
    }
}
