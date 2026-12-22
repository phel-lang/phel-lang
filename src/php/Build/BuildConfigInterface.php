<?php

declare(strict_types=1);

namespace Phel\Build;

/**
 * @internal
 */
interface BuildConfigInterface
{
    /**
     * @return list<string>
     */
    public function getPathsToIgnore(): array;

    /**
     * @return list<string>
     */
    public function getPathsToAvoidCache(): array;

    public function shouldCreateEntryPointPhpFile(): bool;

    /**
     * The namespace that the built app starts with, or '' without one.
     */
    public function getMainNamespace(): string;

    public function getOptimizationLevel(): int;

    public function shouldStripSymbolMeta(): bool;

    /**
     * @return list<string>
     */
    public function getCacheEnvVars(): array;
}
