<?php

declare(strict_types=1);

namespace Phel\Lang\TagHandlers;

use Phel\Lang\RegexDelimiter;
use Phel\Lang\TagHandlerException;

/**
 * Built-in handler for the `#regex "..."` tagged literal.
 *
 * Accepts a PCRE pattern (without delimiters) and returns a delimited
 * pattern string (`/pattern/u`) equivalent to Phel's `#"..."` regex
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
        $problem = RegexDelimiter::delimiterProblem($form);
        if ($problem !== null) {
            throw new TagHandlerException('#regex: ' . $problem);
        }

        return RegexDelimiter::wrap($form);
    }
}
