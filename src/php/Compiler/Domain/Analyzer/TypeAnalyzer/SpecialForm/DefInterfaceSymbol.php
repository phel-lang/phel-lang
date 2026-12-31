<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\DefInterfaceMethod;
use Phel\Compiler\Domain\Analyzer\Ast\DefInterfaceNode;
use Phel\Compiler\Domain\Analyzer\Ast\PhpClassConst;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\WithAnalyzerTrait;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\ErrorCode;

use function array_map;
use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function sprintf;
use function strtolower;

/**
 * (definterface Name (method [args])).
 *
 * Defines a PHP interface implementable by structs.
 *
 * @internal
 */
final class DefInterfaceSymbol implements SpecialFormAnalyzerInterface
{
    use AssertsFormArityTrait;
    use WithAnalyzerTrait;

    /**
     * @param PersistentListInterface<mixed> $list
     */
    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): DefInterfaceNode
    {
        $this->assertArityAtLeast($list, 2, '(definterface name (method [this]) ...)');

        $interfaceSymbol = $list->get(1);
        if (!($interfaceSymbol instanceof Symbol)) {
            throw AnalyzerException::wrongArgumentType("First argument of 'definterface", 'Symbol', $interfaceSymbol, $list);
        }

        ReservedDeclarationName::assertType($interfaceSymbol);
        $this->analyzer->addPhpClass($this->analyzer->getNamespace(), $interfaceSymbol);

        $this->analyzer->addInterface($this->analyzer->getNamespace(), $interfaceSymbol);

        $rest = $list->rest();
        $bodyList = $rest->cdr();

        [$methods, $consts] = $this->methodsAndConsts($bodyList);

        $this->analyzer->setInterfaceMethods(
            $this->analyzer->getNamespace(),
            $interfaceSymbol,
            array_map(static fn(DefInterfaceMethod $method): string => $method->getName()->getName(), $methods),
        );

        return new DefInterfaceNode(
            $env,
            $this->analyzer->getNamespace(),
            $interfaceSymbol,
            $methods,
            $consts,
            $list->getStartLocation(),
        );
    }

    /**
     * Methods are lists `(name [args])`. A `:php/const` marker switches the
     * remaining `(NAME value)` lists into typed class constants.
     *
     * @param PersistentListInterface<mixed>|null $list
     *
     * @return array{0: list<DefInterfaceMethod>, 1: list<PhpClassConst>}
     */
    private function methodsAndConsts(?PersistentListInterface $list): array
    {
        if (!$list instanceof PersistentListInterface) {
            return [[], []];
        }

        $methods = [];
        $methodNames = [];
        $consts = [];
        $inConstBlock = false;
        for ($forms = $list; $forms instanceof PersistentListInterface; $forms = $forms->cdr()) {
            $first = $forms->first();

            if ($this->isConstMarker($first)) {
                $inConstBlock = true;
                continue;
            }

            if (!$first instanceof PersistentListInterface) {
                throw AnalyzerException::withLocation('Methods in definterface must be lists', $list, errorCode: ErrorCode::INTERFACE_ERROR);
            }

            if ($inConstBlock) {
                $consts[] = $this->createConst($first);
                continue;
            }

            $method = $this->createDefInterfaceMethod($first);
            // PHP method names are case-insensitive, and a method has one signature.
            $methodKey = strtolower($method->getName()->getName());
            if (isset($methodNames[$methodKey])) {
                throw AnalyzerException::withLocation(
                    sprintf(
                        'definterface declares method %s more than once. A PHP method has one signature: give each arity its own name.',
                        $method->getName()->getName(),
                    ),
                    $first,
                    errorCode: ErrorCode::INTERFACE_ERROR,
                );
            }

            $methodNames[$methodKey] = true;
            $methods[] = $method;
        }

        return [$methods, $consts];
    }

    private function isConstMarker(mixed $form): bool
    {
        return $form instanceof Keyword
            && $form->getNamespace() === 'php'
            && $form->getName() === 'const';
    }

    /**
     * @param PersistentListInterface<mixed> $const
     */
    private function createConst(PersistentListInterface $const): PhpClassConst
    {
        $name = $const->get(0);
        if (!$name instanceof Symbol) {
            throw AnalyzerException::withLocation('A :php/const name must be a symbol', $const, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        ReservedDeclarationName::assertConstant($name);

        if (count($const) !== 2) {
            throw AnalyzerException::withLocation('A :php/const must be (NAME value)', $const, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        $value = $const->get(1);
        if (!is_int($value) && !is_float($value) && !is_string($value) && !is_bool($value) && $value !== null) {
            throw AnalyzerException::withLocation('A :php/const value must be an int, float, string, bool or nil', $const, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        return new PhpClassConst(TagCanonicalizer::symbol($name, $this->analyzer), $value);
    }

    /**
     * @param PersistentListInterface<mixed> $method
     */
    private function createDefInterfaceMethod(PersistentListInterface $method): DefInterfaceMethod
    {
        $name = $method->get(0);
        if (!$name instanceof Symbol) {
            throw AnalyzerException::withLocation('Method names must be symbols', $method, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        // Read the count first: `get()` on a short list throws an out-of-bounds
        // error the user cannot act on, instead of naming the method form.
        $arguments = count($method) > 1 ? $method->get(1) : null;
        if (!$arguments instanceof PersistentVectorInterface) {
            throw AnalyzerException::withLocation('Method arguments must be vectors', $method, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        if (count($arguments) === 0) {
            throw AnalyzerException::withLocation(
                sprintf('Method %s must take at least the this parameter', $name->getName()),
                $method,
                errorCode: ErrorCode::INTERFACE_ERROR,
            );
        }

        $argumentSymbols = [];
        $argumentNames = [];
        foreach ($arguments as $argument) {
            if (!$argument instanceof Symbol) {
                throw AnalyzerException::withLocation('A method argument must be symbol', $arguments, errorCode: ErrorCode::INTERFACE_ERROR);
            }

            if (isset($argumentNames[$argument->getName()])) {
                throw AnalyzerException::withLocation(
                    sprintf('Method %s declares parameter %s more than once', $name->getName(), $argument->getName()),
                    $argument,
                    errorCode: ErrorCode::INTERFACE_ERROR,
                );
            }

            $argumentNames[$argument->getName()] = true;
            $argumentSymbol = TagCanonicalizer::symbol(ExpandedTagFilter::interfaceArgument($argument, $arguments, $this->analyzer), $this->analyzer);
            TypeTagGuard::assertSymbol($argumentSymbol, $this->analyzer);
            $argumentSymbols[] = $argumentSymbol;
        }

        if (count($method) > 2 && !is_string($method->get(2))) {
            throw AnalyzerException::withLocation('Method comments must be strings', $method, errorCode: ErrorCode::INTERFACE_ERROR);
        }

        $methodName = TagCanonicalizer::symbol(ExpandedTagFilter::interfaceMethodName($name, $method, $this->analyzer), $this->analyzer);
        TypeTagGuard::assertSymbol($methodName, $this->analyzer);

        return new DefInterfaceMethod(
            $methodName,
            $argumentSymbols,
        );
    }
}
