<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Lang\Registry;
use Phel\Shared\BuildConstants;
use Phel\Shared\CompilerConstants;

/**
 * @internal
 */
final class BuildMode
{
    public static function enable(): void
    {
        // Direct registry write avoids `Phel::__callStatic` reflection on
        // this hot path (fired twice per `(load ...)` call).
        Registry::getInstance()->addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
            true,
        );
    }

    public static function disable(): void
    {
        Registry::getInstance()->addDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
            false,
        );
    }

    public static function isEnabled(): bool
    {
        return Registry::getInstance()->getDefinition(
            CompilerConstants::PHEL_CORE_NAMESPACE,
            BuildConstants::BUILD_MODE,
        ) === true;
    }
}
