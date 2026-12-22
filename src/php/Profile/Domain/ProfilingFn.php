<?php

declare(strict_types=1);

namespace Phel\Profile\Domain;

/**
 * @internal
 */
final class ProfilingFn extends AbstractProfilingFn
{
    public function __invoke(mixed ...$args): mixed
    {
        return $this->time(array_values($args));
    }
}
