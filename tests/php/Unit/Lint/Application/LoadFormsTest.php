<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application;

use Phel;
use Phel\Lang\Symbol;
use Phel\Lint\Application\LoadForms;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LoadFormsTest extends TestCase
{
    public function test_an_in_ns_with_an_empty_quote_names_no_namespace(): void
    {
        $form = Phel::list([Symbol::create(Symbol::NAME_IN_NS), Phel::list([Symbol::create(Symbol::NAME_QUOTE)])]);

        self::assertFalse(LoadForms::switchesNamespace($form, 'app.main'));
    }

    #[TestWith([Symbol::NAME_NS])]
    #[TestWith([Symbol::NAME_IN_NS])]
    public function test_a_form_without_a_name_switches_nothing(string $head): void
    {
        self::assertFalse(LoadForms::switchesNamespace(Phel::list([Symbol::create($head)]), 'app.main'));
    }

    public function test_an_in_ns_with_a_quoted_name_switches_to_it(): void
    {
        $quoted = Phel::list([Symbol::create(Symbol::NAME_QUOTE), Symbol::create('app.other')]);
        $form = Phel::list([Symbol::create(Symbol::NAME_IN_NS), $quoted]);

        self::assertTrue(LoadForms::switchesNamespace($form, 'app.main'));
        self::assertFalse(LoadForms::switchesNamespace($form, 'app.other'));
    }
}
