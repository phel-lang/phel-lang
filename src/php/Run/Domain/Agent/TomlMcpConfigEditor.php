<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function array_slice;
use function array_splice;
use function count;
use function implode;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_count;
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

    public function read(string $contents): ?McpServerEntry
    {
        $layout = $this->layout($this->lines($contents));
        if ($layout['own'] === null) {
            return null;
        }

        $lines = $this->lines($contents);
        $command = $this->findKey($lines, $layout['own'], 'command');
        $args = $this->findKey($lines, $layout['own'], 'args');

        return new McpServerEntry(
            $command === null ? '' : ($this->parseString($command['value']) ?? ''),
            $args === null ? [] : ($this->parseStringArray($args['value']) ?? []),
        );
    }

    public function withEntry(string $contents, McpServerEntry $entry): string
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

        if ($this->read($contents)?->equals($entry) === true) {
            return $contents;
        }

        $block = $layout['own'];
        if (!str_ends_with($lines[$block['header']], "\n")) {
            // A header on the last line, with no line break to insert after.
            array_splice($lines, $block['header'], 1, [$lines[$block['header']] . $eol]);
        }

        $command = $this->findKey($lines, $block, 'command');
        $args = $this->findKey($lines, $block, 'args');
        [$commandLine, $argsLine] = $this->entryLines($entry, $eol);

        // Apply from the bottom up so earlier offsets stay valid. When both
        // keys are missing they go right under the header: inserting `args`
        // first and `command` second leaves `command` on top.
        $edits = [
            $args === null ? [$block['header'] + 1, 0, $argsLine] : [$args['first'], $args['last'] - $args['first'] + 1, $argsLine],
            $command === null ? [$block['header'] + 1, 0, $commandLine] : [$command['first'], $command['last'] - $command['first'] + 1, $commandLine],
        ];
        if ($edits[1][0] > $edits[0][0]) {
            $edits = [$edits[1], $edits[0]];
        }

        foreach ($edits as [$offset, $length, $line]) {
            array_splice($lines, $offset, $length, [$line]);
        }

        return implode('', $lines);
    }

    public function withoutEntry(string $contents, bool $dropEmptyContainer): string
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

    public function hasContainer(string $contents): bool
    {
        // `[mcp_servers.phel]` defines `mcp_servers` itself; there is no map
        // for an install to add or an uninstall to drop.
        return true;
    }

    public function isEmpty(string $contents): bool
    {
        return trim($contents) === '';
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
            if ($inString !== null) {
                if (substr_count($line, $inString) % 2 === 1) {
                    $inString = null;
                }

                if ($current !== null) {
                    $current['last'] = $i;
                }

                continue;
            }

            if ($openBrackets > 0) {
                $openBrackets += $this->bracketBalance($line);
                if ($current !== null) {
                    $current['last'] = $i;
                }

                continue;
            }

            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (preg_match('/^\s*(\[\[?)\s*(.+?)\s*\]\]?\s*(?:#.*)?$/', rtrim($line, "\r\n"), $match) === 1 && !str_contains($match[2], '=')) {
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

                $current = $tableIsOurs ? ['header' => $i, 'last' => $i, 'own' => $table === self::TABLE] : null;

                continue;
            }

            if ($current !== null) {
                $current['last'] = $i;
            }

            if (preg_match('/^\s*([^=]+?)\s*=(.*)$/', rtrim($line, "\r\n"), $match) === 1) {
                $full = [...$table, ...$this->keyPath($match[1])];
                if (!$tableIsOurs && $this->startsWith($full, self::TABLE)) {
                    throw $this->unsupported('it defines the phel server with an inline table or dotted keys');
                }

                if ($full === ['mcp_servers'] && preg_match('/\bphel\b/', $match[2]) === 1) {
                    throw $this->unsupported('it defines the phel server inside an inline mcp_servers table');
                }

                $inString = $this->openMultilineString($match[2]);
                $openBrackets = $inString === null ? $this->bracketBalance($match[2]) : 0;
            }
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
     * @return array{first: int, last: int, value: string}|null
     */
    private function findKey(array $lines, array $block, string $key): ?array
    {
        for ($i = $block['header'] + 1; $i <= $block['last']; ++$i) {
            if (preg_match('/^\s*([^=#\[]+?)\s*=(.*)$/s', $lines[$i], $match) !== 1) {
                continue;
            }

            $quotes = $this->openMultilineString($match[2]);
            if ($quotes !== null) {
                if ($this->keyPath($match[1]) === [$key]) {
                    throw $this->unsupported(sprintf('its phel server has a multi-line string for %s', $key));
                }

                // Skip the rest of another key's multi-line string.
                while ($i < $block['last'] && substr_count($lines[$i + 1], $quotes) % 2 === 0) {
                    ++$i;
                }

                ++$i;
                continue;
            }

            if ($this->keyPath($match[1]) !== [$key]) {
                continue;
            }

            $value = $match[2];
            $last = $i;
            $balance = $this->bracketBalance($value);
            while ($balance > 0 && $last < $block['last']) {
                ++$last;
                $value .= $lines[$last];
                $balance += $this->bracketBalance($lines[$last]);
            }

            return ['first' => $i, 'last' => $last, 'value' => $value];
        }

        return null;
    }

    /**
     * The quotes of a `"""` or `'''` string that $value opens and does not
     * close on the same line, or null.
     */
    private function openMultilineString(string $value): ?string
    {
        $value = ltrim($value);
        foreach (['"""', "'''"] as $quotes) {
            if (str_starts_with($value, $quotes) && substr_count($value, $quotes) === 1) {
                return $quotes;
            }
        }

        return null;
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
        $raw = trim($raw);
        if (preg_match('/^\[(.*)\]\s*(?:#[^\n]*)?$/s', $raw, $match) !== 1) {
            return null;
        }

        $inner = preg_replace('/#[^\n"\']*$/m', '', $match[1]) ?? '';
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'/', $inner, $strings);

        $values = [];
        foreach ($strings[0] as $string) {
            $value = $this->parseString($string);
            if ($value === null) {
                return null;
            }

            $values[] = $value;
        }

        return $values;
    }

    private function withoutComment(string $value): string
    {
        return preg_match('/^\s*("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')/', $value, $match) === 1 ? $match[1] : $value;
    }

    /**
     * Open minus closed `[`, ignoring brackets inside strings and comments.
     */
    private function bracketBalance(string $text): int
    {
        $text = preg_replace('/"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'/', '""', $text) ?? $text;
        $text = preg_replace('/#.*$/m', '', $text) ?? $text;

        return substr_count($text, '[') - substr_count($text, ']');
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

    private function unsupported(string $reason): UnsupportedMcpConfigException
    {
        return new UnsupportedMcpConfigException(sprintf('%s; edit that entry by hand', $reason));
    }
}
