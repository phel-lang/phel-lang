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
use function strpos;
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
     */
    public function mayUse(string $namespace, string $name, array $knownPlaces): bool
    {
        $isReachable = $namespace === '' ? !$this->hasAliases : in_array($namespace, $this->namespaces, true);

        return $isReachable && $this->mentions($name, $this->hasAliases ? $knownPlaces : []);
    }

    /**
     * @param array<string, true> $knownPlaces
     */
    private function mentions(string $name, array $knownPlaces): bool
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

            foreach ($this->columnsOf($name, $line) as $column) {
                if (!isset($knownPlaces[($i + 1) . ':' . $column])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * `total` in `total`, `calc/total`, `'total` and `#'total`, but not in
     * `subtotal`, `total-of` or `:total`.
     *
     * @return list<int> counted from 1
     */
    private function columnsOf(string $name, string $line): array
    {
        $columns = [];
        preg_match_all('/[^\s()\[\]{}"`,@;~^]+/', $line, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word, $offset]) {
            $symbol = ltrim($word, "#'");
            $slash = strpos($symbol, '/');
            $isQualified = $slash !== false && $symbol[0] !== ':' && substr($symbol, $slash + 1) === $name;
            if ($symbol === $name || $isQualified) {
                $columns[] = 1 + mb_strlen(substr($line, 0, $offset + strlen($word) - strlen($name)));
            }
        }

        return $columns;
    }
}
