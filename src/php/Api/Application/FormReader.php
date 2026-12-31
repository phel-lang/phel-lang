<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Lang\TypeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\Token;

use function array_pop;
use function array_reverse;
use function count;
use function implode;
use function str_repeat;
use function strlen;

/**
 * Reads the form around the caret, the outermost one. While somebody types, a
 * bracket is missing and that form cannot be read. Then its text up to the caret
 * counts, with the brackets closed.
 *
 * @internal
 */
final readonly class FormReader
{
    private const array OPEN = [
        Token::T_OPEN_PARENTHESIS => ')',
        Token::T_HASH_FN => ')',
        Token::T_READER_COND => ')',
        Token::T_READER_COND_SPLICING => ')',
        Token::T_OPEN_BRACKET => ']',
        // Closed early, a map could lack a value and a set hold an element
        // twice, which the reader refuses. A vector is always fine.
        Token::T_OPEN_BRACE => ']',
        Token::T_HASH_OPEN_BRACE => ']',
        Token::T_NAMESPACED_MAP => ']',
    ];

    private const array CLOSE = [
        Token::T_CLOSE_PARENTHESIS => true,
        Token::T_CLOSE_BRACKET => true,
        Token::T_CLOSE_BRACE => true,
    ];

    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    /**
     * @return TypeInterface|null null when the caret stands between two forms
     */
    public function at(string $source, string $uri, int $line, int $col): ?TypeInterface
    {
        $point = new SourcePoint($line, $col);
        foreach ($this->compilerFacade->readFormsWithGaps($source, $uri) as $form) {
            if (!$form instanceof TypeInterface) {
                continue;
            }

            if ($point->isBefore($form)) {
                break;
            }

            if ($point->isIn($form)) {
                return $form;
            }
        }

        try {
            $closed = $this->closedAt($source, $line, $col - 1);
        } catch (LexerValueException) {
            return null;
        }

        foreach ($this->compilerFacade->readFormsBestEffort($closed, $uri) as $form) {
            return $form instanceof TypeInterface ? $form : null;
        }

        return null;
    }

    private function closedAt(string $source, int $line, int $column): string
    {
        $parts = [];
        $open = [];
        foreach ($this->compilerFacade->lexString($source) as $token) {
            $type = $token->getType();
            $start = $token->getStartLocation();
            $order = [$start->getLine(), $start->getColumn()] <=> [$line, $column];
            if ($order > 0 || ($order === 0 && $type !== Token::T_ATOM)) {
                break;
            }

            if (isset(self::OPEN[$type])) {
                // Behind a form with a missing bracket, the next one starts there.
                if ($open === [] || $start->getColumn() === 0) {
                    $open = [];
                    // The same place as in the source.
                    $parts = [str_repeat("\n", $start->getLine() - 1) . str_repeat(' ', $start->getColumn())];
                }

                $open[] = [count($parts), self::OPEN[$type]];
            } elseif (isset(self::CLOSE[$type])) {
                array_pop($open);
            }

            $parts[] = $token->getCode();
        }

        $closers = '';
        foreach (array_reverse($open) as [$index, $closer]) {
            $closers .= $closer;
            if ($closer === ']') {
                // The same width, so that every column stays.
                $parts[$index] = str_repeat(' ', strlen($parts[$index]) - 1) . '[';
            }
        }

        return $closers === '' ? '' : implode('', $parts) . $closers;
    }
}
