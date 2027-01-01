<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Facade\CompilerFacadeInterface;

/**
 * Tells the compiler which types a file from the cache declares. It did not
 * see them, and has to report a second type with the same PHP class.
 *
 * @internal
 */
final readonly class CachedTypes
{
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    /**
     * False when a type has the PHP class of another one. The caller compiles
     * the file then, which reports the place, or forgets an outdated name.
     */
    public function reserve(CompiledEntry $entry): bool
    {
        if ($entry->types === []) {
            return true;
        }

        $environment = $this->compilerFacade->getGlobalEnvironment();
        try {
            foreach ($entry->types as $namespace => $names) {
                foreach ($names as $name) {
                    $environment->reservePhpClass($namespace, Symbol::create($name));
                }
            }
        } catch (AbstractLocatedException) {
            return false;
        }

        return true;
    }
}
