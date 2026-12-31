<?php

declare(strict_types=1);

namespace PhelTest\Unit\Api\Infrastructure\Daemon;

use Phel\Api\Infrastructure\Daemon\JsonRpcFraming;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JsonRpcFramingTest extends TestCase
{
    public function test_it_reads_a_newline_delimited_json_message(): void
    {
        $framing = new JsonRpcFraming();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, '{"id":1,"method":"ping"}' . "\n");
        rewind($stream);

        $message = $framing->readMessage($stream);
        fclose($stream);

        self::assertSame(['id' => 1, 'method' => 'ping'], $message);
    }

    public function test_it_returns_null_when_stream_is_exhausted(): void
    {
        $framing = new JsonRpcFraming();
        $stream = fopen('php://memory', 'r+');
        rewind($stream);

        self::assertNull($framing->readMessage($stream));
        fclose($stream);
    }

    public function test_it_raises_on_invalid_json_payload(): void
    {
        $framing = new JsonRpcFraming();
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "not-json\n");
        rewind($stream);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON payload received by daemon');

        try {
            $framing->readMessage($stream);
        } finally {
            fclose($stream);
        }
    }

    public function test_a_response_that_is_not_utf8_does_not_stop_the_daemon(): void
    {
        $stream = fopen('php://memory', 'r+');
        new JsonRpcFraming()->writeMessage($stream, ['id' => 1, 'result' => "caf\xE9"]);
        rewind($stream);
        $message = new JsonRpcFraming()->readMessage($stream);
        fclose($stream);

        self::assertSame(['id' => 1, 'result' => "caf\u{FFFD}"], $message);
    }

    public function test_it_writes_a_newline_delimited_response(): void
    {
        $framing = new JsonRpcFraming();
        $stream = fopen('php://memory', 'r+');
        $framing->writeMessage($stream, ['id' => 1, 'result' => 'ok']);
        rewind($stream);
        $line = fgets($stream);
        fclose($stream);

        self::assertSame('{"id":1,"result":"ok"}' . "\n", $line);
    }
}
