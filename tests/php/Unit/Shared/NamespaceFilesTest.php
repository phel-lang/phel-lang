<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\NamespaceFiles;
use PHPUnit\Framework\TestCase;

final class NamespaceFilesTest extends TestCase
{
    protected function setUp(): void
    {
        NamespaceFiles::forgetLoads();
    }

    public function test_both_spellings_of_a_namespace_are_one(): void
    {
        NamespaceFiles::start('files\\spelling', '/src/files');

        self::assertSame('/src/files', NamespaceFiles::directoryOf('files.spelling'));
        self::assertFalse(NamespaceFiles::isBuilt('files.spelling'));
        self::assertNull(NamespaceFiles::directoryOf('files.unknown'));
    }

    public function test_a_namespace_that_starts_again_can_be_elsewhere(): void
    {
        NamespaceFiles::start('files.twice', '/out/files', isBuilt: true);
        self::assertTrue(NamespaceFiles::isBuilt('files.twice'));

        NamespaceFiles::start('files.twice', '/src/files');
        self::assertFalse(NamespaceFiles::isBuilt('files.twice'));
        self::assertSame('/src/files', NamespaceFiles::directoryOf('files.twice'));
    }

    public function test_what_is_beside_a_loaded_file_stays_beside_it(): void
    {
        NamespaceFiles::noteLoad('files.main', 'x/one', '/src/files/x/one.phel', '/src/files/main.phel');
        NamespaceFiles::noteLoad('files.main', 'util', '/src/files/x/util.phel', '/src/files/x/one.phel');
        NamespaceFiles::noteLoad('files.main', 'y/one', '/src/files/y/one.phel', '/src/files/main.phel');
        NamespaceFiles::noteLoad('files.main', 'util', '/src/files/y/util.phel', '/src/files/y/one.phel');
        NamespaceFiles::noteLoad('files.main', 'x/two', '/src/files/x/two.phel', '/src/files/x/one.phel');
        NamespaceFiles::noteLoad('files.main', '/shared/extra', '/src/shared/extra.phel', '/src/files/x/one.phel');

        self::assertSame([
            'x/one' => '/src/files/x/one.phel',
            'x/util' => '/src/files/x/util.phel',
            'y/one' => '/src/files/y/one.phel',
            'y/util' => '/src/files/y/util.phel',
            'x/two' => '/src/files/x/two.phel',
            '/shared/extra' => '/src/shared/extra.phel',
        ], NamespaceFiles::loadsOf('files\\main'));
        self::assertSame([], NamespaceFiles::loadsOf('files.other'));
    }
}
