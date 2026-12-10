<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use ReflectionClass;
use Throwable;

use function class_exists;
use function interface_exists;
use function ltrim;

/**
 * @internal
 */
final class PhpClassReflection
{
    /**
     * @return ReflectionClass<object>|null
     */
    public static function find(string $class): ?ReflectionClass
    {
        $name = ltrim($class, '\\');
        try {
            if ($name === '' || (!class_exists($name) && !interface_exists($name))) {
                return null;
            }

            return new ReflectionClass($name);
        } catch (Throwable) {
            return null;
        }
    }
}
