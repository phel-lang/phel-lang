<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\InNsNode;
use Phel\Compiler\Domain\Analyzer\Environment\BackslashSeparatorDeprecator;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;

use function is_string;
use function str_replace;

/**
 * (in-ns namespace) or (in-ns 'namespace)
 *
 * Switches to an existing namespace without creating it. Two uses: at the
 * REPL, navigating into a namespace to inspect or test private functions;
 * and as the first form of a file pulled in with (load ...), which must
 * join its caller's namespace this way. That is checked when it is loaded.
 *
 * Do not use it to switch namespace part-way through a file: the build
 * system assumes one namespace per file, and only the first declaration
 * reaches the emitted PHP.
 *
 * @internal
 */
final class InNsSymbol implements SpecialFormAnalyzerInterface
{
    use WithAnalyzerTrait;

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): InNsNode
    {
        $listCount = $list->count();

        if ($listCount < 2) {
            throw AnalyzerException::withLocation("'in-ns requires exactly 1 argument (the namespace)", $list, errorCode: ErrorCode::ARITY_ERROR);
        }

        if ($listCount > 2) {
            throw AnalyzerException::withLocation("'in-ns requires exactly 1 argument, got " . ($listCount - 1), $list, errorCode: ErrorCode::ARITY_ERROR);
        }

        $nsArg = $this->withoutQuote($list->get(1));

        if (!($nsArg instanceof Symbol) && !is_string($nsArg)) {
            throw AnalyzerException::wrongArgumentType("First argument of 'in-ns", 'Symbol, quoted or not, or a String', $nsArg, $list);
        }

        if ($nsArg instanceof Symbol) {
            BackslashSeparatorDeprecator::getInstance()->maybeWarn($nsArg);
        } else {
            $location = $list->getStartLocation();
            if ($location instanceof SourceLocation) {
                BackslashSeparatorDeprecator::getInstance()->maybeWarnString($nsArg, $location);
            }
        }

        $rawNs = $nsArg instanceof Symbol ? $nsArg->getName() : $nsArg;

        if (trim($rawNs) === '') {
            throw AnalyzerException::withLocation('Namespace cannot be empty', $list);
        }

        // Accept `\` as an alternate namespace separator (legacy Phel form)
        // and rewrite it to the canonical `.`.
        $ns = str_replace('\\', '.', $rawNs);

        $this->analyzer->setNamespace($ns);
        DefaultLangAliasesRegistrar::register($this->analyzer, $ns);

        ReplAliasRegistrar::register($this->analyzer, $ns);

        return new InNsNode($ns, $list->getStartLocation());
    }

    /**
     * `(in-ns 'my-app.core)`, as Clojure writes it.
     */
    private function withoutQuote(mixed $argument): mixed
    {
        if (!$argument instanceof PersistentListInterface || $argument->count() !== 2) {
            return $argument;
        }

        $head = $argument->first();

        return $head instanceof Symbol && $head->getName() === Symbol::NAME_QUOTE ? $argument->get(1) : $argument;
    }
}
