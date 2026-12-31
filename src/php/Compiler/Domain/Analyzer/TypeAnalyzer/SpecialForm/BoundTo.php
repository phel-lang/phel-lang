<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use function str_replace;
use function strrpos;
use function substr;

/**
 * Reads the `"namespace\\name"` string that {@see DefSymbol} puts on the
 * environment of a definition.
 *
 * @internal
 */
final class BoundTo
{
    /**
     * The dot-separated namespace, as in `GlobalVarNode::getNamespace()`, and
     * the bare name. Both are null for an anonymous fn, so a check for a call
     * to itself never fires there.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function split(string $boundTo): array
    {
        $pos = strrpos($boundTo, '\\');
        if ($pos === false) {
            return [null, null];
        }

        $ns = str_replace('\\', '.', substr($boundTo, 0, $pos));
        $name = substr($boundTo, $pos + 1);
        if ($ns === '' || $name === '') {
            return [null, null];
        }

        return [$ns, $name];
    }
}
