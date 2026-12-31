<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Process;

use Phel\Shared\Process\WorkerFrame;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function fclose;
use function fopen;
use function fseek;
use function fwrite;
use function str_repeat;
use function substr;

final class WorkerFrameTest extends TestCase
{
    public function test_round_trips_a_payload(): void
    {
        $encoded = WorkerFrame::encode(['ns' => 'phel.http', 'ok' => true, 'count' => 7]);

        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $encoded);
        fseek($stream, 0);

        $decoded = WorkerFrame::readBlocking($stream);
        fclose($stream);

        self::assertSame(['ns' => 'phel.http', 'ok' => true, 'count' => 7], $decoded);
    }

    public function test_encodes_with_8_hex_header(): void
    {
        $encoded = WorkerFrame::encode([]);

        self::assertSame(9, WorkerFrame::headerSize());
        self::assertSame('00000002', substr($encoded, 0, 8));
        self::assertSame("\n", $encoded[8]);
        self::assertSame('[]', substr($encoded, 9));
    }

    public function test_handles_large_payload(): void
    {
        $big = str_repeat('x', 200_000);
        $encoded = WorkerFrame::encode(['blob' => $big]);

        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, $encoded);
        fseek($stream, 0);

        $decoded = WorkerFrame::readBlocking($stream);
        fclose($stream);

        self::assertSame($big, $decoded['blob']);
    }

    public function test_returns_null_at_eof(): void
    {
        $stream = fopen('php://memory', 'r+b');

        self::assertNull(WorkerFrame::readBlocking($stream));

        fclose($stream);
    }

    public function test_decodes_body_directly(): void
    {
        $decoded = WorkerFrame::decodeBody('{"a":1,"b":[2,3]}');

        self::assertSame(['a' => 1, 'b' => [2, 3]], $decoded);
    }

    public function test_it_takes_one_frame_at_a_time_from_a_buffer(): void
    {
        $second = WorkerFrame::encode(['n' => 2]);
        $buffer = WorkerFrame::encode(['n' => 1]) . substr($second, 0, 11);

        self::assertSame(['n' => 1], WorkerFrame::takeFrom($buffer));
        self::assertNull(WorkerFrame::takeFrom($buffer));

        $buffer .= substr($second, 11);
        self::assertSame(['n' => 2], WorkerFrame::takeFrom($buffer));
        self::assertSame('', $buffer);
    }

    #[DataProvider('provideBrokenBuffers')]
    public function test_a_buffer_that_is_no_frame_keeps_its_bytes(string $bytes): void
    {
        $buffer = $bytes;

        try {
            WorkerFrame::takeFrom($buffer);
            self::fail('Expected the buffer to be rejected');
        } catch (RuntimeException) {
            self::assertSame($bytes, $buffer);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideBrokenBuffers(): iterable
    {
        yield 'no header' => ["PHP Warning: something\n"];
        yield 'body is not JSON' => ["00000003\n{x}"];
    }
}
