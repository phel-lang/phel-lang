<?php

declare(strict_types=1);

namespace PhelTest\Unit\Mcp\Infrastructure\Transport;

use Phel\Mcp\Infrastructure\Transport\ServerShutdown;
use PHPUnit\Framework\TestCase;

final class ServerShutdownTest extends TestCase
{
    public function test_nothing_stops_work_while_stdin_is_open(): void
    {
        $shutdown = new ServerShutdown(0);

        self::assertFalse($shutdown->stopsWork());
        self::assertNull($shutdown->signalled());
    }

    public function test_a_termination_signal_stops_work_at_once(): void
    {
        $shutdown = new ServerShutdown(3600);
        $shutdown->signal(15);

        self::assertTrue($shutdown->stopsWork());
        self::assertSame(15, $shutdown->signalled());
    }

    public function test_closed_stdin_stops_work_once_the_grace_is_over(): void
    {
        $over = new ServerShutdown(0);
        $over->noteInputClosed();

        $within = new ServerShutdown(3600);
        $within->noteInputClosed();

        self::assertTrue($over->stopsWork());
        self::assertFalse($within->stopsWork());
    }
}
