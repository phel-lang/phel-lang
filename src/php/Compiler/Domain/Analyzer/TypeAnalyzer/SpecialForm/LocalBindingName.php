<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Lang\Symbol;
use Phel\Shared\Munge;

use function preg_match;
use function str_starts_with;

/**
 * @internal
 */
final class LocalBindingName
{
    public static function isReserved(Symbol $symbol, ?string $phpName = null): bool
    {
        $name = $symbol->getName();
        if ($symbol->isGenerated()) {
            return preg_match('/^__phel_(?:short_fn_(?:[0-9]+|rest|undefined)_)?[0-9]+$/', $name) !== 1;
        }

        if ($name === 'this' || ($name[0] ?? '') !== '_' && ($name[0] ?? '') !== '-') {
            return false;
        }

        $name = $phpName ?? new Munge()->encode($name);
        return str_starts_with($name, '__truthy')
            || str_starts_with($name, '__or')
            || str_starts_with($name, '__phel');
    }

    public static function shadow(Symbol $symbol): Symbol
    {
        return Symbol::gen('__phel_local_')->copyLocationFrom($symbol);
    }
}
