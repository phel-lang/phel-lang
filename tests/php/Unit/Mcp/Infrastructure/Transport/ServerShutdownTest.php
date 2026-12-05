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
        $shutdown->beginRequest();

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
        $over->beginRequest();
        $over->noteInputClosed();

        $within = new ServerShutdown(3600);
        $within->beginRequest();
        $within->noteInputClosed();

        self::assertTrue($over->stopsWork());
        self::assertFalse($within->stopsWork());
    }

    public function test_each_request_received_before_stdin_closed_gets_its_own_grace(): void
    {
        $shutdown = new ServerShutdown(3600);
        $shutdown->noteInputClosed();
        $shutdown->beginRequest();

        self::assertFalse($shutdown->stopsWork(), 'the grace runs from the later of stdin closing and the request starting');
    }
}
