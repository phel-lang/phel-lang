<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Rule;

use Phel;
use Phel\Lang\Collections\Vector\PersistentVectorInterface;
use Phel\Lint\Application\Rule\FormWalker;
use PHPUnit\Framework\TestCase;

use function is_int;

final class FormWalkerTest extends TestCase
{
    public function test_it_visits_each_item_of_every_collection_once(): void
    {
        $visited = [];
        FormWalker::walk(
            Phel::list([1, Phel::vector([2, Phel::set([3, Phel::map(4, 5)])]), Phel::set([6])]),
            static function (mixed $form) use (&$visited): void {
                if (is_int($form)) {
                    $visited[] = $form;
                }
            },
        );
        sort($visited);

        self::assertSame([1, 2, 3, 4, 5, 6], $visited);
    }

    public function test_the_visitor_can_leave_a_form_out(): void
    {
        $visited = [];
        FormWalker::walk(Phel::set([Phel::vector([1])]), static function (mixed $form) use (&$visited): bool {
            $visited[] = $form;

            return !$form instanceof PersistentVectorInterface;
        });

        self::assertCount(2, $visited);
    }
}
