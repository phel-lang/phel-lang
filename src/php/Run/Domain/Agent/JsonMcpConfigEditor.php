<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use JsonException;
use stdClass;

use function array_is_list;
use function count;
use function get_object_vars;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_repeat;
use function strlen;
use function strrpos;
use function substr;
use function substr_replace;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Edits `mcpServers.phel` in a `.mcp.json` (Claude Code) or `.cursor/mcp.json`
 * (Cursor) without re-encoding the file: `json_decode` validates it and reads
 * values, a small scanner finds byte offsets, and only the `phel` member's
 * bytes change. Key order, whitespace and every other server stay as written,
 * and removing an entry this class added restores the original bytes.
 *
 * @internal
 */
final readonly class JsonMcpConfigEditor implements McpConfigEditorInterface
{
    private const string CONTAINER = 'mcpServers';

    private const string DEFAULT_INDENT = '  ';

    private const string WHITESPACE = " \t\r\n";

    /**
     * @param string|null $type the `type` the tool wants on a stdio entry:
     *                          Claude Code reads an entry without one as
     *                          stdio, Cursor documents it as required
     */
    public function __construct(
        private ?string $type = null,
    ) {}

    public function read(string $contents): ?McpServerEntry
    {
        if (trim($contents) === '') {
            return null;
        }

        $servers = $this->decode($contents)->{self::CONTAINER} ?? null;
        if (!$servers instanceof stdClass || !property_exists($servers, McpServerEntry::NAME)) {
            return null;
        }

        return $this->entryOf($servers->{McpServerEntry::NAME});
    }

    public function withEntry(string $contents, McpServerEntry $entry): string
    {
        if (trim($contents) === '') {
            return $this->renderObject(
                [self::CONTAINER => [McpServerEntry::NAME => $this->entryValue($entry)]],
                '',
                self::DEFAULT_INDENT,
            ) . "\n";
        }

        $document = $this->decode($contents);
        $unit = $this->indentUnit($contents);
        $root = $this->rootOffset($contents);
        $rootMembers = $this->members($contents, $root);
        $container = $this->find($rootMembers, self::CONTAINER);

        if ($container === null) {
            $value = [McpServerEntry::NAME => $this->entryValue($entry)];

            return $this->insertMember($contents, $root, $rootMembers, self::CONTAINER, $value, 1, $unit);
        }

        $servers = $document->{self::CONTAINER};
        $serverMembers = $this->members($contents, $container['valueStart']);
        $phel = $this->find($serverMembers, McpServerEntry::NAME);

        if ($phel === null) {
            return $this->insertMember(
                $contents,
                $container['valueStart'],
                $serverMembers,
                McpServerEntry::NAME,
                $this->entryValue($entry),
                2,
                $unit,
            );
        }

        $current = $servers instanceof stdClass ? $servers->{McpServerEntry::NAME} : null;
        if ($this->entryOf($current)->equals($entry)) {
            return $contents;
        }

        if (!$current instanceof stdClass) {
            $rendered = $this->isMultiline($contents, $container['valueStart'])
                ? $this->render($this->entryValue($entry), $this->lineIndent($contents, $phel['keyStart']), $unit)
                : $this->renderInline($this->entryValue($entry));

            return substr_replace($contents, $this->withEol($rendered, $contents), $phel['valueStart'], $phel['valueEnd'] - $phel['valueStart']);
        }

        return $this->updateEntry($contents, $current, $entry, $unit);
    }

    public function withoutEntry(string $contents, bool $dropEmptyContainer): string
    {
        if (!$this->read($contents) instanceof McpServerEntry) {
            return $contents;
        }

        $root = $this->rootOffset($contents);
        $container = $this->find($this->members($contents, $root), self::CONTAINER);
        if ($container === null) {
            return $contents;
        }

        $serverMembers = $this->members($contents, $container['valueStart']);
        $without = $this->removeMember($contents, $container['valueStart'], $serverMembers, McpServerEntry::NAME);

        if (!$dropEmptyContainer || count($serverMembers) > 1) {
            return $without;
        }

        return $this->removeMember($without, $root, $this->members($without, $root), self::CONTAINER);
    }

    public function hasContainer(string $contents): bool
    {
        return trim($contents) !== '' && property_exists($this->decode($contents), self::CONTAINER);
    }

    public function isEmpty(string $contents): bool
    {
        return trim($contents) === '' || get_object_vars($this->decode($contents)) === [];
    }

    /**
     * Rewrites only `command`, `args` and `type` in the existing `phel`
     * object, and drops what makes it a remote server, by byte offset: the
     * user's other keys (`env`, `cwd`, ...) keep their exact bytes.
     */
    private function updateEntry(string $contents, stdClass $current, McpServerEntry $entry, string $unit): string
    {
        $remove = ['url', 'headers'];
        if ($this->type === null && ($current->type ?? 'stdio') !== 'stdio') {
            $remove[] = 'type';
        }

        foreach ($remove as $key) {
            [$open, $members] = $this->phelObject($contents);
            $contents = $this->removeMember($contents, $open, $members, $key);
        }

        $wanted = $this->entryValue($entry);
        foreach ($wanted as $key => $value) {
            [$open, $members] = $this->phelObject($contents);
            $member = $this->find($members, $key);
            if ($member === null) {
                $contents = $this->insertMember($contents, $open, $members, $key, $value, 3, $unit);
                continue;
            }

            // Decoded without assoc, so an object such as {"0": "mcp"} never
            // equals the list it should be and gets rewritten.
            $existing = json_decode(substr($contents, $member['valueStart'], $member['valueEnd'] - $member['valueStart']));
            if ($existing !== $value) {
                $contents = substr_replace($contents, $this->renderInline($value), $member['valueStart'], $member['valueEnd'] - $member['valueStart']);
            }
        }

        return $contents;
    }

    /**
     * The offset of the `phel` object and its members.
     *
     * @return array{0: int, 1: list<array{key: string, keyStart: int, valueStart: int, valueEnd: int}>}
     */
    private function phelObject(string $contents): array
    {
        $container = $this->find($this->members($contents, $this->rootOffset($contents)), self::CONTAINER);
        $phel = $container === null ? null : $this->find($this->members($contents, $container['valueStart']), McpServerEntry::NAME);
        if ($phel === null) {
            throw new UnsupportedMcpConfigException('its phel server moved while it was edited');
        }

        return [$phel['valueStart'], $this->members($contents, $phel['valueStart'])];
    }

    private function decode(string $contents): stdClass
    {
        try {
            $decoded = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new UnsupportedMcpConfigException(sprintf('it is not valid JSON (%s)', $jsonException->getMessage()), 0, $jsonException);
        }

        if (!$decoded instanceof stdClass) {
            throw new UnsupportedMcpConfigException('its top level is not a JSON object');
        }

        $servers = $decoded->{self::CONTAINER} ?? null;
        if (property_exists($decoded, self::CONTAINER) && !$servers instanceof stdClass) {
            throw new UnsupportedMcpConfigException(sprintf('"%s" is not a JSON object', self::CONTAINER));
        }

        return $decoded;
    }

    private function entryOf(mixed $value): McpServerEntry
    {
        // A remote entry, or one of another type than the tool wants, reads
        // as no command, so it compares as outdated and an install rewrites it.
        if (
            !$value instanceof stdClass
            || property_exists($value, 'url')
            || property_exists($value, 'headers')
            // Claude Code reads a missing type as stdio; Cursor wants it written.
            || ($value->type ?? ($this->type === null ? 'stdio' : null)) !== ($this->type ?? 'stdio')
        ) {
            return new McpServerEntry('', []);
        }

        $command = $value->command ?? '';
        $args = $value->args ?? [];
        $stringArgs = [];
        if (is_array($args) && array_is_list($args)) {
            foreach ($args as $arg) {
                $stringArgs[] = is_string($arg) ? $arg : (string) json_encode($arg);
            }
        }

        return new McpServerEntry(is_string($command) ? $command : '', $stringArgs);
    }

    /**
     * @return array<string, list<string>|string>
     */
    private function entryValue(McpServerEntry $entry): array
    {
        $value = $this->type === null ? [] : ['type' => $this->type];

        return [...$value, 'command' => $entry->command, 'args' => $entry->args];
    }

    /**
     * @param list<array{key: string, keyStart: int, valueStart: int, valueEnd: int}> $members
     */
    private function insertMember(
        string $contents,
        int $open,
        array $members,
        string $key,
        mixed $value,
        int $depth,
        string $unit,
    ): string {
        $multiline = $this->isMultiline($contents, $open);

        if ($members === []) {
            $close = $this->closeOffset($contents, $open);
            $inner = $multiline
                ? "\n" . str_repeat($unit, $depth) . $this->renderMember($key, $value, str_repeat($unit, $depth), $unit)
                    . "\n" . str_repeat($unit, $depth - 1)
                : $this->renderInlineMember($key, $value);

            return substr_replace($contents, $this->withEol($inner, $contents), $open + 1, $close - $open - 1);
        }

        $last = $members[count($members) - 1];
        $indent = $this->lineIndent($contents, $last['keyStart']);
        $insertion = $multiline
            ? ",\n" . $indent . $this->renderMember($key, $value, $indent, $unit)
            : ', ' . $this->renderInlineMember($key, $value);

        return substr_replace($contents, $this->withEol($insertion, $contents), $last['valueEnd'], 0);
    }

    /**
     * $fragment with the line endings $contents uses. JSON strings escape
     * their own newlines, so every raw `\n` in a fragment is a line break.
     */
    private function withEol(string $fragment, string $contents): string
    {
        return str_contains($contents, "\r\n") ? str_replace("\n", "\r\n", $fragment) : $fragment;
    }

    /**
     * Removes the member so that undoing insertMember() gives the original
     * bytes back: the separator before a last member goes with it.
     *
     * @param list<array{key: string, keyStart: int, valueStart: int, valueEnd: int}> $members
     */
    private function removeMember(string $contents, int $open, array $members, string $key): string
    {
        foreach ($members as $i => $member) {
            if ($member['key'] !== $key) {
                continue;
            }

            if ($i > 0) {
                $from = $members[$i - 1]['valueEnd'];

                return substr_replace($contents, '', $from, $member['valueEnd'] - $from);
            }

            if (isset($members[1])) {
                return substr_replace($contents, '', $member['keyStart'], $members[1]['keyStart'] - $member['keyStart']);
            }

            $close = $this->closeOffset($contents, $open);

            return substr_replace($contents, '', $open + 1, $close - $open - 1);
        }

        return $contents;
    }

    /**
     * @param list<array{key: string, keyStart: int, valueStart: int, valueEnd: int}> $members
     *
     * @return array{key: string, keyStart: int, valueStart: int, valueEnd: int}|null
     */
    private function find(array $members, string $key): ?array
    {
        $found = null;
        foreach ($members as $member) {
            if ($member['key'] !== $key) {
                continue;
            }

            if ($found !== null) {
                throw new UnsupportedMcpConfigException(sprintf('it has the key "%s" twice', $key));
            }

            $found = $member;
        }

        return $found;
    }

    /**
     * The members of the object that opens at $open, with byte offsets. The
     * text is valid JSON already (decode() ran first).
     *
     * @return list<array{key: string, keyStart: int, valueStart: int, valueEnd: int}>
     */
    private function members(string $text, int $open): array
    {
        $members = [];
        $i = $this->skipWhitespace($text, $open + 1);
        if ($text[$i] === '}') {
            return [];
        }

        while (true) {
            $keyStart = $i;
            $keyEnd = $this->skipString($text, $i);
            $key = json_decode(substr($text, $keyStart, $keyEnd - $keyStart));
            $i = $this->skipWhitespace($text, $keyEnd) + 1; // past ':'
            $valueStart = $this->skipWhitespace($text, $i);
            $valueEnd = $this->skipValue($text, $valueStart);
            $members[] = ['key' => is_string($key) ? $key : '', 'keyStart' => $keyStart, 'valueStart' => $valueStart, 'valueEnd' => $valueEnd];

            $i = $this->skipWhitespace($text, $valueEnd);
            if ($text[$i] !== ',') {
                return $members;
            }

            $i = $this->skipWhitespace($text, $i + 1);
        }
    }

    private function rootOffset(string $text): int
    {
        // A UTF-8 byte order mark is not JSON whitespace; json_decode would
        // have refused it, so the first non-blank byte is the `{`.
        return $this->skipWhitespace($text, 0);
    }

    private function closeOffset(string $text, int $open): int
    {
        return $this->skipValue($text, $open) - 1;
    }

    private function skipWhitespace(string $text, int $i): int
    {
        return $i + strspn($text, self::WHITESPACE, $i);
    }

    private function skipString(string $text, int $i): int
    {
        $length = strlen($text);
        for (++$i; $i < $length; ++$i) {
            if ($text[$i] === '\\') {
                ++$i;
            } elseif ($text[$i] === '"') {
                return $i + 1;
            }
        }

        return $length;
    }

    private function skipValue(string $text, int $i): int
    {
        $length = strlen($text);
        $char = $text[$i];

        if ($char === '"') {
            return $this->skipString($text, $i);
        }

        if ($char === '{' || $char === '[') {
            $depth = 0;
            while ($i < $length) {
                $char = $text[$i];
                if ($char === '"') {
                    $i = $this->skipString($text, $i);
                    continue;
                }

                if ($char === '{' || $char === '[') {
                    ++$depth;
                } elseif (($char === '}' || $char === ']') && --$depth === 0) {
                    return $i + 1;
                }

                ++$i;
            }

            return $length;
        }

        return $i + strcspn($text, self::WHITESPACE . ',}]', $i);
    }

    /**
     * Whether the object at $open spreads over lines. An empty object follows
     * the file: a pretty-printed file gets a pretty-printed entry.
     */
    private function isMultiline(string $text, int $open): bool
    {
        $close = $this->closeOffset($text, $open);
        $inner = substr($text, $open, $close - $open);
        if (trim($inner, '{' . self::WHITESPACE) === '') {
            return str_contains(trim($text), "\n");
        }

        $firstMember = $this->skipWhitespace($text, $open + 1);

        return str_contains(substr($text, $open, $firstMember - $open), "\n");
    }

    /**
     * The whitespace the line holding $offset starts with.
     */
    private function lineIndent(string $text, int $offset): string
    {
        $lineStart = strrpos(substr($text, 0, $offset), "\n");
        $lineStart = $lineStart === false ? 0 : $lineStart + 1;
        preg_match('/\G[ \t]*/', $text, $match, 0, $lineStart);

        return $match[0] ?? '';
    }

    /**
     * One level of indentation as the file uses it: the leading whitespace of
     * its first indented key, two spaces when it has none.
     */
    private function indentUnit(string $text): string
    {
        return preg_match('/\n([ \t]+)"/', $text, $match) === 1 ? $match[1] : self::DEFAULT_INDENT;
    }

    private function renderMember(string $key, mixed $value, string $indent, string $unit): string
    {
        return $this->encodeScalar($key) . ': ' . $this->render($value, $indent, $unit);
    }

    private function renderInlineMember(string $key, mixed $value): string
    {
        return $this->encodeScalar($key) . ': ' . $this->renderInline($value);
    }

    /**
     * Objects open one member per line; arrays of scalars stay on one line, as
     * in `"args": ["mcp"]`.
     */
    private function render(mixed $value, string $indent, string $unit): string
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
            if ($value === []) {
                return '{}';
            }

            return $this->renderObject($value, $indent, $unit);
        }

        if (is_array($value) && !array_is_list($value)) {
            return $this->renderObject($value, $indent, $unit);
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $item) {
                $items[] = $this->render($item, $indent . $unit, $unit);
            }

            return '[' . implode(', ', $items) . ']';
        }

        return $this->encodeScalar($value);
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private function renderObject(array $members, string $indent, string $unit): string
    {
        $lines = [];
        foreach ($members as $key => $member) {
            $lines[] = $indent . $unit . $this->renderMember((string) $key, $member, $indent . $unit, $unit);
        }

        return "{\n" . implode(",\n", $lines) . "\n" . $indent . '}';
    }

    private function renderInline(mixed $value): string
    {
        // A decoded object stays an object even when its keys are "0", "1".
        if ($value instanceof stdClass) {
            return $this->renderInlineObject(get_object_vars($value));
        }

        if (!is_array($value)) {
            return $this->encodeScalar($value);
        }

        if (!array_is_list($value)) {
            return $this->renderInlineObject($value);
        }

        $items = [];
        foreach ($value as $item) {
            $items[] = $this->renderInline($item);
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * @param array<array-key, mixed> $members
     */
    private function renderInlineObject(array $members): string
    {
        $rendered = [];
        foreach ($members as $key => $member) {
            $rendered[] = $this->renderInlineMember((string) $key, $member);
        }

        return '{' . implode(', ', $rendered) . '}';
    }

    private function encodeScalar(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
