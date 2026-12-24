<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\Command;

use Phel\Shared\ExistingPaths;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_values;
use function file_exists;
use function str_contains;
use function str_ends_with;

/**
 * What a user names behind `phel test` or `phel bench`: a file, a directory
 * or a namespace.
 *
 * @internal
 */
final class RequestedPaths
{
    /**
     * @param list<string> $paths
     *
     * @return bool true when every one exists
     */
    public static function reportMissing(array $paths, RunFacadeInterface $runFacade, OutputInterface $output): bool
    {
        $unknown = array_filter(
            $paths,
            static fn(string $path): bool => str_contains($path, '/')
                || str_ends_with($path, '.phel')
                || file_exists($path)
                || !$runFacade->namespaceExists(Munge::canonicalNs($path)),
        );

        return ExistingPaths::reportMissing(array_values($unknown), $output);
    }
}
