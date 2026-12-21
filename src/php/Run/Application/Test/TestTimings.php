<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Shared\NamespaceInformation;

use function array_keys;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function getmypid;
use function is_array;
use function is_dir;
use function is_file;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function max;
use function mkdir;
use function rename;
use function round;
use function unlink;
use function usort;

use const JSON_PRESERVE_ZERO_FRACTION;

/**
 * How long the tests of each namespace took in the last parallel run, so the
 * next one can start the longest first. A long namespace that starts last
 * keeps one worker busy after the others have finished.
 *
 * The file is a hint: a missing, broken or read-only one never fails a run,
 * and of two runs that finish together one may lose its times.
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
     * A namespace without a recorded time is assumed to take as long per byte
     * of source as the recorded ones; with none recorded, the largest file
     * starts first.
     *
     * @param list<NamespaceInformation> $namespaces
     *
     * @return list<int>
     */
    public function longestFirst(array $namespaces): array
    {
        $recorded = $this->read();
        $bytes = [];
        $recordedSeconds = 0.0;
        $recordedBytes = 0.0;
        foreach ($namespaces as $index => $info) {
            $bytes[$index] = (float) @filesize($info->getFile());
            if (isset($recorded[$info->getNamespace()])) {
                $recordedSeconds += $recorded[$info->getNamespace()];
                $recordedBytes += $bytes[$index];
            }
        }

        $secondsPerByte = $recordedSeconds > 0.0 && $recordedBytes > 0.0 ? $recordedSeconds / $recordedBytes : 1.0;
        $weights = [];
        foreach ($namespaces as $index => $info) {
            $seconds = $recorded[$info->getNamespace()] ?? null;
            // Between equal times the recorded one goes first: it is no guess.
            $weights[$index] = $seconds === null ? [$bytes[$index] * $secondsPerByte, 0] : [$seconds, 1];
        }

        $order = array_keys($namespaces);
        usort($order, static fn(int $a, int $b): int => $weights[$b] <=> $weights[$a]);

        return $order;
    }

    /**
     * Keeps the times of namespaces this run did not include.
     *
     * @param array<string, float> $seconds  by namespace
     * @param bool                 $complete whether no test was left out; otherwise a time only replaces a shorter one
     */
    public function record(array $seconds, bool $complete = true): void
    {
        if ($this->path === '' || $seconds === []) {
            return;
        }

        $merged = $this->read();
        foreach ($seconds as $namespace => $value) {
            $merged[$namespace] = round($complete ? $value : max($value, $merged[$namespace] ?? 0.0), 3);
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

        // Renamed into place, so a run that reads meanwhile never sees half a file.
        $temp = $this->path . '.' . (int) getmypid();
        if (@file_put_contents($temp, $json . "\n") === false || !@rename($temp, $this->path)) {
            @unlink($temp);
        }
    }

    /**
     * @return array<string, float>
     */
    private function read(): array
    {
        $raw = is_file($this->path) ? @file_get_contents($this->path) : false;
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
