<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Binding;

use Phel;
use Phel\Lang\Keyword;
use Phel\Lang\Symbol;
use Phel\Shared\Binding\IterationHead;
use PHPUnit\Framework\TestCase;

final class IterationHeadTest extends TestCase
{
    public function test_a_step_is_a_pair_a_triple_or_a_modifier(): void
    {
        $head = Phel::vector([
            Symbol::create('x'), Symbol::create('xs'),
            Symbol::create('y'), Keyword::create('in'), Symbol::create('ys'),
            Keyword::create('when'), Symbol::create('x'),
            Symbol::create('z'),
        ]);

        self::assertSame(2, IterationHead::forStep($head, 0));
        self::assertSame(3, IterationHead::forStep($head, 2));
        self::assertSame(2, IterationHead::forStep($head, 5));
        self::assertSame(2, IterationHead::forStep($head, 7), 'a name without a collection');
    }

    public function test_doseq_binds_like_for(): void
    {
        $head = Phel::vector([Symbol::create('x'), Symbol::create('xs'), Symbol::create('y'), Keyword::create('in'), Symbol::create('ys')]);

        foreach (['for', 'dofor', 'doseq'] as $form) {
            self::assertTrue(IterationHead::isIterationForm($form));
            self::assertSame(
                ['x', 'y'],
                array_map(
                    static fn(array $entry): string => $entry['binding'] instanceof Symbol ? $entry['binding']->getName() : '',
                    IterationHead::entries($form, $head),
                ),
            );
        }
    }
}
