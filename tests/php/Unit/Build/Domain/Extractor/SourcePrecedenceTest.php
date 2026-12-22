<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Extractor;

use Phel\Build\Domain\Extractor\SourcePrecedence;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function dirname;
use function getcwd;
use function ltrim;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;
use function touch;

final class SourcePrecedenceTest extends TestCase
{
    use RemoveDirTrait;

    /**
     * @param array<string, string> $files namespaces by file, `in-ns` ones with a `+`
     * @param list<string>          $kept
     */
    #[DataProvider('provideGuessed')]
    public function test_a_guessed_file_replaces_another_one_only_at_the_path_of_its_namespace(array $files, array $kept): void
    {
        $precedence = new SourcePrecedence(['/phel/src', '/home/src/checkout/src'], ['/home/src', '/home/src/phel', '/home/tests']);

        self::assertSame($kept, $this->filesOf($precedence->apply($this->infos($files), ['/phel/src', '/home/src'])));
    }

    public static function provideGuessed(): iterable
    {
        $library = ['/phel/src/phel/walk.phel' => 'phel.walk'];

        yield 'the copy of another project' => [
            [...$library, '/home/src/other/out/phel/walk.phel' => 'phel.walk', '/home/src/other/out/phel/walk/a.phel' => '+phel.walk'],
            ['/phel/src/phel/walk.phel'],
        ];
        yield 'its own one, also with a hyphen or as cljc' => [
            [...$library, '/phel/src/phel/my-walk.phel' => 'phel.my-walk', '/home/tests/phel/walk.cljc' => 'phel.walk', '/home/tests/phel/my_walk.phel' => 'phel.my-walk'],
            ['/phel/src/phel/walk.phel', '/phel/src/phel/my-walk.phel', '/home/tests/phel/walk.cljc', '/home/tests/phel/my_walk.phel'],
        ];
        yield 'its own one in src/phel, with a part' => [
            [...$library, '/home/src/phel/walk.phel' => 'phel.walk', '/home/src/phel/walk/a.phel' => '+phel.walk', '/home/src/x/phel/walk/b.phel' => '+phel.walk'],
            ['/phel/src/phel/walk.phel', '/home/src/phel/walk.phel', '/home/src/phel/walk/a.phel'],
        ];
        yield 'the library is below the guessed directory' => [
            ['/home/src/checkout/src/phel/core.phel' => 'phel.core', '/home/src/checkout/src/phel/core/a.phel' => '+phel.core', '/home/src/other/out/phel/core.phel' => 'phel.core'],
            ['/home/src/checkout/src/phel/core.phel', '/home/src/checkout/src/phel/core/a.phel'],
        ];
        yield 'two of its own, which the scan reports' => [
            ['/home/src/a.phel' => 'app.main', '/home/src/b.phel' => 'app.main', '/home/src/parts/c.phel' => '+app.main'],
            ['/home/src/a.phel', '/home/src/b.phel', '/home/src/parts/c.phel'],
        ];
        yield 'a directory that the user typed' => [
            [...$library, '/typed/walk.phel' => 'phel.walk'],
            ['/phel/src/phel/walk.phel', '/typed/walk.phel'],
        ];
    }

    public function test_a_loose_file_replaces_nothing(): void
    {
        $here = (string) getcwd();
        $files = [
            '/phel/src/phel/walk.phel' => 'phel.walk',
            $here . '/src/app.phel' => 'app',
            $here . '/phel/walk.phel' => 'phel.walk',
            $here . '/app.phel' => 'app',
            $here . '/helper.phel' => 'helper',
        ];
        $kept = ['/phel/src/phel/walk.phel', $here . '/src/app.phel', $here . '/helper.phel'];

        foreach ([new SourcePrecedence(['/phel/src', $here . '/src']), new SourcePrecedence(['/phel/src'], [$here . '/src'])] as $precedence) {
            self::assertSame($kept, $this->filesOf($precedence->apply($this->infos($files), ['/phel/src', $here . '/src', $here])));
        }
    }

    public function test_a_config_can_name_the_working_directory_or_one_above(): void
    {
        $here = (string) getcwd();
        $files = ['/phel/src/phel/walk.phel' => 'phel.walk', $here . '/x/walk.phel' => 'phel.walk'];

        foreach ([$here, dirname($here)] as $configured) {
            $precedence = new SourcePrecedence(['/phel/src', $configured]);

            self::assertSame(['/phel/src/phel/walk.phel', $here . '/x/walk.phel'], $this->filesOf($precedence->apply($this->infos($files), ['/phel/src', $here])));
            self::assertSame([], $precedence->keyFor(['/phel/src', $here]));
        }
    }

    public function test_the_key_tells_guessed_and_loose_directories_from_named_ones(): void
    {
        $here = (string) getcwd();

        self::assertSame([], new SourcePrecedence(['/a'])->keyFor(['/a']));
        self::assertSame(['/a'], new SourcePrecedence([], ['/a'])->keyFor(['/a']));
        self::assertSame(['loose'], new SourcePrecedence(['/a'])->keyFor(['/a', $here]));
    }

    public function test_it_knows_when_a_guessed_directory_has_a_file_for_a_namespace(): void
    {
        $directory = sys_get_temp_dir() . '/phel-guessed-' . bin2hex(random_bytes(6));
        mkdir($directory . '/src/phel', recursive: true);
        touch($directory . '/src/phel/walk.phel');
        touch($directory . '/walk.phel');

        try {
            foreach ([$directory . '/src', $directory . '/src/phel'] as $guessed) {
                $precedence = new SourcePrecedence([], [$guessed]);
                self::assertTrue($precedence->isReplaced('phel.walk'), $guessed);
                self::assertFalse($precedence->isReplaced('phel.core'), $guessed);
            }

            self::assertFalse(new SourcePrecedence([], [$directory . '/src'])->isReplaced('walk'), 'a file beside the directory');
        } finally {
            $this->removeDir($directory);
        }
    }

    /**
     * @param array<string, string> $files
     *
     * @return list<NamespaceInformation>
     */
    private function infos(array $files): array
    {
        $infos = [];
        foreach ($files as $file => $namespace) {
            $infos[] = new NamespaceInformation($file, ltrim($namespace, '+'), [], $namespace[0] !== '+');
        }

        return $infos;
    }

    /**
     * @param list<NamespaceInformation> $infos
     *
     * @return list<string>
     */
    private function filesOf(array $infos): array
    {
        return array_map(static fn(NamespaceInformation $info): string => $info->getFile(), $infos);
    }
}
