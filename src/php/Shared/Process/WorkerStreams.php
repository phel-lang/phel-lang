<?php

declare(strict_types=1);

namespace Phel\Shared\Process;

use const PHP_OS_FAMILY;

/**
 * What connects a parent process with a long-lived worker. The parent waits
 * for several workers at once, which PHP cannot do with pipes on Windows:
 * `stream_select()` fails there, and reading an empty pipe blocks for up to
 * 32 seconds, non-blocking mode or not. Sockets do both.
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
