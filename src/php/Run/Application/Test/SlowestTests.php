<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Shared\ScalarCoercion;

use function array_slice;
use function count;
use function implode;
use function is_array;
use function sprintf;
use function usort;

/**
 * The slowest tests of one namespace, plus an aggregator that merges them
 * across the run into the list a serial run prints.
 *
 * @internal
 */
final class SlowestTests
{
    /**
     * @param list<array{name: string, milliseconds: float}> $tests
     */
    public function __construct(private array $tests = []) {}

    public static function fromFrameValue(mixed $raw): self
    {
        $tests = [];
        foreach (is_array($raw) ? $raw : [] as $test) {
            if (is_array($test)) {
                $tests[] = [
                    'name' => ScalarCoercion::toString($test['ns'] ?? null) . '/' . ScalarCoercion::toString($test['test-name'] ?? null),
                    'milliseconds' => ScalarCoercion::toFloat($test['duration-ms'] ?? null),
                ];
            }
        }

        return new self($tests);
    }

    public function add(self $other): void
    {
        $this->tests = [...$this->tests, ...$other->tests];
    }

    /**
     * Same format as `print-slowest!` in `phel.test`.
     *
     * @return string empty when no test ran
     */
    public function report(int $limit): string
    {
        usort($this->tests, static fn(array $a, array $b): int => $b['milliseconds'] <=> $a['milliseconds']);
        $slowest = array_slice($this->tests, 0, $limit);
        if ($slowest === []) {
            return '';
        }

        $lines = ['', sprintf('Slowest %d test(s):', count($slowest))];
        foreach ($slowest as ['name' => $name, 'milliseconds' => $milliseconds]) {
            $lines[] = $milliseconds >= 1000.0
                ? sprintf('  %.2f s  %s', $milliseconds / 1000.0, $name)
                : sprintf('  %.2f ms  %s', $milliseconds, $name);
        }

        return implode("\n", $lines) . "\n";
    }
}
