<?php

declare(strict_types=1);

namespace Phel\Mutate;

use Gacela\Framework\AbstractConfig;

/**
 * @internal
 */
final class MutateConfig extends AbstractConfig
{
    /**
     * Each `_mutate-worker`'s memory_limit, since `bin/phel` lifts it: a
     * mutant that grows a seq without end dies here and scores killed. A
     * worker with `phel.core` and its tests loaded peaks at 1.6 GB after the
     * baseline (#4094).
     */
    public const string WORKER_MEMORY_LIMIT = '3G';
}
