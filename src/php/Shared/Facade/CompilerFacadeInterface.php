<?php

declare(strict_types=1);

namespace Phel\Shared\Facade;

use Generator;
use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Lexer\TokenStream;
use Phel\Compiler\Domain\Parser\Exceptions\UnexpectedParserException;
use Phel\Compiler\Domain\Parser\Exceptions\UnfinishedParserException;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\TypeInterface;
use Phel\Shared\CompileOptions;
use Phel\Shared\CompilerConstants;
use Phel\Shared\EmitterResult;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\FileException;
use Phel\Shared\Parser\Node\FileNode;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\ReaderResult;

/**
 * `DeprecationRecord` is declared here rather than beside either producer: the
 * compiler records it (`EmitterResult::getDeprecations()`) and Build's cache
 * index stores and replays it, and neither module may import the other's
 * `Domain`. Same reason `SerializedNamespaceEnvironment` lives here.
 *
 * @phpstan-type SerializedSymbol array{ns: ?string, name: string}
 * @phpstan-type SerializedUseAlias array{ns: ?string, name: string, default_alias?: bool}
 * @phpstan-type CoreRestriction array{only: list<string>|null, exclude: list<string>}
 * @phpstan-type SerializedNamespaceEnvironment array{
 *     refers: array<string, SerializedSymbol>,
 *     require_aliases: array<string, SerializedSymbol>,
 *     use_aliases: array<string, SerializedUseAlias>,
 *     core_restriction?: CoreRestriction|null,
 *     interfaces?: list<string>,
 * }
 * @phpstan-type DeprecationRecord array{message: string, announced: bool}
 */
interface CompilerFacadeInterface
{
    /**
     * @throws AnalyzerException
     */
    public function analyze(mixed $x, NodeEnvironmentInterface $env): AbstractNode;

    /**
     * Evaluates all expression in the given phel code. Returns the result
     * of the last expression.
     *
     * @throws CompilerException|UnfinishedParserException
     *
     * @return mixed The result of the executed code
     */
    public function eval(string $phelCode, CompileOptions $compileOptions): mixed;

    /**
     * Evaluates a Phel form. Non-Phel objects (e.g. closures) are returned
     * as-is, matching Clojure's self-evaluating semantics.
     *
     * @throws CompilerException
     *
     * @return mixed The evaluated result
     */
    public function evalForm(mixed $form, CompileOptions $compileOptions): mixed;

    /**
     * Compiles the given phel code to PHP code.
     *
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function compile(string $phelCode, CompileOptions $compileOptions): EmitterResult;

    /**
     * Compiles the given phel code to PHP code suitable for caching.
     * Uses statement emit mode (no require_once statements for dependencies).
     *
     * @throws CompilerException
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function compileForCache(string $phelCode, CompileOptions $compileOptions): EmitterResult;

    /**
     * @throws LexerValueException
     */
    public function lexString(string $code, string $source = CompilerConstants::DEFAULT_SOURCE, bool $withLocation = true, int $startingLine = 1): TokenStream;

    /**
     * @throws UnexpectedParserException
     * @throws UnfinishedParserException
     */
    public function parseNext(TokenStream $tokenStream): ?NodeInterface;

    /**
     * @throws ReaderException
     */
    public function read(NodeInterface $parseTree): ReaderResult;

    /**
     * Rejects `php/new`, `php/->`, `php/::` and `set-var` written in a form
     * the reader returned, as `phel run` and `phel eval` do (#3456).
     *
     * @throws AnalyzerException
     */
    public function rejectSupersededForms(mixed $form): void;

    /**
     * Streams the top-level forms of a source buffer through lex -> parse ->
     * read, never throwing: a parse failure ends the stream, a read failure
     * skips that form, and everything already yielded stays valid.
     *
     * For tooling that inspects source it does not control (linting, indexing,
     * completion) and must keep working while the buffer is mid-edit. Callers
     * that need the failures reported must drive {@see self::lexString()},
     * {@see self::parseNext()} and {@see self::read()} themselves.
     *
     * Nobody evaluated the `ns` form, so the aliases are unknown: `::s/key` has
     * the namespace `:s`, which no other keyword has.
     *
     * `Generator::getReturn()` is `true` when something was dropped, so a
     * caller can tell a buffer with nothing to report from one nobody could
     * read (#3292).
     *
     * @return Generator<int, bool|float|int|string|TypeInterface|null, mixed, bool>
     */
    public function readFormsBestEffort(string $code, string $source = CompilerConstants::DEFAULT_SOURCE): Generator;

    /**
     * Like {@see self::readFormsBestEffort()}, for a source that somebody is
     * typing: behind a form that cannot be parsed it goes on at the next line
     * that starts with `(`, so a missing bracket hides one form and not the rest
     * of the file. A linter would report the uses of the hidden one, so it wants
     * the other method.
     *
     * `Generator::getReturn()` is the line of the first form that could not be
     * read. Behind it, what looks like a string can be code.
     *
     * @return Generator<int, bool|float|int|string|TypeInterface|null, mixed, ?int>
     */
    public function readFormsWithGaps(string $code, string $source = CompilerConstants::DEFAULT_SOURCE): Generator;

    /**
     * @throws UnexpectedParserException
     * @throws UnfinishedParserException
     */
    public function parseAll(TokenStream $tokenStream): FileNode;

    public function encodeNs(string $namespace): string;

    public function hasBalancedParentheses(string $code): bool;

    /**
     * Ensures the GlobalEnvironment is initialized.
     * If already initialized, returns without action.
     * If not, initializes a new one (which clears the Phel registry).
     */
    public function initializeGlobalEnvironment(): void;

    /**
     * @param list<string> $retainedNamespaces
     */
    public function forgetProjectNamespaces(array $retainedNamespaces): void;

    public function resetGlobalEnvironment(): void;

    /**
     * True when a GlobalEnvironment singleton has been bootstrapped.
     * Cross-module callers use this to decide whether to snapshot the
     * env before a transient operation that might replace it.
     */
    public function isGlobalEnvironmentInitialized(): bool;

    /**
     * Returns the current GlobalEnvironment, auto-creating a throwaway one
     * if none has been initialized. Use this when downstream code only
     * reads state (e.g. `getNs()`, definition lookups).
     */
    public function getGlobalEnvironment(): GlobalEnvironmentInterface;

    /**
     * Clears the Phel registry and installs a fresh GlobalEnvironment.
     * Used by tooling that needs to load namespaces in isolation and then
     * restore the previous env via {@see self::setGlobalEnvironment()}.
     */
    public function initializeNewGlobalEnvironment(): GlobalEnvironmentInterface;

    /**
     * Replace the GlobalEnvironment singleton with a previously captured
     * instance. Pairs with {@see self::initializeNewGlobalEnvironment()}
     * for transient snapshot/restore workflows.
     */
    public function setGlobalEnvironment(GlobalEnvironmentInterface $env): void;

    /**
     * Toggle line-by-line PHP execution tracing for compiled Phel code.
     * Used by `phel run --debug=<filter>`; idempotent on repeated enables.
     */
    public function enableDebugLineTap(?string $phelFileFilter = null, string $logPath = './phel-debug.log'): void;

    public function disableDebugLineTap(): void;

    /**
     * Expands a macro form once. Returns the expanded Phel form,
     * or the original form unchanged if it is not a macro call.
     */
    public function macroexpand1(TypeInterface|string|float|int|bool|null $form): TypeInterface|string|float|int|bool|null;

    /**
     * Repeatedly expands a macro form until it is no longer a macro call.
     * Returns the fully expanded Phel form.
     */
    public function macroexpand(TypeInterface|string|float|int|bool|null $form): TypeInterface|string|float|int|bool|null;

    /**
     * Extracts the current GlobalEnvironment state for a namespace
     * in a serializable plain-array format.
     *
     * @return SerializedNamespaceEnvironment
     */
    public function getNamespaceEnvironmentData(string $namespace): array;

    /**
     * Restores GlobalEnvironment state for a namespace from
     * previously serialized environment data.
     *
     * @param SerializedNamespaceEnvironment $envData
     */
    public function restoreNamespaceEnvironmentData(string $namespace, array $envData): void;

    /**
     * A fresh analyzer environment, for callers that hand a form to
     * {@see self::analyze()} without one of their own.
     *
     * The environment is a compiler-internal type, so building it means
     * importing `Compiler\Domain` from outside the module. Consumers ask for
     * one here instead (#3048).
     */
    public function emptyNodeEnvironment(): NodeEnvironmentInterface;

    /**
     * Turns the compiler's deprecation notices on for the rest of the process.
     *
     * The switch itself lives in `Compiler\Domain\Deprecation`; this is how a
     * CLI flag reaches it without importing it (#3048).
     */
    public function enableDeprecationWarnings(): void;

    /**
     * Whether a compile in this process raises deprecation notices: the
     * `warn-deprecations` config key, `PHEL_WARN_DEPRECATIONS` or the
     * `--warn-deprecations` flag turned them on.
     */
    public function deprecationWarningsEnabled(): bool;

    /**
     * Raise the deprecation notices an earlier compile of a source recorded
     * (`EmitterResult::getDeprecations()`), each by its own rule: an announced
     * one always, the rest only when the notices are enabled. This is how a
     * compiled-code cache hit reports what the cold compile did (#3222).
     *
     * @param list<DeprecationRecord> $records
     */
    public function replayDeprecations(array $records): void;

    /**
     * Run `$work` with every deprecation notice held back: not raised, not
     * recorded, and not counted as reported. For reading a source without
     * compiling it, so its notices stay with the compile of that source
     * (#3381).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withoutDeprecations(callable $work): mixed;

    /**
     * Run `$work` without checking that each `:refer` names a definition of
     * its namespace. For reading a file's `ns` form before its dependencies
     * load, when a namespace can hold a few entries without being loaded.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function withoutReferChecks(callable $work): mixed;

    /**
     * The "did you mean" candidates for `$typed`, most relevant first, as the
     * analyzer ranks them for an unresolved symbol. Empty when nothing is close.
     *
     * @param list<string> $candidates
     *
     * @return list<string>
     */
    public function findSimilarNames(string $typed, array $candidates): array;
}
