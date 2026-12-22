<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Lang\Symbol;
use Phel\Shared\PromptNames;

/**
 * At a prompt, `repl` stands for `phel.repl` in each namespace that does not
 * use the alias itself.
 *
 * @internal
 */
final class ReplAliasRegistrar
{
    /**
     * @param string $ns the current namespace, after its own aliases
     */
    public static function register(AnalyzerInterface $analyzer, string $ns): void
    {
        if (PromptNames::isAtPrompt() && $analyzer->resolveRequireAlias(PromptNames::ALIAS) === null) {
            $analyzer->addRequireAlias($ns, Symbol::create(PromptNames::ALIAS), Symbol::create(PromptNames::LIBRARY));
        }
    }
}
