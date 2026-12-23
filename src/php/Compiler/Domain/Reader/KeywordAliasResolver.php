<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Reader;

use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;

/**
 * Finds the namespace of `::name` and of `::alias/name`.
 *
 * @internal
 */
final readonly class KeywordAliasResolver
{
    /**
     * @param bool $readsWithoutEvaluating for a tool that reads a file whose `ns` form nobody evaluated
     */
    public function __construct(
        private GlobalEnvironmentInterface $globalEnvironment,
        private bool $readsWithoutEvaluating = false,
    ) {}

    /**
     * @param string $alias empty for `::name`
     *
     * @return ?string null when no namespace has the alias
     */
    public function resolve(string $alias): ?string
    {
        if ($this->readsWithoutEvaluating) {
            // No other keyword has such a namespace, so `{::s/key 1 :s/key 2}` keeps both keys.
            return ':' . $alias;
        }

        if ($alias === '') {
            return $this->globalEnvironment->getNs();
        }

        return $this->globalEnvironment->resolveAlias($alias) ?: null;
    }
}
