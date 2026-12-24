<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Analyzer\ReferCheckScope;
use Phel\Compiler\Domain\Diagnostic\CompilerWarnings;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Keyword;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;

use function in_array;
use function sprintf;

/**
 * A list in an `ns` form that is no clause of it. An unknown keyword is an
 * error. `(require ...)` without the colon was passed over since the first
 * release, so it gets a warning: the program goes on without the namespace.
 *
 * @internal
 */
final class UnknownNsClause
{
    private const array CLAUSES = ['require', 'use', 'require-file', 'refer-clojure'];

    /**
     * @param PersistentListInterface<mixed> $clause
     */
    public static function report(PersistentListInterface $clause): void
    {
        $head = $clause->first();
        if ($head instanceof Keyword) {
            throw AnalyzerException::withLocation(
                sprintf("Unexpected keyword %s encountered in 'ns. Expected :use, :require or :refer-clojure.", $head->getName()),
                $head,
            );
        }

        $location = $clause->getStartLocation();
        if (!$location instanceof SourceLocation || ReferCheckScope::isSuspended()) {
            // A scan that reads only the `ns` form; the compile that follows warns.
            return;
        }

        $name = $head instanceof Symbol ? $head->getName() : '';
        if ($name === 'comment') {
            return;
        }

        CompilerWarnings::warnOnceForSource(
            $location->getFile(),
            'ns-clause/' . $location->getLine() . '/' . $name,
            sprintf(
                '%s in the ns form does nothing (at %s:%d). %s',
                $name === '' ? 'A list' : '(' . $name . ' ...)',
                $location->getFile(),
                $location->getLine(),
                in_array($name, self::CLAUSES, true)
                    ? sprintf('Write (:%s ...), with a colon.', $name)
                    : 'A clause starts with :require, :use or :refer-clojure.',
            ),
        );
    }
}
