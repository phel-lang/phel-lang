<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer;

use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;

use function dirname;
use function is_file;
use function str_replace;
use function strlen;
use function substr;

/**
 * Tells a namespace of the standard library from one of another package, which
 * can start with `phel.` as well.
 *
 * @internal
 */
final class BundledNamespace
{
    /** @var array<string, bool> */
    private static array $known = [];

    public static function contains(string $namespace): bool
    {
        return self::$known[$namespace] ??= FrameworkNamespaces::isPhel($namespace) && is_file(self::fileOf($namespace));
    }

    private static function fileOf(string $namespace): string
    {
        $path = substr(Munge::canonicalNs($namespace), strlen(FrameworkNamespaces::PHEL_PREFIX));

        return dirname(__DIR__, 4) . '/phel/' . str_replace('.', '/', $path) . '.phel';
    }
}
