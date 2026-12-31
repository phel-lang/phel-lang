<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Environment;

use Closure;
use Phel\Compiler\Domain\Deprecation\DeprecationWarnings;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function class_exists;
use function function_exists;
use function preg_match;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strrpos;
use function substr;
use function ucfirst;

/**
 * Detects `\` used as the namespace separator (e.g. `phel\core/map`,
 * `\Phel\Lang\Foo`) so the codebase can migrate to Clojure-compatible dot
 * syntax ahead of the backslash form being removed.
 *
 * Detection only: the enabled gate, the bundled-stdlib suppression, the
 * per-`(file, symbol)` dedup, and the macro-expansion attribution all belong
 * to {@see DeprecationWarnings}, which is why this class is stateless.
 *
 * Detection reaches call sites and qualified refs through
 * `SymbolResolver::resolve()`, and the namespace forms through their own
 * analyzers: `ns` and `:require` in `NsSymbol`, `in-ns` in `InNsSymbol`,
 * `:use` targets in `UseAliasRegistrar`. Still not
 * reached: `:refer` names, `load`, and a reader macro read as data (#2827).
 *
 * @internal
 */
final class BackslashSeparatorDeprecator
{
    private static ?self $instance = null;

    /**
     * Shared instance. Stateless, so it exists only to spare the analyzer a
     * per-resolution allocation; there is nothing to reset between runs.
     */
    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function maybeWarn(Symbol $symbol): void
    {
        $location = $symbol->getStartLocation();
        if (!$location instanceof SourceLocation) {
            return;
        }

        $this->maybeWarnString($this->rawFullName($symbol), $location);
    }

    /**
     * A name in code, as opposed to one in an `ns` form. With a lower-case
     * first segment, `acme.tools.Box` names a class but reaches neither its
     * members nor a function, so the notice says how (ADR 0015).
     */
    public function maybeWarnReference(Symbol $symbol, string $currentNamespace): void
    {
        $location = $symbol->getStartLocation();
        if (!$location instanceof SourceLocation) {
            return;
        }

        $name = $this->rawFullName($symbol);
        if ($this->containsBackslashSeparator($name)) {
            $this->maybeWarnString($name, $location, fn(): ?string => $this->hostAdvice($symbol, $currentNamespace));
        }
    }

    /**
     * @param (Closure(): ?string)|null $advice runs only for a notice that is shown
     */
    public function maybeWarnString(string $namespace, SourceLocation $location, ?Closure $advice = null): void
    {
        // No `isEnabled()` short-circuit: this one deprecation announces
        // whether or not the flag is on, because it is the one already
        // scheduled for removal at the next major. `announceOnceAtOrigin()`
        // still applies the dedup and the first-party scoping.
        if (!$this->containsBackslashSeparator($namespace)) {
            return;
        }

        DeprecationWarnings::announceOnceAtOrigin(
            $location,
            $namespace,
            fn(string $file, int $line): string => $this->buildMessage($namespace, $file, $line, $advice instanceof Closure ? $advice() : null),
        );
    }

    /**
     * The symbol as written, rather than as displayed.
     *
     * `Symbol::getFullName()` renders through `displayNamespace()`, which
     * rewrites a `\` separator to `.` and only leaves a leading `\` alone. Ask
     * it and a qualified call site (`phel\string/join`) has already been
     * canonicalised, so the separator this class exists to find is gone before
     * it looks: only class FQNs ever warned (#2931). The raw namespace is what
     * the user typed.
     */
    private function rawFullName(Symbol $symbol): string
    {
        $namespace = $symbol->getNamespace();

        if ($namespace === null || $namespace === '') {
            return $symbol->getName();
        }

        return $namespace . '/' . $symbol->getName();
    }

    /**
     * True only when `\` separates two non-empty segments. A leading-only `\`
     * (PHP's global-namespace marker on top-level symbols like
     * `\JSON_UNESCAPED_SLASHES`, `\strlen`, `\DateTimeInterface`) is not a
     * Phel namespace separator and must not warn.
     */
    private function containsBackslashSeparator(string $fullName): bool
    {
        return str_contains(ltrim($fullName, '\\'), '\\');
    }

    private function buildMessage(string $original, string $file, int $line, ?string $advice): string
    {
        return sprintf(
            "Backslash ('\\') namespace separator in symbol '%s' at %s:%d; "
            . '%s. '
            . 'The backslash form will be removed in a future release.',
            $original,
            $file,
            $line,
            $advice ?? sprintf("use dot ('.') instead, e.g. '%s'", $this->suggestion($original)),
        );
    }

    private function hostAdvice(Symbol $symbol, string $currentNamespace): ?string
    {
        $qualifier = (string) $symbol->getNamespace();
        $class = $qualifier === '' ? $symbol->getName() : $qualifier;
        if (preg_match('~^\\\\[a-z_]~', $class) !== 1) {
            return null;
        }

        // Neither check may autoload: a notice must not load a class that the
        // program only names, since its file can fail.
        $phpName = substr($class, 1);
        if ($qualifier === '' && function_exists($phpName) && !class_exists($phpName, false)) {
            return sprintf("write the PHP function as 'php/%s'", $this->suggestion($class));
        }

        $separator = (int) strrpos($phpName, '\\');
        $shortName = substr($phpName, $separator + 1);
        if (substr($phpName, 0, $separator) === new Munge()->encodePhpNs($currentNamespace)) {
            // The `ns` form runs before the file defines the class, so it cannot be imported.
            return $qualifier === '' ? null : sprintf("write '%s/%s'", $shortName, $symbol->getName());
        }

        $alias = ucfirst($shortName);
        $import = sprintf('(:use %s :as %s)', $this->suggestion($class), $alias);

        return $qualifier === ''
            ? sprintf("use dot ('.') instead, e.g. '%s', and import it to reach a member: '%s'", $this->suggestion($class), $import)
            : sprintf("import the class with '%s' and write '%s/%s'", $import, $alias, $symbol->getName());
    }

    private function suggestion(string $original): string
    {
        // Drop the leading backslash from class FQNs and convert all
        // remaining `\` separators to `.` to match Clojure syntax.
        $trimmed = str_starts_with($original, '\\') ? substr($original, 1) : $original;

        return str_replace('\\', '.', $trimmed);
    }
}
