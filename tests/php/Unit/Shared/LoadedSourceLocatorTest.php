<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel\Shared\LoadedSourceLocator;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class LoadedSourceLocatorTest extends TestCase
{
    use RemoveDirTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/phel-locator-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    /**
     * The files are in the order in which they win: each one is found when those
     * before it are gone.
     *
     * @param list<string> $filesInOrder
     */
    #[DataProvider('provideOrders')]
    public function test_the_order_of_the_places(string $namespace, string $path, string $directory, string $callerFile, array $filesInOrder): void
    {
        $locator = new LoadedSourceLocator(fn(): array => array_map($this->in(...), ['src', 'lib']));
        array_map($this->write(...), $filesInOrder);

        foreach ($filesInOrder as $file) {
            self::assertSame($this->in($file), $locator->locate($namespace, $path, $this->in($directory), $this->in($callerFile)));
            unlink($this->in($file));
        }

        self::assertNull($locator->locate($namespace, $path, $this->in($directory), $this->in($callerFile)));
    }

    public static function provideOrders(): iterable
    {
        yield 'beside the namespace, the source directories, beside the caller' => [
            'app.main', 'main/part', 'lib/app', 'lib/app/main/one.phel',
            ['lib/app/main/part.phel', 'src/app/main/part.phel', 'src/main/part.phel', 'lib/main/part.phel', 'lib/app/app/main/part.phel', 'lib/app/main/main/part.phel'],
        ];
        yield 'a script outside the source directories' => [
            'solo.main', 'solo/part', 'scripts', 'scripts/solo.phel',
            ['scripts/solo/part.phel', 'src/solo/solo/part.phel', 'src/solo/part.phel', 'lib/solo/solo/part.phel', 'lib/solo/part.phel', 'scripts/solo/solo/part.phel'],
        ];
        yield 'from the root' => [
            'app.main', '/shared/extra', 'lib/app', 'lib/app/main.phel',
            ['lib/shared/extra.phel', 'src/shared/extra.phel', 'lib/app/shared/extra.phel', 'lib/app/app/shared/extra.phel'],
        ];
        yield 'from the root, when the source directory stands for the namespace' => [
            'app.main', '/shared/extra', 'src', 'src/main.phel',
            ['src/shared/extra.phel', 'lib/shared/extra.phel', 'src/app/shared/extra.phel'],
        ];
    }

    public function test_code_without_a_file_looks_in_the_source_directories_first(): void
    {
        $this->write('src/helper.phel');
        $this->write('here/helper.phel');
        $locator = new LoadedSourceLocator(fn(): array => [$this->in('src')]);

        self::assertSame($this->in('src/helper.phel'), $locator->locate('user', 'helper', null, $this->in('here/string')));

        unlink($this->in('src/helper.phel'));
        self::assertSame($this->in('here/helper.phel'), $locator->locate('user', 'helper', null, $this->in('here/string')));
        self::assertNull($locator->locate('user', 'helper', null));
    }

    public function test_the_first_extension_wins_in_each_place(): void
    {
        $this->write('src/app/part.phel');
        $this->write('out/app/part.phel');
        $this->write('out/app/part.php');
        $locator = new LoadedSourceLocator(fn(): array => [$this->in('src')]);

        self::assertSame($this->in('out/app/part.php'), $locator->locate('app.main', 'part', $this->in('out/app'), null, ['.php', '.phel']));
        self::assertSame($this->in('src/app/part.phel'), $locator->locate('app.main', 'part', $this->in('src/app'), null, ['.php', '.phel']));
    }

    public function test_the_source_directories_are_not_asked_for_what_is_beside_the_namespace(): void
    {
        $this->write('src/my-app/main/part.phel');
        $locator = new LoadedSourceLocator(static fn(): array => self::fail('asked'));

        self::assertSame($this->in('src/my-app/main/part.phel'), $locator->locate('my-app.main', 'main/part', $this->in('src/my-app')));
    }

    private function in(string $path): string
    {
        return $this->root . '/' . $path;
    }

    private function write(string $path): void
    {
        $file = $this->in($path);
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o755, true);
        }

        file_put_contents($file, '');
    }
}
