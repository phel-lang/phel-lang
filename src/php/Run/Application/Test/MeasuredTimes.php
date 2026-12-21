<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use function max;

/**
 * How long the namespaces of one run took. A timeout, a failure under
 * `--fail-fast` and a run of picked tests only give a lower bound.
 *
 * @internal
 */
final class MeasuredTimes
{
    /** @var array<string, float> */
    private array $whole = [];

    /** @var array<string, float> */
    private array $lowerBounds = [];

    public function __construct(
        private readonly bool $ranEveryTest = true,
        private readonly bool $failFast = false,
    ) {}

    public function add(WorkerResult $result): void
    {
        $timedOut = $result->outcome === WorkerOutcome::TimedOut;
        $finished = $timedOut || $result->outcome === WorkerOutcome::Verdict;
        // Without a test, as in a library module or a namespace `--ns` left
        // out, or with `^:focus`, the time says nothing about the next run.
        if (!$finished || $result->focused || $result->counts->total === 0) {
            return;
        }

        if ($timedOut || !$this->ranEveryTest || ($this->failFast && !$result->ok)) {
            $this->lowerBounds[$result->ns] = $result->seconds;
        } else {
            $this->whole[$result->ns] = $result->seconds;
        }
    }

    /**
     * @param array<string, float> $recorded seconds by namespace, from earlier runs
     *
     * @return array<string, float>
     */
    public function mergeInto(array $recorded): array
    {
        foreach ($this->lowerBounds as $namespace => $seconds) {
            $recorded[$namespace] = max($seconds, $recorded[$namespace] ?? 0.0);
        }

        return [...$recorded, ...$this->whole];
    }
}
