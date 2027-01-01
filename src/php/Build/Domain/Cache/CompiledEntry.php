<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Cache;

use Phel\Shared\Facade\CompilerFacadeInterface;

/**
 * What the compile cache has about one file besides its code: what the code was
 * compiled from, and what a run needs that does not analyze the file.
 *
 * @phpstan-import-type SerializedNamespaceEnvironment from CompilerFacadeInterface
 * @phpstan-import-type DeprecationRecord from CompilerFacadeInterface
 *
 * @internal
 */
final readonly class CompiledEntry
{
    /**
     * @param array<string, string>          $loadedBefore the parts of the namespace that were there when it was compiled, by path, with the hash of each
     * @param array<string, string>          $loads        the parts that it loads itself
     * @param array<string, string>          $uses         the namespaces it uses without requiring them, with the key of each
     * @param SerializedNamespaceEnvironment $environment
     * @param list<DeprecationRecord>        $deprecations
     * @param array<string, list<string>>    $types        the types it declares itself, by namespace
     */
    public function __construct(
        public string $key,
        public array $loadedBefore,
        public array $loads,
        public array $uses,
        public array $environment,
        public array $deprecations,
        public array $types = [],
    ) {}
}
