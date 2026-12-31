<?php

declare(strict_types=1);

namespace Phel\Balance\Application;

use Phel\Balance\Domain\Exception\BalanceSourceException;
use Phel\Balance\Domain\FileCollectorInterface;
use Phel\Shared\PhelFiles;
use UnexpectedValueException;

/**
 * Expands a mix of files and directories into a deduplicated flat list of
 * `.phel` and `.cljc` paths, walking directories recursively.
 *
 * @internal
 */
final class PhelFileCollector implements FileCollectorInterface
{
    /**
     * @param list<string> $paths
     *
     * @throws BalanceSourceException when a listed directory cannot be walked
     *
     * @return list<string>
     */
    public function collect(array $paths): array
    {
        // Silently yielding nothing would report "all balanced" and exit 0 over
        // a directory nobody could read, which is the one answer a repair tool
        // must not give.
        return PhelFiles::inPaths(
            $paths,
            static fn(string $directory, UnexpectedValueException $exception): never => throw BalanceSourceException::cannotWalkDirectory($directory, $exception),
        );
    }
}
