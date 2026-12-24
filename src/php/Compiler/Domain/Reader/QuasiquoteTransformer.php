<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader;

use Phel;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Reader\Exceptions\SpliceNotInListException;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentList;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVector;
use Phel\Lang\Keyword;
use Phel\Lang\MetaInterface;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompilerConstants;

use function array_any;
use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_object;
use function is_string;
use function str_ends_with;
use function substr;

/**
 * @internal
 */
final readonly class QuasiquoteTransformer implements QuasiquoteTransformerInterface
{
    public function __construct(
        private GlobalEnvironmentInterface $env,
    ) {}

    /**
     * @throws SpliceNotInListException
     */
    public function transform(TypeInterface|string|float|int|bool|null $form): TypeInterface|string|float|int|bool|null
    {
        $context = new GensymContext();

        return $this->doTransform($form, $context);
    }

    /**
     * @throws SpliceNotInListException
     */
    private function doTransform(TypeInterface|string|float|int|bool|null $form, GensymContext $context): TypeInterface|string|float|int|bool|null
    {
        if ($this->isUnquote($form)) {
            /** @var PersistentList<mixed> $unquoteForm */
            $unquoteForm = $form;
            /** @var bool|float|int|string|TypeInterface|null $unquoted */
            $unquoted = $unquoteForm->get(1);

            return $unquoted;
        }

        if ($this->isUnquoteSplicing($form)) {
            throw new SpliceNotInListException();
        }

        $result = $this->transformWithoutMeta($form, $context);
        if (!$form instanceof MetaInterface) {
            return $result;
        }

        $meta = $form->getMeta();

        return $meta instanceof PersistentMapInterface && count($meta) > 0
            ? $this->withMeta($result, $meta, $context, $form->getStartLocation()?->getFile() ?? '')
            : $result;
    }

    /**
     * @throws SpliceNotInListException
     */
    private function transformWithoutMeta(TypeInterface|string|float|int|bool|null $form, GensymContext $context): TypeInterface|string|float|int|bool|null
    {
        if ($form instanceof PersistentList && count($form) > 0) {
            return $this->createFromPersistentList($form, $context);
        }

        if ($form instanceof PersistentVector && count($form) > 0) {
            return $this->createFromPersistentVector($form, $context);
        }

        if ($form instanceof PersistentMapInterface && count($form) > 0) {
            return $this->createFromMap($form, $context);
        }

        if ($form instanceof PersistentHashSetInterface && count($form) > 0) {
            return $this->createFromSet($form, $context);
        }

        if ($this->isLiteral($form)) {
            return $form;
        }

        return $this->createOtherwise($form, $context);
    }

    /**
     * As in Clojure, the metadata is part of the template: an unquote in it is
     * evaluated and a symbol is qualified. A tag stays a tag, since `int` names
     * a type there and not the function.
     *
     * @param PersistentMapInterface<mixed, mixed> $meta
     *
     * @throws SpliceNotInListException
     *
     * @return PersistentListInterface<mixed>
     */
    private function withMeta(TypeInterface|string|float|int|bool|null $form, PersistentMapInterface $meta, GensymContext $context, string $file): PersistentListInterface
    {
        $tagKey = Keyword::create('tag');
        $tag = $meta->find($tagKey);
        if ($tag !== null && !$this->holdsUnquote($tag)) {
            $meta = $meta->put($tagKey, Phel::list([
                Symbol::create(Symbol::NAME_UNQUOTE),
                Phel::list([Symbol::create(Symbol::NAME_QUOTE), new TemplateTag($this->env, $context, $file)->resolve($tag)]),
            ]));
        }

        return Phel::list([
            Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, 'with-meta'),
            $form,
            $this->doTransform($meta, $context),
        ]);
    }

    private function holdsUnquote(mixed $form): bool
    {
        if (!$form instanceof PersistentListInterface && !$form instanceof PersistentVector) {
            return false;
        }

        return $this->isCallOf(Symbol::NAME_UNQUOTE, $form)
            || $this->isCallOf(Symbol::NAME_UNQUOTE_SPLICING, $form)
            || array_any($form->toArray(), $this->holdsUnquote(...));
    }

    private function isUnquote(mixed $form): bool
    {
        return $this->isCallOf(Symbol::NAME_UNQUOTE, $form);
    }

    private function isUnquoteSplicing(mixed $form): bool
    {
        return $this->isCallOf(Symbol::NAME_UNQUOTE_SPLICING, $form);
    }

    private function isCallOf(string $name, mixed $form): bool
    {
        $head = $form instanceof PersistentListInterface && count($form) > 0 ? $form->get(0) : null;

        return $head instanceof Symbol && $head->getFullName() === $name;
    }

    /**
     * @param PersistentList<mixed> $form
     *
     * @return PersistentListInterface<mixed>
     */
    private function createFromPersistentList(PersistentList $form, GensymContext $context): PersistentListInterface
    {
        return Phel::list([
            (Symbol::create(Symbol::NAME_APPLY))->copyLocationFrom($form),
            (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_LIST))->copyLocationFrom($form),
            Phel::list([
                (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_CONCAT))->copyLocationFrom($form),
                ...$this->expandList($form, $context),
            ])->copyLocationFrom($form),
        ])->copyLocationFrom($form);
    }

    /**
     * @param PersistentVector<mixed> $form
     *
     * @return PersistentListInterface<mixed>
     */
    private function createFromPersistentVector(PersistentVector $form, GensymContext $context): PersistentListInterface
    {
        return Phel::list([
            (Symbol::create(Symbol::NAME_APPLY))->copyLocationFrom($form),
            (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_VECTOR))->copyLocationFrom($form),
            Phel::list([
                (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_CONCAT))->copyLocationFrom($form),
                ...$this->expandList($form, $context),
            ])->copyLocationFrom($form),
        ])->copyLocationFrom($form);
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $form
     *
     * @return PersistentListInterface<mixed>
     */
    private function createFromMap(PersistentMapInterface $form, GensymContext $context): PersistentListInterface
    {
        $kvs = [];
        foreach ($form as $k => $v) {
            $kvs[] = $k;
            $kvs[] = $v;
        }

        return Phel::list([
            (Symbol::create(Symbol::NAME_APPLY))->copyLocationFrom($form),
            (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_MAP))->copyLocationFrom($form),
            Phel::list([
                (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_CONCAT))->copyLocationFrom($form),
                ...$this->expandList($kvs, $context),
            ])->copyLocationFrom($form),
        ])->copyLocationFrom($form);
    }

    /**
     * @param PersistentHashSetInterface<mixed> $form
     *
     * @return PersistentListInterface<mixed>
     */
    private function createFromSet(PersistentHashSetInterface $form, GensymContext $context): PersistentListInterface
    {
        return Phel::list([
            (Symbol::create(Symbol::NAME_APPLY))->copyLocationFrom($form),
            (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, 'hash-set'))->copyLocationFrom($form),
            Phel::list([
                (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_CONCAT))->copyLocationFrom($form),
                ...$this->expandList($form, $context),
            ])->copyLocationFrom($form),
        ])->copyLocationFrom($form);
    }

    /**
     * @param iterable<mixed> $seq
     *
     * @return array<int, mixed>
     */
    private function expandList(iterable $seq, GensymContext $context): array
    {
        $xs = [];
        foreach ($seq as $item) {
            /** @var bool|float|int|object|string|null $item */
            if ($this->isUnquote($item)) {
                /** @var PersistentListInterface<mixed> $item */
                $xs[] = Phel::list([
                    (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_LIST))->copyLocationFrom($item),
                    $item->get(1),
                ])->copyLocationFrom($item);
            } elseif ($this->isUnquoteSplicing($item)) {
                /** @var PersistentListInterface<mixed> $item */
                $xs[] = $item->get(1);
            } elseif (is_object($item) && !$item instanceof TypeInterface) {
                // A value that the reader made, such as `#inst "2024-01-01"`.
                $xs[] = Phel::list([
                    Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_LIST),
                    Phel::list([Symbol::create(Symbol::NAME_QUOTE), $item]),
                ]);
            } else {
                $xs[] = Phel::list([
                    (Symbol::createForNamespace(CompilerConstants::PHEL_CORE_NAMESPACE, Symbol::NAME_LIST))->copyLocationFrom($item),
                    $this->doTransform($item, $context),
                ])->copyLocationFrom($item);
            }
        }

        return $xs;
    }

    /**
     * @param bool|float|int|string|TypeInterface|null $x The form to check
     */
    private function isLiteral(bool|float|int|TypeInterface|string|null $x): bool
    {
        return is_string($x)
            || is_float($x)
            || is_int($x)
            || is_bool($x)
            || !$x instanceof TypeInterface
            || $x instanceof Keyword;
    }

    /**
     * @return PersistentListInterface<mixed>|TypeInterface
     */
    private function createOtherwise(bool|float|int|TypeInterface|string|null $form, GensymContext $context): PersistentListInterface|TypeInterface
    {
        if ($form instanceof Symbol) {
            $name = $form->getFullName();
            if ($this->isAutoGensymSymbol($name)) {

                $base = substr($name, 0, -1) . '__';
                $sym = $context->getSymbolOrCreate($base);

                return Phel::list([
                    (Symbol::create(Symbol::NAME_QUOTE))->copyLocationFrom($form),
                    $sym->copyLocationFrom($form),
                ])->copyLocationFrom($form);
            }

            $node = $this->env->resolve($form, NodeEnvironment::empty());

            if ($node instanceof GlobalVarNode) {
                $form = Symbol::createForNamespace($node->getNamespace(), $form->getName())
                    ->copyLocationFrom($form);
            }
        }

        return Phel::list([
            (Symbol::create(Symbol::NAME_QUOTE))->copyLocationFrom($form),
            // Its metadata comes back in `withMeta()`, evaluated.
            $form instanceof MetaInterface && $form->getMeta() instanceof PersistentMapInterface ? $form->withMeta(null) : $form,
        ])->copyLocationFrom($form);
    }

    private function isAutoGensymSymbol(string $name): bool
    {
        return str_ends_with($name, Symbol::NAME_HASH);
    }
}
