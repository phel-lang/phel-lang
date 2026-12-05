<?php

declare(strict_types=1);

namespace Phel\Mcp\Infrastructure\Process;

use Closure;

use function function_exists;
use function pcntl_async_signals;
use function pcntl_signal;

use const SIG_DFL;

/**
 * SIGTERM, SIGINT and SIGHUP, the signals an agent stops a server with.
 * Handlers need ext-pcntl, so on Windows nothing is installed and stopping
 * is best effort. The handler only records the signal: PHP retries a read
 * it interrupts, so a reader waits in short select rounds and checks
 * between them (`LineReader::nextLine()`).
 *
 * @internal
 */
final class TerminationSignals
{
    /** SIGHUP, SIGINT and SIGTERM by their POSIX numbers: the constants exist only with ext-pcntl. */
    private const array SIGNALS = [1, 2, 15];

    /**
     * @param Closure(int): void $handler receives the signal number
     *
     * @return bool false without ext-pcntl, when nothing was installed
     */
    public static function onTermination(Closure $handler): bool
    {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return false;
        }

        pcntl_async_signals(true);
        foreach (self::SIGNALS as $signal) {
            pcntl_signal($signal, $handler, false);
        }

        return true;
    }

    public static function restore(): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        foreach (self::SIGNALS as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
    }
}
