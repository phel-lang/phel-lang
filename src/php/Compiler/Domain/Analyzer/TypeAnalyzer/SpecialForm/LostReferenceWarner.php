<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Ast\MultiFnNode;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Lang\SourceLocation;

use function sprintf;

/**
 * Tells about a `^:by-ref` parameter that does nothing, because another arity
 * takes the argument at its place by value: PHP refuses a literal for a
 * reference, so the calls of that arity would stop.
 *
 * @internal
 */
final class LostReferenceWarner
{
    public static function warn(MultiFnNode $node): void
    {
        foreach ($node->getLostReferences() as $param) {
            $location = $param->getStartLocation();
            if (!$location instanceof SourceLocation) {
                continue;
            }

            CompilerWarnings::warnOnceForSource(
                $location->getFile(),
                sprintf('by-ref/%d/%s', $location->getLine(), $param->getName()),
                sprintf(
                    'Writes to the ^:by-ref parameter %s are lost (at %s:%d): another arity takes the '
                    . 'argument at its place by value. Mark the parameter there ^:by-ref, too.',
                    $param->getName(),
                    $location->getFile(),
                    $location->getLine(),
                ),
            );
        }
    }
}
