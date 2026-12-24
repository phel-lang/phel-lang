<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

use ReflectionFunction;

use function array_last;
use function function_exists;

/**
 * Which arguments a PHP function takes by reference, such as the array of `sort`.
 *
 * @internal
 */
final class PhpReferenceParameters
{
    public static function takes(string $function, int $position): bool
    {
        if (!function_exists($function)) {
            return false;
        }

        $parameters = new ReflectionFunction($function)->getParameters();
        $parameter = $parameters[$position] ?? array_last($parameters);

        return $parameter !== null
            && $parameter->isPassedByReference()
            && ($parameter->getPosition() === $position || $parameter->isVariadic());
    }
}
