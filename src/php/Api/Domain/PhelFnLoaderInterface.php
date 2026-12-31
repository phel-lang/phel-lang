<?php

declare(strict_types=1);

namespace Phel\Api\Domain;

use Phel\Lang\Collections\Map\PersistentMapInterface;

/**
 * @phpstan-type NativeSymbolDoc array{doc?: string, signatures?: list<string>, desc?: string, docUrl?: string, example?: string, file?: string, line?: int}
 *
 * @internal
 */
interface PhelFnLoaderInterface
{
    /**
     * @param list<string> $namespaces
     *
     * @return array<string,PersistentMapInterface<mixed, mixed>>
     */
    public function getNormalizedPhelFunctions(array $namespaces = []): array;

    /**
     * @return array<string, NativeSymbolDoc>
     */
    public function getNormalizedNativeSymbols(): array;

    /**
     * @param list<string> $namespaces
     */
    public function loadAllPhelFunctions(array $namespaces): void;
}
