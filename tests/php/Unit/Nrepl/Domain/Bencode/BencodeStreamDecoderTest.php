<?php

declare(strict_types=1);

namespace PhelTest\Unit\Nrepl\Domain\Bencode;

use Phel\Nrepl\Domain\Bencode\BencodeException;
use Phel\Nrepl\Domain\Bencode\BencodeStreamDecoder;
use PHPUnit\Framework\TestCase;

final class BencodeStreamDecoderTest extends TestCase
{
    public function test_it_refuses_every_chunk_after_malformed_input(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('x');
        try {
            $stream->drain();
            self::fail('Malformed input must be rejected');
        } catch (BencodeException) {
            self::assertSame('', $stream->buffer());
        }

        $this->expectException(BencodeException::class);
        $this->expectExceptionMessage('after an invalid message');
        $stream->feed('d2:op5:clonee');
    }

    public function test_it_refuses_to_drain_again_after_malformed_input(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('x');
        try {
            $stream->drain();
            self::fail('Malformed input must be rejected');
        } catch (BencodeException) {
        }

        $this->expectException(BencodeException::class);
        $stream->drain();
    }

    public function test_it_refuses_input_after_an_oversized_frame(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed(str_repeat('a', 16 * 1024 * 1024));
        try {
            $stream->feed('a');
            self::fail('An oversized frame must be rejected');
        } catch (BencodeException $bencodeException) {
            self::assertStringContainsString('buffer', $bencodeException->getMessage());
        }

        $this->expectException(BencodeException::class);
        $this->expectExceptionMessage('after an invalid message');
        $stream->feed('d2:op5:clonee');
    }

    public function test_repeated_idle_drains_keep_a_partial_frame_until_more_input_arrives(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op');
        for ($i = 0; $i < 3; ++$i) {
            $stream->feed('');
            self::assertSame([], $stream->drain());
            self::assertSame('d2:op', $stream->buffer());
        }

        $stream->feed('5:clonee');
        self::assertSame([['op' => 'clone']], $stream->drain());
    }

    public function test_it_delivers_complete_messages_before_rejecting_a_bad_suffix(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op5:cloneex');
        self::assertSame([['op' => 'clone']], $stream->drain());
        self::assertSame('', $stream->buffer());
        try {
            $stream->drain();
            self::fail('The bad suffix must be reported');
        } catch (BencodeException) {
        }

        $this->expectException(BencodeException::class);
        $stream->feed('d2:op5:clonee');
    }

    public function test_it_rejects_a_frame_that_is_not_a_dictionary(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('led2:op4:evale');

        $this->expectException(BencodeException::class);
        $stream->drain();
    }

    public function test_it_delivers_dictionaries_before_rejecting_a_list(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op5:cloneel4:spamed2:op4:evale');
        self::assertSame([['op' => 'clone']], $stream->drain());

        $this->expectException(BencodeException::class);
        $stream->drain();
    }

    public function test_it_rejects_an_oversized_pending_frame(): void
    {
        $stream = new BencodeStreamDecoder();
        $this->expectException(BencodeException::class);
        $this->expectExceptionMessage('buffer');
        $stream->feed('d4:code33554432:' . str_repeat('a', 16 * 1024 * 1024));
    }

    public function test_it_returns_nothing_until_a_frame_is_complete(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op');
        self::assertSame([], $stream->drain());
    }

    public function test_it_drains_a_complete_frame(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op4:evale');
        self::assertSame([['op' => 'eval']], $stream->drain());
        self::assertSame('', $stream->buffer());
    }

    public function test_it_splits_multiple_framed_messages(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op5:cloneed2:op5:closee');

        $drained = $stream->drain();

        self::assertCount(2, $drained);
        self::assertSame(['op' => 'clone'], $drained[0]);
        self::assertSame(['op' => 'close'], $drained[1]);
    }

    public function test_it_keeps_trailing_partial_data_buffered(): void
    {
        $stream = new BencodeStreamDecoder();
        $stream->feed('d2:op5:cloneed2:op');

        $drained = $stream->drain();

        self::assertCount(1, $drained);
        self::assertSame('d2:op', $stream->buffer());

        $stream->feed('4:evale');
        $drained2 = $stream->drain();
        self::assertCount(1, $drained2);
        self::assertSame(['op' => 'eval'], $drained2[0]);
        self::assertSame('', $stream->buffer());
    }
}
