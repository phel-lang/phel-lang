<?php

declare(strict_types=1);

namespace Phel\Shared\Parser\Node;

use Phel\Lang\SourceLocation;

final readonly class Token
{
    public const int T_WHITESPACE = 2;

    public const int T_NEWLINE = 3;

    public const int T_COMMENT_MACRO = 4;

    public const int T_COMMENT = 5;

    public const int T_HASH_OPEN_BRACE = 6;

    public const int T_UNQUOTE_SPLICING = 7;

    public const int T_OPEN_PARENTHESIS = 8;

    public const int T_CLOSE_PARENTHESIS = 9;

    public const int T_OPEN_BRACKET = 10;

    public const int T_CLOSE_BRACKET = 11;

    public const int T_OPEN_BRACE = 12;

    public const int T_CLOSE_BRACE = 13;

    public const int T_QUOTE = 14;

    public const int T_UNQUOTE = 15;

    public const int T_QUASIQUOTE = 16;

    public const int T_CARET = 17;

    public const int T_COMMA = 18;

    public const int T_HASH_FN = 19;

    public const int T_STRING = 20;

    public const int T_CHAR = 21;

    public const int T_ATOM = 22;

    public const int T_DEREF = 23;

    public const int T_REGEX = 24;

    public const int T_READER_COND = 25;

    public const int T_READER_COND_SPLICING = 26;

    public const int T_SYMBOLIC_NUMBER = 27;

    public const int T_TAGGED_LITERAL = 28;

    public const int T_VAR_QUOTE = 29;

    public const int T_NAMESPACED_MAP = 30;

    public const int T_EOF = 100;

    public function __construct(
        private int $type,
        private string $code,
        private SourceLocation $startLocation,
        private SourceLocation $endLocation,
    ) {}

    public function getType(): int
    {
        return $this->type;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getStartLocation(): SourceLocation
    {
        return $this->startLocation;
    }

    public function getEndLocation(): SourceLocation
    {
        return $this->endLocation;
    }
}
