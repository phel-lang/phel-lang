<?php

declare(strict_types=1);

namespace Phel\Shared\Process;

use JsonException;
use RuntimeException;

use function dechex;
use function fread;
use function is_array;
use function json_decode;
use function json_encode;
use function preg_match;
use function sprintf;
use function str_pad;
use function stream_set_blocking;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const STR_PAD_LEFT;

/**
 * Length-prefixed JSON framing between a parent process and a long-lived
 * worker subprocess: `phel test --parallel` (`_test-worker`) and
 * `phel mutate` (`_mutate-worker`) speak it over stdin/stdout.
 *
 * Wire format per frame:
 *
 *     <8 ASCII hex digits>\n<payload bytes>
 *
 * where the hex digits encode the byte length of the JSON payload. The
 * trailing newline after the header keeps frames human-readable when
 * pipes are tee'd to a log.
 */
final class WorkerFrame
{
    private const int HEADER_HEX_DIGITS = 8;

    /**
     * @param array<string, mixed> $payload
     */
    public static function encode(array $payload): string
    {
        try {
            $body = json_encode(
                $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $jsonException) {
            throw new RuntimeException('Failed to encode worker frame: ' . $jsonException->getMessage(), 0, $jsonException);
        }

        $hex = str_pad(dechex(strlen($body)), self::HEADER_HEX_DIGITS, '0', STR_PAD_LEFT);

        return $hex . "\n" . $body;
    }

    /**
     * Read one full frame from a blocking stream. Returns null at EOF.
     *
     * @param resource $stream
     *
     * @return array<string, mixed>|null
     */
    public static function readBlocking($stream): ?array
    {
        @stream_set_blocking($stream, true);

        $header = '';
        while (strlen($header) < self::HEADER_HEX_DIGITS + 1) {
            $chunk = fread($stream, self::HEADER_HEX_DIGITS + 1 - strlen($header));
            if ($chunk === false || $chunk === '') {
                return null;
            }

            $header .= $chunk;
        }

        $length = (int) hexdec(substr($header, 0, self::HEADER_HEX_DIGITS));
        $body = '';
        while (strlen($body) < $length) {
            // The loop guard keeps the remainder positive; max() proves the
            // int<1, max> bound fread() requires for its length argument.
            $chunk = fread($stream, max(1, $length - strlen($body)));
            if ($chunk === false || $chunk === '') {
                return null;
            }

            $body .= $chunk;
        }

        return self::decodeBody($body);
    }

    /**
     * Take the first full frame off `$buffer`, for a parent that polls. Returns
     * null while the frame is not complete. `$buffer` keeps its bytes when they
     * are not a frame, so the caller can show them.
     *
     * @internal
     *
     * @throws RuntimeException when the buffer does not hold a frame
     *
     * @return array<string, mixed>|null
     */
    public static function takeFrom(string &$buffer): ?array
    {
        if (strlen($buffer) < self::headerSize()) {
            return null;
        }

        if (preg_match(sprintf('/^[0-9a-f]{%d}\n/', self::HEADER_HEX_DIGITS), $buffer) !== 1) {
            throw new RuntimeException('Worker output is not a frame.');
        }

        $length = (int) hexdec(substr($buffer, 0, self::HEADER_HEX_DIGITS));
        $total = self::headerSize() + $length;
        if (strlen($buffer) < $total) {
            return null;
        }

        $frame = self::decodeBody(substr($buffer, self::headerSize(), $length));
        $buffer = substr($buffer, $total);

        return $frame;
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeBody(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException('Failed to decode worker frame: ' . $jsonException->getMessage(), 0, $jsonException);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Worker frame payload must decode to an object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public static function headerSize(): int
    {
        return self::HEADER_HEX_DIGITS + 1;
    }
}
