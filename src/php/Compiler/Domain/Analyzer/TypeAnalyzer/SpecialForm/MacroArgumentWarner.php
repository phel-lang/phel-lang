<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Lang\SourceLocation;
use Phel\Shared\CompilerConstants;

use function count;
use function sprintf;

/**
 * Tells about `(apply or xs)`. The value of a macro is the function that writes
 * its code, so the call runs and gives nonsense: `(reduce and [true false])` is
 * `true`. Clojure refuses it.
 *
 * Only where the callee calls its argument for sure. A macro can be handed on
 * for a good reason: `(fn? m)`, `(expansion-of m 1)`, or `(apply m form env xs)`,
 * which is the right way to call one.
 *
 * @internal
 */
final class MacroArgumentWarner
{
    /** What people mean by the two macros that everybody takes for functions. */
    private const array INSTEAD = [
        'and' => '(every? identity xs)',
        'or' => '(some identity xs)',
    ];

    private const string APPLY = 'apply';

    /** The functions of `phel.core` that call an argument, with its place. */
    private const array CALLED = [
        self::APPLY => 0, 'partial' => 0, 'comp' => 0, 'complement' => 0, 'juxt' => 0,
        'map' => 0, 'mapv' => 0, 'mapcat' => 0, 'map-indexed' => 0, 'keep' => 0, 'keep-indexed' => 0,
        'filter' => 0, 'filterv' => 0, 'remove' => 0, 'take-while' => 0, 'drop-while' => 0,
        'reduce' => 0, 'reduce-kv' => 0, 'reductions' => 0,
        'some' => 0, 'every?' => 0, 'not-any?' => 0, 'not-every?' => 0,
        'swap!' => 1, 'update' => 2, 'update-in' => 2,
    ];

    /**
     * @param list<AbstractNode> $args
     */
    public static function warnForCall(AbstractNode $fn, array $args): void
    {
        if ($fn instanceof GlobalVarNode && $fn->getNamespace() === CompilerConstants::PHEL_CORE_NAMESPACE) {
            self::warn($fn->getName()->getName(), $args);
        }
    }

    /**
     * @param list<AbstractNode> $args the macro or function first
     */
    public static function warnForApply(array $args): void
    {
        self::warn(self::APPLY, $args);
    }

    /**
     * @param list<AbstractNode> $args
     */
    private static function warn(string $fn, array $args): void
    {
        $macro = $args[self::CALLED[$fn] ?? -1] ?? null;
        if (!$macro instanceof GlobalVarNode || !$macro->isMacro() || self::passesFormAndEnv($fn, $args)) {
            return;
        }

        $location = $macro->getName()->getStartLocation() ?? $macro->getStartSourceLocation();
        if (!$location instanceof SourceLocation) {
            return;
        }

        $name = $macro->getName()->getName();
        CompilerWarnings::warnOnceForSource(
            $location->getFile(),
            sprintf('macro-argument/%d/%s', $location->getLine(), $name),
            sprintf(
                '%1$s is a macro, so %2$s gets the function that writes its code and not one that computes %1$s (at %3$s:%4$d). Wrap it: #(%1$s %%1 %%2)%5$s',
                $name,
                $fn,
                $location->getFile(),
                $location->getLine(),
                isset(self::INSTEAD[$name]) ? ', or use ' . self::INSTEAD[$name] : '',
            ),
        );
    }

    /**
     * `(apply m form env xs)` and `(partial m form env)`.
     *
     * @param list<AbstractNode> $args
     */
    private static function passesFormAndEnv(string $fn, array $args): bool
    {
        return ($fn === self::APPLY && count($args) >= 4) || ($fn === 'partial' && count($args) >= 3);
    }
}
