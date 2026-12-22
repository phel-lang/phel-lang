<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Shared\Facade\CompilerFacadeInterface;
use RuntimeException;

use function array_pop;
use function array_slice;
use function explode;
use function implode;
use function ltrim;
use function sprintf;
use function str_replace;
use function str_starts_with;

/**
 * Where a build puts the files of a namespace, relative to the output directory.
 *
 * `(ns app.main)` goes to `app/main.php`. What it loads goes where the built file
 * looks for it, see {@see \Phel\Shared\LoadedSourceLocator}: `(load "main/part")`
 * to `app/main/part.php` and `(load "/app/extra")` to `app/extra.php`.
 *
 * @internal
 */
final readonly class CompiledTargetPathResolver
{
    private const string TARGET_FILE_EXTENSION = '.php';

    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    public function resolve(string $namespace): string
    {
        return str_replace('\\', DIRECTORY_SEPARATOR, $this->compilerFacade->encodeNs($namespace)) . self::TARGET_FILE_EXTENSION;
    }

    /**
     * @param string $path see {@see \Phel\Shared\NamespaceFiles::loadsOf()}
     */
    public function resolveLoaded(string $namespace, string $path): string
    {
        $segments = str_starts_with($path, '/') ? [] : array_slice(explode('\\', $this->compilerFacade->encodeNs($namespace)), 0, -1);
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            if ($segment !== '..') {
                $segments[] = $segment;
            } elseif (array_pop($segments) === null) {
                throw new RuntimeException(sprintf('Cannot build (load "%s"): it leads out of the output directory.', $path));
            }
        }

        return implode('/', $segments) . self::TARGET_FILE_EXTENSION;
    }
}
