<?php

declare(strict_types=1);

namespace Phel\Run\Application;

use Phel\Compiler\Domain\Analyzer\Environment\BundledNamespaceResolverInterface;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;

/**
 * Loads a bundled `phel.*` namespace and its transitive closure the first time
 * the REPL references it, so REPL boot only pays for `phel.core` while keeping
 * fully qualified references (`phel.json/encode`) resolvable on demand.
 *
 * @internal
 */
final readonly class LazyBundledNamespaceResolver implements BundledNamespaceResolverInterface
{
    /**
     * @param list<string> $directories of Phel, the project and installed packages
     */
    public function __construct(
        private BuildFacadeInterface $buildFacade,
        private array $directories,
        private NamespaceFileTracker $fileTracker,
    ) {}

    public function resolveBundledNamespace(string $namespace): bool
    {
        if (!FrameworkNamespaces::isPhel($namespace)) {
            return false;
        }

        $loadedAny = false;
        foreach ($this->buildFacade->getDependenciesForNamespace($this->directories, [Munge::canonicalNs($namespace)]) as $info) {
            $file = $info->getFile();
            if ($this->fileTracker->isLoaded($file)) {
                continue;
            }

            $this->buildFacade->evalFile($file);
            $this->fileTracker->markLoaded($file);
            $loadedAny = true;
        }

        return $loadedAny;
    }
}
