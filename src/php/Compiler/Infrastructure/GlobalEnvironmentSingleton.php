<?php

declare(strict_types=1);

namespace Phel\Compiler\Infrastructure;

use Phel;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentRegistry;
use Phel\Compiler\Domain\Analyzer\Exceptions\GlobalEnvironmentAlreadyInitializedException;

/**
 * Static accessor preserved for the compiled-PHP ABI: the emitter writes
 * literal `\Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton::getInstance()`
 * calls into generated code, so cached `.phel` artefacts depend on this
 * exact FQN. State now lives in `Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentRegistry`;
 * each method here is a thin forwarder.
 *
 * For new code prefer injecting `GlobalEnvironmentManagerInterface`.
 *
 * @internal
 */
final class GlobalEnvironmentSingleton
{
    public static function reset(): void
    {
        GlobalEnvironmentRegistry::set(null);
    }

    public static function isInitialized(): bool
    {
        return GlobalEnvironmentRegistry::has();
    }

    /**
     * Returns the singleton, auto-creating a fresh `GlobalEnvironment`
     * when none exists — without clearing the Phel registry, unlike
     * `initializeNew()`. This keeps compiled artifacts usable when
     * required outside a full compiler bootstrap: their emitted
     * `setNs(...)` / `hasDefinition(...)` calls simply operate on a
     * throwaway analyzer environment instead of throwing.
     */
    public static function getInstance(): GlobalEnvironmentInterface
    {
        return GlobalEnvironmentRegistry::getOrCreate();
    }

    /**
     * Code from the compile cache calls it for a definition inside another form.
     *
     * @param string $namespace the registry key, already munged
     *
     * @return string the namespace, so that the call can be an argument
     */
    public static function declare(string $namespace, string $name): string
    {
        self::getInstance()->addCompiledDefinitions([$namespace => [$name]]);

        return $namespace;
    }

    /**
     * @throws GlobalEnvironmentAlreadyInitializedException
     */
    public static function initialize(): GlobalEnvironmentInterface
    {
        if (GlobalEnvironmentRegistry::has()) {
            throw new GlobalEnvironmentAlreadyInitializedException();
        }

        return GlobalEnvironmentRegistry::createFresh();
    }

    /**
     * @internal
     */
    public static function initializeNew(): GlobalEnvironmentInterface
    {
        Phel::clear();

        return GlobalEnvironmentRegistry::createFresh();
    }

    /**
     * Replaces the singleton with a previously captured environment.
     * Used to restore state after a transient operation (e.g.
     * documentation/completion loading) that needed a clean environment.
     *
     * @internal
     */
    public static function setInstance(GlobalEnvironmentInterface $env): void
    {
        GlobalEnvironmentRegistry::set($env);
    }
}
