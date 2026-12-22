<?php

declare(strict_types=1);

namespace Phel\Shared\Performance;

use function is_file;
use function strpbrk;

/**
 * Tells a script from a command in `phel <argument>`. A `#!/usr/bin/env phel`
 * line starts `phel ./tool.phel a b`, with no command name.
 *
 * @internal
 */
final class ScriptPath
{
    /**
     * Whether the argument names a file and cannot name a command: no command
     * has a dot or a slash in its name. A file called `test` still needs `./test`.
     */
    public static function matches(string $argument): bool
    {
        return strpbrk($argument, './\\') !== false && is_file($argument);
    }
}
