<?php

declare(strict_types=1);

namespace Phel\Compiler\Application;

use Generator;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Lexer\LexerInterface;
use Phel\Compiler\Domain\Lexer\TokenStream;
use Phel\Lang\SourceLocation;
use Phel\Shared\Parser\Node\Token;
use Phel\Shared\Parser\ReadModel\CodeSnippet;

use function count;
use function mb_strlen;
use function preg_match;
use function rtrim;
use function str_ends_with;
use function strlen;
use function strpos;
use function strrpos;
use function substr;

/**
 * @internal
 */
final class Lexer implements LexerInterface
{
    /**
     * IMPORTANT: The token type is determined by count($matches) after a successful regex match.
     * $matches[0] is always the full match, so count($matches) = capturing_group_index + 1.
     * The first REGEXP (group 1) yields count = 2 = T_WHITESPACE; each subsequent entry adds 1.
     * Adding, removing, or reordering entries shifts all subsequent indices and MUST be reflected
     * in the corresponding Token::T_* constants.
     */
    private const array REGEXPS = [
        "([ \t]+)", // Whitespace (index: 2)
        "(\r?\n|\r)", // Newline (index: 3); a lone CR is a line break, as in Clojure
        '(#_)', // Inline comment (index: 4)
        "(;[^\r\n]*(?:\r?\n|\r)?|\\#![^\r\n]*)", // Comment (index: 5)
        '(#\{)', // open hash brace (index: 6)
        '(~@)', // unquote-splicing (index: 7)
        "(\()", // open parenthesis (index: 8)
        "(\))", // close parenthesis (index: 9)
        "(\[)", // open bracket (index: 10)
        "(\])", // close bracket (index: 11)
        "(\{)", // open brace (index: 12)
        "(\})", // close brace (index: 13)
        "(')", // quote (index: 14)
        '(~)', // unquote (index: 15)
        '(`)', // quasiquote (index: 16)
        "(\^)", // caret (index: 17)
        '(,)', // comma (index: 18) - optional whitespace, never unquote
        '(#\()', // hash fn (index: 19)
        '("(?:[^"\\\\]++|\\\\.)*+")', // String (index: 20)
        '(\\\\(?:space|newline|tab|formfeed|backspace|return|u[0-9a-fA-F]{4}|o[0-7]{1,3}|(?>[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE-\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}|[^\s]))(?![A-Za-z0-9_\-\\\\]))', // Character literal (index: 21); atomic Unicode matching preserves the fallback to namespace names.
        "([^\(\)\[\]\{\},`@; \n\r\t\#]+[^\(\)\[\]\{\},`@; \n\r\t]*)", // Atom (index: 22); a leading # belongs to reader dispatch, a ; starts a comment.
        '(@)', // deref (index: 23)
        '(#"(?:[^"\\\\]++|\\\\.)*+")', // regex literal (index: 24)
        '(#\?\()', // reader conditional (index: 25 = T_READER_COND)
        '(#\?@\()', // reader conditional splicing (index: 26 = T_READER_COND_SPLICING)
        '(##(?:-?Inf|NaN)(?![A-Za-z0-9_\-]))', // symbolic number literal (index: 27 = T_SYMBOLIC_NUMBER) - Clojure-style ##Inf, ##-Inf, ##NaN
        '(#[A-Za-z][A-Za-z0-9_\-]*(?:\.[A-Za-z0-9_\-]+)*(?:\/[A-Za-z][A-Za-z0-9_\-]*(?:\.[A-Za-z0-9_\-]+)*)?)', // tagged literal start (index: 28 = T_TAGGED_LITERAL) - e.g. #cpp, #uuid, #inst, #my.app/Person (EDN-style namespaced tags)
        "(#')", // var-quote prefix (index: 29 = T_VAR_QUOTE) - `#'foo` expands to `(var foo)` in the reader, yielding a `PhelVar` handle to the named definition
        '(#:[A-Za-z][A-Za-z0-9_\-]*(?:\.[A-Za-z0-9_\-]+)*\{)', // namespaced map opener (index: 30 = T_NAMESPACED_MAP) - `#:foo{:a 1}` reads as `{:foo/a 1}`
    ];

    private int $cursor = 0;

    private int $line = 1;

    private int $column = 0;

    /**
     * Whole-source ASCII flag, computed once per lexString. When the source
     * contains no high-bit bytes, byte length equals code-point length, so
     * column math can use the cheaper strlen() instead of mb_strlen().
     */
    private bool $isAscii = true;

    private readonly string $combinedRegex;

    public function __construct(
        private readonly bool $withLocation = true,
    ) {
        $this->combinedRegex = '/(?:' . implode('|', self::REGEXPS) . ')/mA';
    }

    /**
     * @throws LexerValueException
     */
    public function lexString(string $code, string $source = self::DEFAULT_SOURCE, int $startingLine = 1): TokenStream
    {
        return new TokenStream($this->lexStringGenerator($code, $source, $startingLine));
    }

    /**
     * @throws LexerValueException
     *
     * @return Generator<int, Token>
     */
    private function lexStringGenerator(string $code, string $source, int $startingLine): Generator
    {
        $this->cursor = 0;
        $this->line = $startingLine;
        $this->column = 0;
        // One-time whole-source scan: most Phel source is pure ASCII, where
        // strlen() === mb_strlen(), so moveCursor can take the cheaper path.
        $this->isAscii = preg_match('/[\x80-\xFF]/', $code) === 0;
        $end = strlen($code);

        $startLocation = $this->createSourceLocation($source);

        while ($this->cursor < $end) {
            if (preg_match($this->combinedRegex, $code, $matches, 0, $this->cursor)) {
                $this->moveCursor($matches[0]);
                if ($this->endsWithLoneCarriageReturn(count($matches), $matches[0])) {
                    ++$this->line;
                    $this->column = 0;
                }

                $endLocation = $this->createSourceLocation($source);

                yield new Token(count($matches), $matches[0], $startLocation, $endLocation);

                $startLocation = $endLocation;
            } else {
                throw $this->unexpectedState($code, $source);
            }
        }

        yield new Token(Token::T_EOF, '', $startLocation, $startLocation);
    }

    /**
     * The report a lexer error gets is the report every other compile error
     * gets: the offending line as the snippet, and a caret one character wide
     * under the byte the lexer stopped on.
     */
    private function unexpectedState(string $code, string $source): LexerValueException
    {
        $start = $this->createSourceLocation($source);
        $end = new SourceLocation($start->getFile(), $start->getLine(), $start->getColumn() + 1);

        return LexerValueException::unexpectedLexerState(
            $this->characterAtCursor($code),
            $this->currentLineSnippet($code, $source),
            $start,
            $end,
        );
    }

    /**
     * One code point, not one byte, so a multibyte character is named whole
     * rather than as the first byte of itself.
     */
    private function characterAtCursor(string $code): string
    {
        $rest = substr($code, $this->cursor);
        if ($rest === '') {
            return '';
        }

        return preg_match('/^./us', $rest, $matches) === 1 ? $matches[0] : $rest[0];
    }

    private function currentLineSnippet(string $code, string $source): CodeSnippet
    {
        $lastNewLine = strrpos(substr($code, 0, $this->cursor), "\n");
        $lineStart = $lastNewLine === false ? 0 : $lastNewLine + 1;

        $nextNewLine = strpos($code, "\n", $lineStart);
        $line = $nextNewLine === false
            ? substr($code, $lineStart)
            : substr($code, $lineStart, $nextNewLine - $lineStart);
        $line = rtrim($line, "\r");

        $length = $this->isAscii ? strlen($line) : mb_strlen($line, 'UTF-8');

        return new CodeSnippet(
            new SourceLocation($source, $this->line, 0),
            new SourceLocation($source, $this->line, $length),
            $line,
        );
    }

    private function moveCursor(string $str): void
    {
        // The cursor indexes into the raw byte string (it feeds preg_match's
        // offset and substr), so it must advance by the byte length. Columns,
        // however, are reported in code points so error locations line up with
        // what a user sees in multibyte (UTF-8) source. For ASCII the two are
        // identical, so column numbers are unchanged for ASCII-only code.
        //
        // When the whole source is ASCII (see $this->isAscii, set once per
        // lexString) the byte count is the code-point count, so strlen() is
        // used for the column math in both branches as a fast path; multibyte
        // sources keep the mb_strlen() path for byte-for-byte identical
        // columns.
        $this->cursor += strlen($str);
        $lastNewLinePos = strrpos($str, "\n");

        if ($lastNewLinePos !== false) {
            $this->line += substr_count($str, "\n");
            $tail = substr($str, $lastNewLinePos + 1);
            $this->column = $this->isAscii ? strlen($tail) : mb_strlen($tail, 'UTF-8');
        } else {
            $this->column += $this->isAscii ? strlen($str) : mb_strlen($str, 'UTF-8');
        }
    }

    private function endsWithLoneCarriageReturn(int $type, string $code): bool
    {
        return ($type === Token::T_NEWLINE || $type === Token::T_COMMENT)
            && str_ends_with($code, "\r");
    }

    private function createSourceLocation(string $source): SourceLocation
    {
        if ($this->withLocation) {
            return new SourceLocation($source, $this->line, $this->column);
        }

        return new SourceLocation('string', 0, 0);
    }
}
