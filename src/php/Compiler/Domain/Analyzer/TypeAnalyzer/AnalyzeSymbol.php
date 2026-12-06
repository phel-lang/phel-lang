<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpVarNode;
use Phel\Compiler\Domain\Analyzer\BareHostClass;
use Phel\Compiler\Domain\Analyzer\BundledSymbolIndex;
use Phel\Compiler\Domain\Analyzer\Environment\AmbiguousBareHostWarner;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\TypeFieldLocal;
use Phel\Compiler\Domain\Analyzer\Environment\UnderscoreLocal;
use Phel\Compiler\Domain\Analyzer\PhpIdentifier;
use Phel\Compiler\Domain\Analyzer\SymbolSuggestionProvider;
use Phel\Compiler\Domain\Analyzer\UnresolvedSymbolAdvisor;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;

/**
 * @internal
 */
final class AnalyzeSymbol
{
    use WithAnalyzerTrait;

    private ?UnresolvedSymbolAdvisor $unresolvedSymbolAdvisor = null;

    private ?QualifiedMemberExpander $memberExpander = null;

    public function analyze(Symbol $symbol, NodeEnvironmentInterface $env): AbstractNode
    {
        if ($symbol->getNamespace() === 'php') {
            PhpIdentifier::assertReference($symbol, $symbol->getName());

            return new PhpVarNode($env, $symbol->getName(), $symbol->getStartLocation());
        }

        if (UnderscoreLocal::isUnderscore($symbol)) {
            $local = $env->getUnderscoreLocal();
            if ($local instanceof Symbol) {
                return $this->createLocalVarNode($local, $env, $symbol);
            }
        } elseif ($env->hasLocal($symbol)) {
            $owner = TypeFieldLocal::mutableOwner($env->getShadowed($symbol) ?? $symbol);
            if ($owner instanceof Symbol) {
                return $this->analyzer->analyze(
                    Phel::list([Symbol::createForNamespace('phel.core', 'get'), $owner, Keyword::create($symbol->getName())])->copyLocationFrom($symbol),
                    $env,
                );
            }

            return $this->createLocalVarNode($symbol, $env, $symbol);
        }

        return $this->createGlobalResolve($symbol, $env);
    }

    private function createLocalVarNode(Symbol $local, NodeEnvironmentInterface $env, Symbol $read): LocalVarNode
    {
        $shadowedVar = $env->getShadowed($local);

        if ($shadowedVar instanceof Symbol) {
            $shadowedVar->copyLocationFrom($read);

            return new LocalVarNode($env, $shadowedVar, $read->getStartLocation());
        }

        return new LocalVarNode($env, $local, $read->getStartLocation(), $env->findLocal($local->getName()));
    }

    private function createGlobalResolve(Symbol $symbol, NodeEnvironmentInterface $env): AbstractNode
    {
        $globalResolve = $this->analyzer->resolve($symbol, $env);

        if (BareHostClass::isConstantFallback($symbol, $globalResolve)) {
            AmbiguousBareHostWarner::getInstance()->maybeWarn($symbol);
        }

        if ($globalResolve instanceof AbstractNode) {
            return $globalResolve;
        }

        $memberForm = $this->getMemberExpander()->expand($symbol, $env);
        if ($memberForm instanceof PersistentListInterface) {
            return $this->analyzer->analyze($memberForm, $env);
        }

        throw $this->getUnresolvedSymbolAdvisor()->exceptionFor($symbol);
    }

    private function getMemberExpander(): QualifiedMemberExpander
    {
        return $this->memberExpander ??= new QualifiedMemberExpander($this->analyzer);
    }

    private function getUnresolvedSymbolAdvisor(): UnresolvedSymbolAdvisor
    {
        return $this->unresolvedSymbolAdvisor ??= new UnresolvedSymbolAdvisor(
            $this->analyzer,
            new BundledSymbolIndex(),
            new SymbolSuggestionProvider(),
        );
    }
}
