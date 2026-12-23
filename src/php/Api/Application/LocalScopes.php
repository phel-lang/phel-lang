<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Api\Domain\BindingStep;
use Phel\Api\Domain\BindingStepKind;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lang\Symbol;
use SplObjectStorage;

/**
 * The locals of a file: which symbols use or bind one, and where it is bound.
 *
 * A macro of the project that binds names is an ordinary call here, so what it
 * binds is no local.
 *
 * @internal
 */
final readonly class LocalScopes
{
    /** @var SplObjectStorage<Symbol, Symbol> */
    private SplObjectStorage $bindings;

    private function __construct()
    {
        $this->bindings = new SplObjectStorage();
    }

    /**
     * @param iterable<mixed> $forms
     */
    public static function of(iterable $forms): self
    {
        $scopes = new self();
        foreach ($forms as $form) {
            $scopes->read($form, []);
        }

        return $scopes;
    }

    /**
     * The symbol that binds a local, for each use of it and for itself; null for any other name.
     */
    public function bindingOf(Symbol $symbol): ?Symbol
    {
        return $this->bindings->offsetExists($symbol) ? $this->bindings[$symbol] : null;
    }

    /**
     * @return list<Symbol> the uses and the bindings of all locals
     */
    public function symbols(): array
    {
        return iterator_to_array($this->bindings, false);
    }

    /**
     * @param array<string, Symbol> $scope
     */
    private function read(mixed $form, array $scope): void
    {
        $this->readMetadata($form, $scope);
        if ($form instanceof Symbol) {
            $binding = $form->getNamespace() === null ? $scope[$form->getName()] ?? null : null;
            if ($binding instanceof Symbol) {
                $this->bindings[$form] = $binding;
            }
        } elseif ($form instanceof PersistentListInterface && ($steps = BindingForms::stepsOf($form)) !== null) {
            $this->follow($steps, $scope);
        } elseif ($form instanceof PersistentMapInterface) {
            foreach ($form as $key => $value) {
                $this->read($key, $scope);
                $this->read($value, $scope);
            }
        } elseif ($form instanceof PersistentListInterface
            || $form instanceof PersistentVectorInterface
            || $form instanceof PersistentHashSetInterface
        ) {
            foreach ($form as $part) {
                $this->read($part, $scope);
            }
        }
    }

    /**
     * @param array<string, Symbol> $scope
     */
    private function readMetadata(mixed $form, array $scope): void
    {
        $metadata = MetadataForm::of($form);
        if ($metadata instanceof PersistentMapInterface) {
            $this->read($metadata, $scope);
        }
    }

    /**
     * @param list<BindingStep>     $steps
     * @param array<string, Symbol> $scope
     */
    private function follow(array $steps, array $scope): void
    {
        foreach ($steps as $step) {
            if ($step->kind === BindingStepKind::Reads) {
                $this->read($step->form, $scope);
            } elseif ($step->kind === BindingStepKind::Scope) {
                $this->follow($step->steps, $scope);
            } elseif ($step->form instanceof Symbol) {
                $this->readMetadata($step->form, $scope);
                $this->bindings[$step->form] = $step->form;
                $scope[$step->form->getName()] = $step->form;
            }
        }
    }
}
