<?php

declare(strict_types=1);

namespace Phel\Shared\Process;

use const PHP_OS_FAMILY;

/**
 * What connects a parent process with a long-lived worker. The parent reads
 * from several workers in turn, which PHP cannot do with pipes on Windows:
 * reading an empty one blocks for up to 32 seconds there, non-blocking mode or
 * not. Reading an empty socket returns at once.
 *
 * @internal
 */
final class WorkerStreams
{
    /**
     * Descriptors for `proc_open`: stdin, stdout and stderr of the worker.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    public static function descriptors(string $osFamily = PHP_OS_FAMILY): array
    {
        return $osFamily === 'Windows'
            ? [['socket'], ['socket'], ['socket']]
            : [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    }
}
