<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;

use function sprintf;
use function str_starts_with;

/**
 * Paths passed on to a `phel` child command line. A path starting with `-`
 * would be read as an option, so it is refused rather than passed on.
 *
 * @internal
 */
final class CommandPaths
{
    /**
     * @return list<string>
     */
    public static function fromArguments(ToolArguments $arguments, string $name, bool $required): array
    {
        $paths = $required ? $arguments->requiredStringList($name) : $arguments->optionalStringList($name);
        foreach ($paths as $path) {
            if (str_starts_with($path, '-')) {
                throw new InvalidToolArgumentException(sprintf(
                    'Argument "%s" holds "%s", which starts with "-"; write it as "./%s".',
                    $name,
                    $path,
                    $path,
                ));
            }
        }

        return $paths;
    }
}
