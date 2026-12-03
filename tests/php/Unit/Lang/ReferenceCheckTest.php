<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang;

use DateTime;
use InvalidArgumentException;
use Phel;
use Phel\Lang\ReferenceCheck;
use Phel\Lang\Volatile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReferenceCheckTest extends TestCase
{
    public function test_it_returns_a_receiver_that_has_the_method(): void
    {
        $atom = Phel::atom(1);
        $volatile = new Volatile(2);

        self::assertSame($atom, ReferenceCheck::requireMethod($atom, 'set', 'reset!'));
        self::assertSame($volatile, ReferenceCheck::requireMethod($volatile, 'deref', 'deref'));
    }

    #[DataProvider('nonReferences')]
    public function test_it_names_the_fn_and_the_type_of_a_non_reference(mixed $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        ReferenceCheck::requireMethod($value, 'deref', 'deref');
    }

    public static function nonReferences(): iterable
    {
        yield 'nil' => [null, 'deref expects a reference type, got nil'];
        yield 'int' => [1, 'deref expects a reference type, got int'];
        yield 'vector' => [Phel::vector([1]), 'deref expects a reference type, got vector'];
        yield 'php object' => [new DateTime(), 'deref expects a reference type, got php/object DateTime'];
    }
}
