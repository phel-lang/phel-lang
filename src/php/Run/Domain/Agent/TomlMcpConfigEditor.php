<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function array_slice;
use function array_splice;
use function count;
use function implode;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_match_all;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Edits the `[mcp_servers.phel]` table in a Codex `.codex/config.toml` line by
 * line, with no TOML library: Phel has no parser and adds no dependency.
 *
 * It appends the table when the file has none, rewrites only its `command`
 * and `args` lines when it exists, and keeps every other line as written.
 * A `phel` server defined any other way (an inline table, dotted keys, an
 * array of tables) is refused with a message naming the manual step, since
 * editing it without a parser could break the file.
 *
 * @internal
 */
final readonly class TomlMcpConfigEditor implements McpConfigEditorInterface
{
    private const array TABLE = ['mcp_servers', 'phel'];

    private const string HEADER = '[mcp_servers.phel]';

    /** Keys only a streamable HTTP server takes; a stdio entry drops them. */
    private const array REMOTE_KEYS = ['url', 'bearer_token_env_var', 'http_headers', 'env_http_headers'];

    /** A bare, basic or literal key, or several joined by dots. */
    private const string KEY_PATH = '(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[A-Za-z0-9_-]+)(?:\s*\.\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[A-Za-z0-9_-]+))*';

    private const string BOM = "\xEF\xBB\xBF";

    // A UTF-8 byte order mark is set aside before scanning, or the first
    // line would not read as a header or key, and written back as it was.

    public function read(string $contents): ?McpServerEntry
    {
        return $this->readText($this->withoutBom($contents)[1]);
    }

    public function withEntry(string $contents, McpServerEntry $entry): string
    {
        [$bom, $text] = $this->withoutBom($contents);

        return $bom . $this->withEntryText($text, $entry);
    }

    public function withoutEntry(string $contents, bool $dropEmptyContainer): string
    {
        [$bom, $text] = $this->withoutBom($contents);

        return $bom . $this->withoutEntryText($text);
    }

    public function hasContainer(string $contents): bool
    {
        // `[mcp_servers.phel]` defines `mcp_servers` itself; there is no map
        // for an install to add or an uninstall to drop.
        return true;
    }

    public function isEmpty(string $contents): bool
    {
        return trim($this->withoutBom($contents)[1]) === '';
    }

    /**
     * @return array{0: string, 1: string} the byte order mark, or '', and the rest
     */
    private function withoutBom(string $contents): array
    {
        return str_starts_with($contents, self::BOM)
            ? [self::BOM, substr($contents, strlen(self::BOM))]
            : ['', $contents];
    }

    private function readText(string $contents): ?McpServerEntry
    {
        $layout = $this->layout($this->lines($contents));
        if ($layout['own'] === null) {
            return null;
        }

        $lines = $this->lines($contents);
        if ($this->remoteAssignments($lines, $layout['own']) !== []) {
            // A remote server reads as no command, so it compares as
            // outdated and an install rewrites it.
            return new McpServerEntry('', []);
        }

        $command = $this->findKey($lines, $layout['own'], 'command');
        $args = $this->findKey($lines, $layout['own'], 'args');

        return new McpServerEntry(
            $command === null ? '' : ($this->parseString($command['value']) ?? ''),
            $args === null ? [] : ($this->parseStringArray($args['value']) ?? []),
        );
    }

    private function withEntryText(string $contents, McpServerEntry $entry): string
    {
        $lines = $this->lines($contents);
        $layout = $this->layout($lines);
        $eol = $this->eol($contents);

        if ($layout['own'] === null) {
            $prefix = $contents;
            if ($prefix !== '' && !str_ends_with($prefix, "\n")) {
                $prefix .= $eol;
            }

            if (trim($prefix) !== '') {
                $prefix .= $eol;
            }

            return $prefix . self::HEADER . $eol . implode('', $this->entryLines($entry, $eol));
        }

        if ($this->readText($contents)?->equals($entry) === true) {
            return $contents;
        }

        $block = $layout['own'];
        if (!str_ends_with($lines[$block['header']], "\n")) {
            // A header on the last line, with no line break to insert after.
            array_splice($lines, $block['header'], 1, [$lines[$block['header']] . $eol]);
        }

        [$commandLine, $argsLine] = $this->entryLines($entry, $eol);
        $command = $this->findKey($lines, $block, 'command');
        $args = $this->findKey($lines, $block, 'args');

        // Replace the keys that exist and drop the ones that make the server
        // remote, bottom up so earlier offsets stay valid. None of this moves
        // the header.
        $edits = [];
        if ($command !== null) {
            $edits[] = [$command['first'], $command['last'] - $command['first'] + 1, [$commandLine]];
        }

        if ($args !== null) {
            $edits[] = [$args['first'], $args['last'] - $args['first'] + 1, [$argsLine]];
        }

        foreach ($this->remoteAssignments($lines, $block) as $found) {
            $edits[] = [$found['first'], $found['last'] - $found['first'] + 1, []];
        }

        usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $replacement]) {
            array_splice($lines, $offset, $length, $replacement);
        }

        // Missing keys go right under the header: `args` first, then
        // `command` above it.
        if ($args === null) {
            array_splice($lines, $block['header'] + 1, 0, [$argsLine]);
        }

        if ($command === null) {
            array_splice($lines, $block['header'] + 1, 0, [$commandLine]);
        }

        return implode('', $lines);
    }

    private function withoutEntryText(string $contents): string
    {
        $lines = $this->lines($contents);
        $layout = $this->layout($lines);
        if ($layout['own'] === null) {
            return $contents;
        }

        $blocks = [$layout['own'], ...$layout['subtables']];
        usort($blocks, static fn(array $a, array $b): int => $b['header'] <=> $a['header']);

        foreach ($blocks as $block) {
            $first = $block['header'];
            $last = $block['last'];
            $atEnd = $this->isBlank(array_slice($lines, $last + 1));

            if ($atEnd) {
                // Undo the blank line the append put in front of the table.
                if ($first > 0 && trim($lines[$first - 1]) === '') {
                    --$first;
                }

                $last = count($lines) - 1;
            } elseif (isset($lines[$last + 1]) && trim($lines[$last + 1]) === '') {
                ++$last;
            }

            array_splice($lines, $first, $last - $first + 1);
        }

        return implode('', $lines);
    }

    /**
     * @return list<string> each line with its line ending
     */
    private function lines(string $contents): array
    {
        if ($contents === '') {
            return [];
        }

        preg_match_all('/[^\n]*\n|[^\n]+$/', $contents, $matches);

        return $matches[0];
    }

    private function eol(string $contents): string
    {
        return preg_match('/\r\n/', $contents) === 1 ? "\r\n" : "\n";
    }

    /**
     * @return array{0: string, 1: string} the command line, then the args line
     */
    private function entryLines(McpServerEntry $entry, string $eol): array
    {
        $args = [];
        foreach ($entry->args as $arg) {
            $args[] = $this->encodeString($arg);
        }

        return [
            'command = ' . $this->encodeString($entry->command) . $eol,
            'args = [' . implode(', ', $args) . ']' . $eol,
        ];
    }

    /**
     * Where the `phel` table and its subtables sit, refusing any other form of
     * a `phel` server.
     *
     * @param list<string> $lines
     *
     * @return array{own: array{header: int, last: int}|null, subtables: list<array{header: int, last: int}>}
     */
    private function layout(array $lines): array
    {
        $own = null;
        $subtables = [];
        $current = null;
        $table = [];
        $tableIsOurs = false;
        $inString = null;
        $openBrackets = 0;

        foreach ($lines as $i => $line) {
            if ($inString !== null || $openBrackets > 0) {
                // The rest of a value that spans lines.
                [$balance, $inString] = $this->scanValue($line, $inString);
                $openBrackets += $balance;
                if ($current !== null) {
                    $current['last'] = $i;
                }

                continue;
            }

            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            // No key starts with `[`, so outside a value such a line is always
            // a table header.
            if (str_starts_with($trimmed, '[')) {
                if (preg_match('/^\s*(\[\[?)\s*(' . self::KEY_PATH . ')\s*(\]\]?)\s*(?:#.*)?$/', rtrim($line, "\r\n"), $match) !== 1 || strlen($match[1]) !== strlen($match[3])) {
                    throw $this->unsupported(sprintf('it has a table header it cannot read on line %d', $i + 1));
                }

                $this->closeBlock($current, $own, $subtables);
                $table = $this->keyPath($match[2]);
                $isArray = $match[1] === '[[';
                $tableIsOurs = $this->startsWith($table, self::TABLE);

                if ($tableIsOurs && $isArray) {
                    throw $this->unsupported('it defines the phel server as an array of tables');
                }

                if ($table === self::TABLE && $own !== null) {
                    throw $this->unsupported('it has the [mcp_servers.phel] table twice');
                }

                if (in_array($table, $this->remoteTables(), true)) {
                    throw $this->unsupported('its phel server has a table only a remote server takes');
                }

                $current = $tableIsOurs ? ['header' => $i, 'last' => $i, 'own' => $table === self::TABLE] : null;

                continue;
            }

            if ($current !== null) {
                $current['last'] = $i;
            }

            if (preg_match('/^\s*(' . self::KEY_PATH . ')\s*=(.*)$/', rtrim($line, "\r\n"), $match) === 1) {
                $full = [...$table, ...$this->keyPath($match[1])];
                if (!$tableIsOurs && $this->startsWith($full, self::TABLE)) {
                    throw $this->unsupported('it defines the phel server with an inline table or dotted keys');
                }

                if ($full === ['mcp_servers']) {
                    // A [mcp_servers.phel] header cannot extend an inline table.
                    throw $this->unsupported('it defines mcp_servers as an inline table');
                }

                [$openBrackets, $inString] = $this->scanValue($match[2]);
            }
        }

        if ($inString !== null || $openBrackets > 0) {
            throw $this->unsupported('it has an unclosed array or multi-line string');
        }

        $this->closeBlock($current, $own, $subtables);

        if ($own === null && $subtables !== []) {
            throw $this->unsupported('it has a [mcp_servers.phel.*] table without [mcp_servers.phel]');
        }

        return ['own' => $own, 'subtables' => $subtables];
    }

    /**
     * @param array{header: int, last: int, own: bool}|null $current
     * @param array{header: int, last: int}|null            $own
     * @param list<array{header: int, last: int}>           $subtables
     */
    private function closeBlock(?array $current, ?array &$own, array &$subtables): void
    {
        if ($current === null) {
            return;
        }

        $block = ['header' => $current['header'], 'last' => $current['last']];
        if ($current['own']) {
            $own = $block;
        } else {
            $subtables[] = $block;
        }
    }

    /**
     * The `$key = ...` assignment directly in the block, a multi-line array
     * included.
     *
     * @param list<string>                  $lines
     * @param array{header: int, last: int} $block
     *
     * @return array{path: list<string>, first: int, last: int, value: string, multilineString: bool}|null
     */
    private function findKey(array $lines, array $block, string $key): ?array
    {
        foreach ($this->assignments($lines, $block) as $assignment) {
            if ($assignment['path'] !== [$key]) {
                continue;
            }

            if ($assignment['multilineString']) {
                throw $this->unsupported(sprintf('its phel server has a multi-line string for %s', $key));
            }

            return $assignment;
        }

        return null;
    }

    /**
     * The assignments whose first key segment is a remote-only key, dotted
     * ones (`http_headers.X = ...`) included.
     *
     * @param list<string>                  $lines
     * @param array{header: int, last: int} $block
     *
     * @return list<array{first: int, last: int}>
     */
    private function remoteAssignments(array $lines, array $block): array
    {
        $found = [];
        foreach ($this->assignments($lines, $block) as $assignment) {
            if (in_array($assignment['path'][0] ?? '', self::REMOTE_KEYS, true)) {
                $found[] = ['first' => $assignment['first'], 'last' => $assignment['last']];
            }
        }

        return $found;
    }

    /**
     * Every `key = value` directly in the block, with the lines its value
     * spans. The key pattern is the one layout() uses.
     *
     * @param list<string>                  $lines
     * @param array{header: int, last: int} $block
     *
     * @return list<array{path: list<string>, first: int, last: int, value: string, multilineString: bool}>
     */
    private function assignments(array $lines, array $block): array
    {
        $assignments = [];
        for ($i = $block['header'] + 1; $i <= $block['last']; ++$i) {
            if (preg_match('/^\s*(' . self::KEY_PATH . ')\s*=(.*)$/s', $lines[$i], $match) !== 1) {
                continue;
            }

            $value = $match[2];
            $first = $i;
            [$balance, $inString] = $this->scanValue($value);
            $multilineString = $inString !== null;

            // Take in the rest of a value that spans lines.
            while (($balance > 0 || $inString !== null) && $i < $block['last']) {
                ++$i;
                $value .= $lines[$i];
                [$more, $inString] = $this->scanValue($lines[$i], $inString);
                $balance += $more;
            }

            $assignments[] = ['path' => $this->keyPath($match[1]), 'first' => $first, 'last' => $i, 'value' => $value, 'multilineString' => $multilineString];
        }

        return $assignments;
    }

    /**
     * `mcp_servers . "phel"` => ['mcp_servers', 'phel'].
     *
     * @return list<string>
     */
    private function keyPath(string $key): array
    {
        preg_match_all('/\s*("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|[^.\s]+)\s*(?:\.|$)/', $key, $matches);

        $parts = [];
        foreach ($matches[1] as $part) {
            $parts[] = $this->parseString($part) ?? $part;
        }

        return $parts;
    }

    /**
     * @param list<string> $path
     * @param list<string> $prefix
     */
    private function startsWith(array $path, array $prefix): bool
    {
        return array_slice($path, 0, count($prefix)) === $prefix;
    }

    /**
     * A TOML basic or literal string, or null when $raw is something else.
     */
    private function parseString(string $raw): ?string
    {
        $raw = trim($this->withoutComment($raw));
        if (strlen($raw) >= 2 && $raw[0] === "'" && str_ends_with($raw, "'")) {
            return substr($raw, 1, -1);
        }

        if (strlen($raw) >= 2 && $raw[0] === '"' && str_ends_with($raw, '"')) {
            $decoded = json_decode($raw);

            return is_string($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private function parseStringArray(string $raw): ?array
    {
        // A token walk, so a `]` in a comment or string cannot end the array
        // and anything but a one-line string makes it unreadable (null).
        $raw = ltrim($raw);
        if (!str_starts_with($raw, '[')) {
            return null;
        }

        $values = [];
        $expectValue = true;
        $length = strlen($raw);
        for ($i = 1; $i < $length;) {
            $char = $raw[$i];
            if (in_array($char, [' ', "\t", "\r", "\n"], true)) {
                ++$i;
            } elseif ($char === '#') {
                $newline = strpos($raw, "\n", $i);
                if ($newline === false) {
                    return null;
                }

                $i = $newline + 1;
            } elseif ($char === ']') {
                return preg_match('/^[ \t]*(?:#[^\n]*)?\s*$/', substr($raw, $i + 1)) === 1 ? $values : null;
            } elseif ($char === ',') {
                if ($expectValue) {
                    return null;
                }

                $expectValue = true;
                ++$i;
            } elseif (($char === '"' || $char === "'") && $expectValue && substr($raw, $i, 3) !== str_repeat($char, 3)) {
                $end = $this->closingQuotes($raw, $i + 1, $char);
                $value = $end === null ? null : $this->parseString(substr($raw, $i, $end - $i));
                if ($end === null || $value === null) {
                    return null;
                }

                $values[] = $value;
                $expectValue = false;
                $i = $end;
            } else {
                return null;
            }
        }

        return null;
    }

    private function withoutComment(string $value): string
    {
        return preg_match('/^\s*("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')/', $value, $match) === 1 ? $match[1] : $value;
    }

    /**
     * Open minus closed `[` and `{` in $text, skipping strings and comments, and the
     * quotes of a `"""` or `'''` string still open at its end. $inString
     * continues a multi-line string an earlier line opened.
     *
     * @return array{0: int, 1: string|null}
     */
    private function scanValue(string $text, ?string $inString = null): array
    {
        $balance = 0;
        $length = strlen($text);
        $i = 0;

        while ($i < $length) {
            if ($inString !== null) {
                $close = $this->closingQuotes($text, $i, $inString);
                if ($close === null) {
                    return [$balance, $inString];
                }

                $i = $close;
                $inString = null;
                continue;
            }

            $char = $text[$i];
            $three = substr($text, $i, 3);
            if ($char === '#') {
                break;
            }

            if ($three === '"""' || $three === "'''") {
                $inString = $three;
                $i += 3;
            } elseif ($char === '"' || $char === "'") {
                $i = $this->closingQuotes($text, $i + 1, $char) ?? $length;
            } else {
                if ($char === '[' || $char === '{') {
                    ++$balance;
                } elseif ($char === ']' || $char === '}') {
                    --$balance;
                }

                ++$i;
            }
        }

        return [$balance, $inString];
    }

    /**
     * The offset just past the $quotes that close a string, from $i on, or
     * null when they are not in $text. Basic strings (`"`) take escapes.
     */
    private function closingQuotes(string $text, int $i, string $quotes): ?int
    {
        $length = strlen($text);
        $size = strlen($quotes);
        for (; $i < $length; ++$i) {
            if ($quotes[0] === '"' && $text[$i] === '\\') {
                ++$i;
                continue;
            }

            if (substr($text, $i, $size) === $quotes) {
                $end = $i + $size;
                // `""""` ends a multi-line string with a quote in it.
                while ($size === 3 && $end < $length && $end - $i < 5 && $text[$end] === $quotes[0]) {
                    ++$end;
                }

                return $end;
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines
     */
    private function isBlank(array $lines): bool
    {
        return trim(implode('', $lines)) === '';
    }

    private function encodeString(string $value): string
    {
        // A JSON string is a valid TOML basic string.
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<list<string>>
     */
    private function remoteTables(): array
    {
        return [[...self::TABLE, 'http_headers'], [...self::TABLE, 'env_http_headers']];
    }

    private function unsupported(string $reason): UnsupportedMcpConfigException
    {
        return new UnsupportedMcpConfigException(sprintf('%s; edit that entry by hand', $reason));
    }
}
