<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel;
use Phel\Build\Application\NamedFileError;
use Phel\Build\Application\NamespaceExtractor;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Exceptions\CompilerException;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;

final class NamedFileErrorTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    public static function setUpBeforeClass(): void
    {
        Phel::bootstrap(__DIR__);
    }

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/phel-named-file-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/app', recursive: true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_it_gives_the_place_of_the_error_in_the_file(): void
    {
        foreach (['(ns app.my-lib', '(ns app.my-lib (:foo bar))'] as $source) {
            $error = $this->errorFor('/app/my_lib.phel', $source);

            self::assertInstanceOf(CompilerException::class, $error, $source);
            self::assertSame($this->directory . '/app/my_lib.phel', $error->getCodeSnippet()->getStartLocation()->getFile());
        }
    }

    public function test_a_file_without_an_ns_form_is_an_error_too(): void
    {
        // Which exception it is depends on whether `println` is known already.
        $error = $this->errorFor('/app/my-lib.cljc', '(println 1)');

        self::assertStringContainsString('/app/my-lib.cljc', $error?->getMessage() ?? '');
        self::assertStringContainsString('(ns ...)', $error?->getMessage() ?? '');
    }

    public function test_it_says_nothing_about_other_files(): void
    {
        self::assertNull($this->errorFor('/app/my-lib.phel', '(ns app.other)'), 'it can be read');
        self::assertNull($this->errorFor('/app/x.phel', '(ns app.my-lib'), 'it has another name');
    }

    private function errorFor(string $file, string $source): ?RuntimeException
    {
        file_put_contents($this->directory . $file, $source);
        $extractor = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo());

        return new NamedFileError($extractor)->find('app.my-lib', ['/nowhere', $this->directory]);
    }
}
