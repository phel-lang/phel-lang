<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class CompiledSecondaryStoreTest extends TestCase
{
    public function test_windows_finds_a_secondary_stored_under_a_path_with_mixed_separators(): void
    {
        $store = new CompiledSecondaryStore(new PathContainment(windows: true));
        $store->open();
        $store->put('C:\\p\\src/extra.phel', '<?php $extra = true;');

        self::assertSame('<?php $extra = true;', $store->get('C:\\p\\src\\extra.phel'));
    }

    public function test_posix_keeps_a_backslash_path_apart_from_a_slash_path(): void
    {
        $store = new CompiledSecondaryStore(new PathContainment(windows: false));
        $store->open();
        $store->put('/p/src\\extra.phel', '<?php $extra = true;');

        self::assertNull($store->get('/p/src/extra.phel'));
        self::assertSame('<?php $extra = true;', $store->get('/p/src\\extra.phel'));
    }
}
