<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Extractor;

use Phel\Build\Domain\Extractor\SourcePathResolver;
use PHPUnit\Framework\TestCase;

use function array_map;
use function shuffle;
use function str_replace;

final class SourcePathResolverTest extends TestCase
{
    /**
     * A build of the same source has the same output on every machine.
     */
    public function test_files_have_one_order_on_every_file_system(): void
    {
        $sorted = ['/src/a/1.phel', '/src/a/b.phel', '/src/a1.phel', '/src/core-ext.phel', '/src/core.phel', '/src/core/x.phel', '/src/core2.phel'];
        $listed = $sorted;
        shuffle($listed);

        self::assertSame($sorted, SourcePathResolver::inOrder($listed));

        $onWindows = static fn(array $paths): array => array_map(static fn(string $path): string => str_replace('/', '\\', $path), $paths);
        self::assertSame($onWindows($sorted), SourcePathResolver::inOrder($onWindows($listed)));
    }
}
