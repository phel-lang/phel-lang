<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Environment\BackslashSeparatorDeprecator;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\PhpClassLike;
use Phel\Compiler\Domain\Analyzer\ReferCheckScope;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Munge;

use function array_any;
use function count;
use function defined;
use function explode;
use function ltrim;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strcasecmp;

/**
 * @internal
 */
final readonly class UseAliasRegistrar
{
    /**
     * @param list<Symbol> $requiredNamespaces those of the `ns` form that the imports stand in
     */
    public function __construct(
        private AnalyzerInterface $analyzer,
        private array $requiredNamespaces = [],
    ) {}

    /**
     * @param list<PersistentListInterface<mixed>> $clauses the `(:use ...)` ones of an `ns` form
     */
    public function registerClauses(string $ns, array $clauses): void
    {
        $aliasesInForm = [];
        foreach ($clauses as $clause) {
            $this->register($ns, $clause, aliasesInForm: $aliasesInForm);
        }
    }

    /**
     * Walks a `(use Foo\Bar [:as B] Foo\Baz ...)` form and registers every
     * entry as a namespace-local alias. Shared by `(ns ... (:use ...))`
     * (which passes the `:use` keyword at index 0) and by top-level
     * `(use ...)` (which passes the `use` symbol at index 0) — both shapes
     * are skipped via `$startIndex`.
     *
     * @param PersistentListInterface<mixed> $form
     * @param array<string, Symbol>|null     $aliasesInForm
     */
    public function register(
        string $ns,
        PersistentListInterface $form,
        int $startIndex = 1,
        string $label = ':use',
        ?array &$aliasesInForm = null,
    ): void {
        $elements = $form->toArray();
        $count = count($elements);
        $i = $startIndex;

        while ($i < $count) {
            $useSymbol = $elements[$i];

            if (!($useSymbol instanceof Symbol)) {
                throw AnalyzerException::withLocation(sprintf('First argument in %s must be a symbol.', $label), $form, errorCode: ErrorCode::TYPE_ERROR);
            }

            BackslashSeparatorDeprecator::getInstance()->maybeWarn($useSymbol);
            $useSymbol = $this->normalizeSymbolSeparators($useSymbol);
            $shortName = $this->createAliasFromSymbol(null, $useSymbol);
            $useSymbol = $this->withPhpSpelling($useSymbol);

            if (!str_starts_with($useSymbol->getName(), '\\')) {
                $useSymbol = Symbol::createForNamespace($useSymbol->getNamespace(), '\\' . $useSymbol->getName())
                    ->copyLocationFrom($useSymbol);
            }

            ++$i;
            $aliasValue = null;

            while ($i < $count) {
                $option = $elements[$i];

                if ($option instanceof Symbol) {
                    break;
                }

                if (!($option instanceof Keyword)) {
                    throw AnalyzerException::withLocation(sprintf('Unexpected argument in %s. Expected a keyword.', $label), $form, errorCode: ErrorCode::TYPE_ERROR);
                }

                ++$i;

                if ($option->getName() === 'as') {
                    if ($i >= $count) {
                        throw AnalyzerException::wrongArgumentType('Alias', 'Symbol', null, $form);
                    }

                    $aliasCandidate = $elements[$i];
                    if (!($aliasCandidate instanceof Symbol)) {
                        throw AnalyzerException::wrongArgumentType('Alias', 'Symbol', $aliasCandidate, $form);
                    }

                    $aliasValue = $aliasCandidate;
                    ++$i;

                    continue;
                }

                throw AnalyzerException::withLocation(
                    sprintf('Unexpected keyword %s encountered in %s. Expected :as.', $option->getName(), $label),
                    $option,
                );
            }

            $useSymbol = UseAliasOrigin::explicit($useSymbol);
            $this->assertImportExists($useSymbol, $form);

            $alias = $aliasValue ?? $shortName;
            $bound = ($aliasesInForm ?? $this->analyzer->getUseAliases($ns))[$alias->getName()] ?? null;
            if ($bound instanceof Symbol && !UseAliasOrigin::isDefault($bound) && !$this->isSameImport($bound, $useSymbol)) {
                $aliasSource = $aliasValue ?? $useSymbol;
                throw AnalyzerException::withLocation(
                    sprintf("Alias '%s' already names %s in %s, so it cannot also name %s.", $alias->getName(), $bound->getName(), $ns, $useSymbol->getName()),
                    $aliasSource->getStartLocation() instanceof SourceLocation ? $aliasSource : $form,
                    errorCode: ErrorCode::DUPLICATE_DEFINITION,
                );
            }

            $this->analyzer->addUseAlias($ns, $alias, $useSymbol);
            if ($aliasesInForm !== null) {
                $aliasesInForm[$alias->getName()] = $useSymbol;
            }
        }
    }

    private function isSameImport(Symbol $first, Symbol $second): bool
    {
        return $first->getName() === $second->getName()
            || (strcasecmp($first->getName(), $second->getName()) === 0
                && PhpClassLike::exists(ltrim($second->getName(), '\\')));
    }

    private function normalizeSymbolSeparators(Symbol $symbol): Symbol
    {
        $name = $symbol->getName();
        if (!str_contains($name, '.')) {
            return $symbol;
        }

        return Symbol::createForNamespace(
            $symbol->getNamespace(),
            str_replace('.', '\\', $name),
        )->copyLocationFrom($symbol);
    }

    /**
     * `my-app.shapes.big-box` is `my_app\shapes\big_box`: no PHP name has a dash.
     */
    private function withPhpSpelling(Symbol $symbol): Symbol
    {
        $name = $symbol->getName();

        return str_contains($name, '-')
            ? Symbol::createForNamespace($symbol->getNamespace(), str_replace('-', '_', $name))->copyLocationFrom($symbol)
            : $symbol;
    }

    /**
     * @param PersistentListInterface<mixed> $form
     */
    private function assertImportExists(Symbol $symbol, PersistentListInterface $form): void
    {
        $name = $symbol->getName();

        if ($this->importExists($name) || $this->comesWithRequiredNamespace($name)) {
            return;
        }

        throw AnalyzerException::withLocation(sprintf('Cannot import unknown PHP symbol %s.', $name), $form, errorCode: ErrorCode::UNDEFINED_SYMBOL);
    }

    /**
     * The class of a `defstruct` is there once its namespace is loaded. At a
     * prompt, and while a scan reads only the `ns` form ({@see ReferCheckScope}),
     * that is still to come.
     */
    private function comesWithRequiredNamespace(string $class): bool
    {
        $munge = new Munge();
        $registry = Registry::getInstance();

        return array_any(
            $this->requiredNamespaces,
            static fn(Symbol $namespace): bool => str_starts_with($class, '\\' . $munge->encodePhpNs($namespace->getName()) . '\\')
                && (ReferCheckScope::isSuspended() || !$registry->hasNamespace($munge->encodeRegistryKey($namespace->getName()))),
        );
    }

    private function importExists(string $name): bool
    {
        $lookupName = ltrim($name, '\\');
        if (PhpClassLike::exists($lookupName)) {
            return true;
        }

        return defined($name);
    }

    private function createAliasFromSymbol(?Symbol $alias, Symbol $symbol): Symbol
    {
        if ($alias instanceof Symbol) {
            return $alias;
        }

        $parts = explode('\\', $symbol->getName());

        return Symbol::create(array_last($parts));
    }
}
