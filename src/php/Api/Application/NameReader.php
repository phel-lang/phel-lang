<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\NameAtPoint;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\Token;

use function explode;
use function in_array;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function rtrim;
use function str_ends_with;
use function str_starts_with;

/**
 * Finds the name under the caret as the lexer reads it. A keyword, a number and
 * a word in a string or a comment are no names.
 *
 * @internal
 */
final readonly class NameReader
{
    private const array LITERALS = ['nil', 'true', 'false'];

    /** What the lexer takes for a word: how it starts, and how it goes on. */
    private const string WORD = '[^\s()\[\]{}",`@;~^#\'][^\s()\[\]{}",`@;~^]*+';

    /**
     * @param list<string> $specialForms
     */
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        private array $specialForms = [],
    ) {}

    public function at(string $source, int $line, int $col): NameAtPoint
    {
        try {
            $token = $this->tokenAt($source, $line, $col - 1);
        } catch (LexerValueException) {
            return $this->inLine($source, $line, $col - 1);
        }

        if (!$token instanceof Token) {
            return new NameAtPoint('', '');
        }

        return $token->getType() === Token::T_ATOM
            ? $this->named($token->getCode(), $col - 1 - $token->getStartLocation()->getColumn())
            : new NameAtPoint('', null);
    }

    /**
     * Whether a definition can have this name. A dot in front calls a method, one
     * behind makes an object, and `(if ...)` never calls a function.
     */
    public function isName(string $text): bool
    {
        return preg_match('~^(?:/|[^./][^/]*)$~', $text) === 1
            && !str_ends_with($text, '.')
            && !in_array($text, $this->specialForms, true)
            && $this->at($text, 1, 1)->name === $text;
    }

    /**
     * The word that touches the caret, or the string or comment around it. Null for brackets and white space.
     */
    private function tokenAt(string $source, int $line, int $column): ?Token
    {
        foreach ($this->compilerFacade->lexString($source) as $token) {
            $start = $token->getStartLocation();
            $end = $token->getEndLocation();
            $begins = [$start->getLine(), $start->getColumn()] <=> [$line, $column];
            $ends = [$end->getLine(), $end->getColumn()] <=> [$line, $column];
            if ($begins > 0) {
                return null;
            }

            if ($token->getType() === Token::T_ATOM && $ends >= 0) {
                return $token;
            }

            if ($begins < 0 && $this->isText($token) && ($ends > 0 || ($ends === 0 && $this->isOpenComment($token)))) {
                return $token;
            }
        }

        return null;
    }

    private function isText(Token $token): bool
    {
        return in_array($token->getType(), [Token::T_STRING, Token::T_REGEX, Token::T_COMMENT, Token::T_CHAR], true);
    }

    /**
     * A comment in the last line of a source, which goes on with the next letter.
     */
    private function isOpenComment(Token $token): bool
    {
        return $token->getType() === Token::T_COMMENT
            && str_starts_with($token->getCode(), ';')
            && !str_ends_with($token->getCode(), "\n");
    }

    /**
     * The lexer stopped before the caret, for example at a `#` somebody just typed.
     */
    private function inLine(string $source, int $line, int $column): NameAtPoint
    {
        $text = rtrim(explode("\n", $source)[$line - 1] ?? '', "\r");
        $before = preg_match('/' . self::WORD . '$/u', mb_substr($text, 0, $column), $match) === 1 ? $match[0] : '';
        $start = mb_substr($text, $column - mb_strlen($before));

        return $this->named(preg_match('/^' . self::WORD . '/u', $start, $match) === 1 ? $match[0] : '', mb_strlen($before));
    }

    private function named(string $word, int $typed): NameAtPoint
    {
        if (preg_match('/^(?::|[+-]?\d)/', $word) === 1) {
            return new NameAtPoint('', null);
        }

        // `nil` is no name, but the start of `nil?`.
        return new NameAtPoint(in_array($word, self::LITERALS, true) ? '' : $word, mb_substr($word, 0, $typed));
    }
}
