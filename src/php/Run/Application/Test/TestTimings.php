<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Shared\NamespaceInformation;

use function array_keys;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function is_array;
use function is_dir;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function mkdir;
use function round;
use function usort;

use const JSON_PRESERVE_ZERO_FRACTION;
use const LOCK_EX;

/**
 * How long each test namespace took the last time it passed, so a parallel run
 * can start the longest one first. A long namespace that starts last keeps one
 * worker busy after the others have finished.
 *
 * The file is a hint: a missing, broken or read-only one never fails a run.
 *
 * @internal
 */
final readonly class TestTimings
{
    public const string FILENAME = 'test-timings.json';

    /**
     * @param string $path '' keeps nothing between runs
     */
    public function __construct(private string $path) {}

    /**
     * The order to start the namespaces in, as indexes into `$namespaces`.
     *
     * A namespace without a recorded time goes before the recorded ones, since
     * it may be long, and the largest file first among those.
     *
     * @param list<NamespaceInformation> $namespaces
     *
     * @return list<int>
     */
    public function longestFirst(array $namespaces): array
    {
        $recorded = $this->read();
        $weights = [];
        foreach ($namespaces as $index => $info) {
            $seconds = $recorded[$info->getNamespace()] ?? null;
            $weights[$index] = $seconds === null
                ? [1, (float) @filesize($info->getFile())]
                : [0, $seconds];
        }

        $order = array_keys($namespaces);
        usort($order, static fn(int $a, int $b): int => $weights[$b] <=> $weights[$a]);

        return $order;
    }

    /**
     * Keeps the recorded times of namespaces this run did not include.
     *
     * @param array<string, float> $seconds by namespace
     */
    public function record(array $seconds): void
    {
        if ($this->path === '' || $seconds === []) {
            return;
        }

        $merged = $this->read();
        foreach ($seconds as $namespace => $value) {
            $merged[$namespace] = round($value, 3);
        }

        ksort($merged);
        $json = json_encode($merged, JSON_PRESERVE_ZERO_FRACTION);
        if ($json === false) {
            return;
        }

        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        @file_put_contents($this->path, $json . "\n", LOCK_EX);
    }

    /**
     * @return array<string, float>
     */
    private function read(): array
    {
        $raw = $this->path === '' ? false : @file_get_contents($this->path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        $seconds = [];
        foreach ($decoded as $namespace => $value) {
            if (is_string($namespace) && (is_float($value) || is_int($value))) {
                $seconds[$namespace] = (float) $value;
            }
        }

        return $seconds;
    }
}
