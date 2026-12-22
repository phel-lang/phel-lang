<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\NamespaceFileNames;
use PHPUnit\Framework\TestCase;

final class NamespaceFileNamesTest extends TestCase
{
    public function test_a_segment_is_a_directory(): void
    {
        self::assertSame(['app/main.phel', 'app/main.cljc'], NamespaceFileNames::of('app.main'));
        self::assertSame(['app/main.phel', 'app/main.cljc'], NamespaceFileNames::of('app\\main'));
    }

    public function test_a_hyphen_can_be_an_underscore(): void
    {
        self::assertSame(
            ['my-app/a-b.phel', 'my-app/a-b.cljc', 'my_app/a_b.phel', 'my_app/a_b.cljc'],
            NamespaceFileNames::of('my-app.a-b'),
        );
    }
}
