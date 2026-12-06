<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mutate\Infrastructure\Command;

use Phel\Mutate\Domain\MemoryLimit;
use Phel\Mutate\Infrastructure\Command\MutateWorkerCommand;
use Phel\Mutate\MutateConfig;
use PHPUnit\Framework\TestCase;

final class MutateWorkerCommandTest extends TestCase
{
    public function test_the_worker_memory_limit_is_a_finite_size(): void
    {
        self::assertGreaterThanOrEqual(1024 ** 3, MemoryLimit::bytes(MutateConfig::WORKER_MEMORY_LIMIT));
    }

    public function test_a_worker_started_without_a_limit_takes_the_config_one(): void
    {
        $option = new MutateWorkerCommand()->getDefinition()->getOption(MutateWorkerCommand::OPT_MEMORY_LIMIT);

        self::assertSame(MutateConfig::WORKER_MEMORY_LIMIT, $option->getDefault());
    }
}
