<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser\ExpressionParser;

use Phel\Compiler\Domain\Parser\Exceptions\RegexParserException;
use Phel\Lang\RegexDelimiter;
use Phel\Shared\Parser\Node\StringNode;
use Phel\Shared\Parser\Node\Token;

use function sprintf;

/**
 * Parses regex literal tokens (#"pattern") into StringNode values
 * containing PCRE-compatible delimited patterns ("/pattern/").
 *
 * @internal
 */
final class RegexParser
{
    /**
     * @throws RegexParserException
     */
    public function parse(Token $token): StringNode
    {
        $raw = substr($token->getCode(), 2, -1);
        $pattern = str_replace('\\"', '"', $raw);

        $delimited = RegexDelimiter::wrap($pattern);

        $this->assertCompiles($delimited, $token->getCode());

        return new StringNode(
            $token->getCode(),
            $token->getStartLocation(),
            $token->getEndLocation(),
            $delimited,
        );
    }

    private function assertCompiles(string $delimited, string $literal): void
    {
        $problem = RegexDelimiter::compileError($delimited);
        if ($problem === null) {
            return;
        }

        throw new RegexParserException(sprintf('Invalid regex %s: %s', $literal, $problem));
    }
}
