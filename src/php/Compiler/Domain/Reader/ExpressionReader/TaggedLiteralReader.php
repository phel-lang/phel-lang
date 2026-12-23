<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader\ExpressionReader;

use Phel;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Compiler\Domain\Reader\ReaderInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Lang\TagHandlerException;
use Phel\Lang\TagHandlers\BuiltinTagHandlers;
use Phel\Lang\TagRegistry;
use Phel\Shared\Parser\Node\ListNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TaggedLiteralNode;
use Phel\Shared\Parser\Node\Token;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Throwable;

use function implode;
use function sprintf;

/**
 * Dispatches tagged literals (e.g. `#uuid`, `#inst`, `#regex`, `#php`).
 *
 * `#php` stays hard-wired here because it inspects the token type of the
 * following form (vector/map) before reading. Every other tag is resolved
 * via the global `TagRegistry`, which hosts both the built-in handlers
 * (`#uuid`, `#inst`, `#regex`) and any user-registered handlers added at
 * runtime through `(register-tag ...)`.
 *
 * @internal
 */
final readonly class TaggedLiteralReader
{
    /**
     * @param bool $takesUnknownTags for an editor, which reads a file whose `(register-tag ...)` nobody evaluated:
     *                               an unknown tag stands for the form behind it
     */
    public function __construct(
        private ReaderInterface $reader,
        private bool $takesUnknownTags = false,
    ) {}

    /**
     * @throws ReaderException
     */
    public function read(TaggedLiteralNode $node, NodeInterface $root): mixed
    {
        $tag = $node->getTag();

        if ($tag === 'php') {
            return $this->readPhp($node, $root);
        }

        $registry = TagRegistry::getInstance();
        $handler = $registry->get($tag);

        if ($handler === null) {
            $defaultHandler = $registry->getDefaultHandler();
            if ($defaultHandler === null && $this->takesUnknownTags) {
                return $this->reader->readExpression($node->getForm(), $root);
            }

            if ($defaultHandler === null) {
                throw ReaderException::forNode($node, $root, $this->unknownTagMessage($tag, $registry));
            }

            $handler = static fn(mixed $form): mixed => $defaultHandler(Symbol::create($tag), $form);
        }

        $formValue = $this->reader->readExpression($node->getForm(), $root);

        try {
            return $handler($formValue);
        } catch (TagHandlerException $e) {
            throw ReaderException::forNode($node, $root, $e->getMessage(), $e);
        } catch (Throwable $e) {
            throw ReaderException::forNode($node, $root, sprintf(
                "Tagged-literal handler for '#%s' threw an error: %s",
                $tag,
                $e->getMessage(),
            ), $e);
        }
    }

    private function unknownTagMessage(string $tag, TagRegistry $registry): string
    {
        $list = '#' . implode(', #', $registry->allTags(BuiltinTagHandlers::RESERVED));

        return sprintf(
            "Unknown tagged literal '#%s'. Registered tags: %s. Use `(register-tag \"%s\" f)` to register a handler, or ensure the literal only appears inside a non-selected reader-conditional branch (e.g. :clj, :jank).",
            $tag,
            $list,
            $tag,
        );
    }

    /**
     * @throws ReaderException
     *
     * @return PersistentListInterface<mixed>
     */
    private function readPhp(TaggedLiteralNode $node, NodeInterface $root): PersistentListInterface
    {
        $form = $node->getForm();

        if (!$form instanceof ListNode) {
            throw ReaderException::forNode(
                $node,
                $root,
                '#php expects a vector literal [..] or a map literal {..}.',
            );
        }

        $tokenType = $form->getTokenType();
        if ($tokenType === Token::T_OPEN_BRACKET) {
            return $this->buildCall($node, 'php-indexed-array', $form);
        }

        if ($tokenType === Token::T_OPEN_BRACE) {
            return $this->buildCall($node, 'php-associative-array', $form, stringifyKeywordKeys: true);
        }

        throw ReaderException::forNode(
            $node,
            $root,
            '#php expects a vector literal [..] or a map literal {..}.',
        );
    }

    /**
     * @throws ReaderException
     *
     * @return PersistentListInterface<mixed>
     */
    private function buildCall(
        TaggedLiteralNode $node,
        string $fnName,
        ListNode $form,
        bool $stringifyKeywordKeys = false,
    ): PersistentListInterface {
        $elements = [Symbol::create($fnName)->setStartLocation($node->getStartLocation())];
        $isKey = $stringifyKeywordKeys;

        foreach ($form->getChildren() as $child) {
            if ($child instanceof TriviaNodeInterface) {
                continue;
            }

            $value = $this->reader->readExpression($child, $node);
            $elements[] = $isKey && $value instanceof Keyword ? $value->getFullName() : $value;

            if ($stringifyKeywordKeys) {
                $isKey = !$isKey;
            }
        }

        return Phel::list($elements)
            ->setStartLocation($node->getStartLocation())
            ->setEndLocation($node->getEndLocation());
    }
}
