<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser\Exceptions;

use Gacela\Framework\Attribute\PublicApi;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Parser\Node\Token;
use Phel\Shared\Parser\ReadModel\CodeSnippet;

/**
 * @internal
 */
#[PublicApi]
final class UnfinishedParserException extends AbstractParserException
{
    public static function forSnippet(CodeSnippet $snippet, Token $token, string $message, ?ErrorCode $errorCode = null): self
    {
        $e = new self($message, $snippet, $token->getStartLocation(), $token->getEndLocation());

        if ($errorCode instanceof ErrorCode) {
            $e->setErrorCode($errorCode);
        }

        return $e;
    }
}
