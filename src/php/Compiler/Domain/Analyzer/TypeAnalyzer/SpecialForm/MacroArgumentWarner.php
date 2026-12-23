<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\GlobalVarNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

use function is_string;
use function sprintf;

/**
 * Tells about `(apply or xs)`. The value of a macro is the function that writes
 * its code, so the call runs and gives nonsense: `(reduce and [true false])` is
 * `true`. Clojure refuses it.
 *
 * The body of a macro can call another one that way, `(apply when &form &env xs)`.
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

    /**
     * @param mixed              $fn   the head of the call, or the name of it
     * @param list<AbstractNode> $args
     */
    public static function warn(mixed $fn, array $args, NodeEnvironmentInterface $env): void
    {
        foreach ($args as $arg) {
            if ($arg instanceof GlobalVarNode && $arg->isMacro() && !$env->hasLocal(Symbol::create('&form'))) {
                self::warnAbout($arg, $fn instanceof Symbol ? $fn->getName() : (is_string($fn) ? $fn : 'the call'));
            }
        }
    }

    private static function warnAbout(GlobalVarNode $macro, string $fn): void
    {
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

}
