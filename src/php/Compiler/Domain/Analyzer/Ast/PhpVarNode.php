<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironment;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\SourceLocation;

use function in_array;
use function is_callable;
use function ltrim;
use function sprintf;
use function str_contains;
use function str_replace;

/**
 * @internal
 */
final class PhpVarNode extends AbstractNode
{
    public const array INFIX_OPERATORS = [
        '+',
        '-',
        '*',
        '.',
        '/',
        '%',
        '=',
        '=&',
        '<',
        '>',
        '<=',
        '>=',
        '<=>',
        '===',
        '==',
        '!=',
        '!==',
        'instanceof',
        '|',
        '&',
        '**',
        '^',
        '<<',
        '>>',
        'and',
        'or',
        'xor',
    ];

    private const array PREFIX_OPERATORS = ['!', '~'];

    private const array CALLABLE_KEYWORDS = [
        'array',
        'die',
        'empty',
        'echo',
        'print',
        'isset',
    ];

    public function __construct(
        NodeEnvironmentInterface $env,
        private readonly string $name,
        ?SourceLocation $sourceLocation = null,
    ) {
        parent::__construct($env, $sourceLocation);
    }

    public static function withReturnContext(string $name, ?SourceLocation $sourceLocation = null): self
    {
        $returnEnv = NodeEnvironment::empty()
            ->withReturnContext();

        return new self($returnEnv, $name, $sourceLocation);
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Fully qualified PHP name for emission. Backslash, dot, and forward
     * slash are interchangeable namespace separators in the source name; a
     * leading `\` ensures resolution against the root namespace regardless
     * of the surrounding `namespace ...;` declaration in emitted PHP.
     */
    public function getAbsoluteName(): string
    {
        if (!$this->isNamespaced()) {
            return $this->name;
        }

        $normalized = str_replace(['/', '.'], '\\', $this->name);

        return '\\' . ltrim($normalized, '\\');
    }

    public function isInfix(): bool
    {
        return in_array($this->name, self::INFIX_OPERATORS, true);
    }

    /**
     * The operator as a function, `(reduce php/* xs)`, or null for any other
     * name. It works from the left, as `reduce` does, also for `**`.
     */
    public function operatorAsFunction(): ?string
    {
        if (in_array($this->name, self::PREFIX_OPERATORS, true)) {
            return sprintf('(static fn($a) => %s$a)', $this->name);
        }

        if (!$this->isInfix()) {
            return null;
        }

        $fold = sprintf('\array_reduce(\array_slice($args, 1), static fn($a, $b) => ($a %s $b), $args[0] ?? null)', $this->name);

        if ($this->name === '-') {
            return sprintf('(static fn(...$args) => \count($args) === 1 ? -$args[0] : %s)', $fold);
        }

        // `.` and `+` convert a single argument: `(apply php/. [5])` is "5".
        return in_array($this->name, ['.', '+'], true)
            ? sprintf('(static fn(...$args) => \count($args) === 1 ? null %s $args[0] : %s)', $this->name, $fold)
            : sprintf('(static fn(...$args) => %s)', $fold);
    }

    public function isCallable(): bool
    {
        return is_callable($this->getAbsoluteName())
            || in_array($this->name, self::CALLABLE_KEYWORDS, true);
    }

    private function isNamespaced(): bool
    {
        if (str_contains($this->name, '\\')) {
            return true;
        }

        // `.` and `/` are also infix PHP operators (string concat / division);
        // a single-token infix is never a namespaced reference.
        if ($this->isInfix()) {
            return false;
        }

        return str_contains($this->name, '.') || str_contains($this->name, '/');
    }
}
