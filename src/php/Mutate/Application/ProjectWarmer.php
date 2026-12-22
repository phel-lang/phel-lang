<?php

declare(strict_types=1);

namespace Phel\Mutate\Application;

use Phel\Shared\Facade\RunFacadeInterface;

/**
 * Compiles the whole load order once, in the parent, before any worker exists.
 * Without it every worker would compile a cold cache at the same time, as those
 * of `phel test --parallel` would. On a warm cache this is a second of
 * `require`s.
 *
 * @internal
 */
final readonly class ProjectWarmer
{
    public function __construct(
        private RunFacadeInterface $runFacade,
    ) {}

    /**
     * @param list<string> $loadOrder absolute `.phel` files, dependencies first
     */
    public function warm(array $loadOrder): void
    {
        foreach ($loadOrder as $file) {
            $this->runFacade->evalFile($this->runFacade->getNamespaceFromFile($file));
        }
    }
}
