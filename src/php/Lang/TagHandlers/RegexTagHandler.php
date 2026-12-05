<?php

declare(strict_types=1);

namespace Phel\Lang\TagHandlers;

use Phel\Lang\RegexDelimiter;
use Phel\Lang\TagHandlerException;

use function json_encode;
use function sprintf;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Built-in handler for the `#regex "..."` tagged literal.
 *
 * Accepts a PCRE pattern (without delimiters) and returns a delimited
 * pattern string (`/pattern/`) equivalent to Phel's `#"..."` regex
 * literal. The value is directly usable with `re-find`, `re-seq`,
 * `re-matches`, and `re-pattern`.
 */
final readonly class RegexTagHandler extends AbstractStringTagHandler
{
    protected function tagName(): string
    {
        return 'regex';
    }

    protected function example(): string
    {
        return '#regex "[a-z]+"';
    }

    protected function handleString(string $form): string
    {
        $delimited = RegexDelimiter::wrap($form);
        $problem = RegexDelimiter::compileError($delimited);
        if ($problem !== null) {
            throw new TagHandlerException(sprintf('#regex: invalid pattern %s: %s', json_encode($form, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $problem));
        }

        return $delimited;
    }
}
