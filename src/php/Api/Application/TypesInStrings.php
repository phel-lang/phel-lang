<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Shared\Api\Location;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Parser\Node\Token;

use function array_last;
use function explode;
use function in_array;
use function mb_strlen;
use function preg_match;
use function preg_match_all;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;

use const PREG_OFFSET_CAPTURE;

/**
 * The types in `^"?Point" p` and `^{:tag "Point|null"} p`. The reader gives a
 * string no place, so its token is read.
 *
 * @internal
 */
final readonly class TypesInStrings
{
    private const array BETWEEN = [Token::T_WHITESPACE, Token::T_NEWLINE];

    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    /**
     * @return list<array{string, Location}> each name as the string has it, with the place of its last part
     */
    public function in(string $source, string $uri): array
    {
        if (preg_match('/\^\s*"|:tag\s+"/', $source) !== 1) {
            return [];
        }

        $types = [];
        $isTag = false;
        try {
            foreach ($this->compilerFacade->lexString($source) as $token) {
                if ($isTag && $token->getType() === Token::T_STRING) {
                    $types = [...$types, ...$this->typesOf($token, $uri)];
                }

                if (!in_array($token->getType(), self::BETWEEN, true)) {
                    $isTag = $token->getType() === Token::T_CARET || $token->getCode() === ':tag';
                }
            }
        } catch (LexerValueException) {
            // The rest of a source with an open string is unread, and a rename knows that.
        }

        return $types;
    }

    /**
     * @return list<array{string, Location}>
     */
    private function typesOf(Token $token, string $uri): array
    {
        $types = [];
        $start = $token->getStartLocation();
        preg_match_all('/[^"|&?()\s]+/', $token->getCode(), $names, PREG_OFFSET_CAPTURE);
        foreach ($names[0] as [$name, $offset]) {
            $before = substr($token->getCode(), 0, $offset + strlen($name));
            $line = $start->getLine() + substr_count($before, "\n");
            $endCol = 1 + mb_strlen(array_last(explode("\n", $before))) + ($line === $start->getLine() ? $start->getColumn() : 0);
            $name = str_replace('\\\\', '\\', $name);
            $types[] = [$name, new Location($uri, $line, $endCol - mb_strlen(ClassName::short($name)), $line, $endCol)];
        }

        return $types;
    }
}
