<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

/**
 * A compiled file of a build, which comes with a copy of its source.
 *
 * @internal
 */
final readonly class Artifact
{
    public function __construct(
        public string $target,
        public string $phelCode,
        public bool $hasSourceMap,
    ) {}
}
