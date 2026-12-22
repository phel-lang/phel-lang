<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel;
use Phel\Build\Application\MissingRequireReporter;
use Phel\Build\Application\NamedFileError;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class MissingRequireReporterTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        Phel::bootstrap(__DIR__);
    }

    public function test_a_requirer_with_no_source_file_gets_the_bare_message(): void
    {
        $error = $this->reporter()->error('Cannot find namespace', 'app.helpers', 'repl', []);

        self::assertInstanceOf(ExtractorException::class, $error);
        self::assertSame('Cannot find namespace', $error->getMessage());
    }

    public function test_a_namespace_the_ns_form_does_not_name_gets_the_bare_message(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phel-missing-ns');
        file_put_contents($file, "(ns app.util)\n");

        try {
            $error = $this->reporter()->error('Cannot find namespace', 'app.helpers', $file, []);
        } finally {
            unlink($file);
        }

        self::assertInstanceOf(ExtractorException::class, $error);
    }

    public function test_it_locates_a_flat_require_and_leaves_out_an_empty_search_note(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phel-missing-ns');
        file_put_contents($file, "(ns app.util\n  (:require app.helpers :as h))\n");

        try {
            $error = $this->reporter()->error('Cannot find namespace', 'app.helpers', $file, []);
        } finally {
            unlink($file);
        }

        self::assertInstanceOf(CompilerException::class, $error);
        self::assertSame(2, $error->getNestedException()->getStartLocation()?->getLine());
        self::assertNull($error->getNestedException()->getRelatedLocationNote());
    }

    public function test_the_search_note_names_windows_directories_under_the_working_directory_relative_to_it(): void
    {
        $cwd = str_replace('/', '\\', (string) getcwd());
        $file = (string) tempnam(sys_get_temp_dir(), 'phel-missing-ns');
        file_put_contents($file, "(ns app.util\n  (:require app.helpers :as h))\n");

        try {
            $error = $this->reporter(new PathContainment(windows: true))->error(
                'Cannot find namespace',
                'app.helpers',
                $file,
                [$cwd . '\\src\\phel', $cwd . '-other\\src'],
            );
        } finally {
            unlink($file);
        }

        self::assertInstanceOf(CompilerException::class, $error);
        self::assertSame(
            'searched: src/phel, ' . $cwd . '-other\\src',
            $error->getNestedException()->getRelatedLocationNote(),
        );
    }

    public function test_a_file_with_the_name_of_the_namespace_that_cannot_be_read_is_the_error(): void
    {
        $broken = ExtractorException::cannotParseFile('helpers.phel');
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespaceFromFile')->willThrowException($broken);
        $directory = sys_get_temp_dir() . '/phel-named-' . bin2hex(random_bytes(6));
        mkdir($directory);
        touch($directory . '/helpers.phel');

        try {
            $reporter = new MissingRequireReporter(new CompilerFacade(), new NamedFileError($extractor));

            self::assertSame($broken, $reporter->error('Cannot find namespace', 'helpers', 'repl', ['/nowhere', $directory]));
            self::assertSame('Cannot find namespace', $reporter->error('Cannot find namespace', 'other', 'repl', [$directory])->getMessage());
        } finally {
            unlink($directory . '/helpers.phel');
            rmdir($directory);
        }
    }

    private function reporter(PathContainment $paths = new PathContainment()): MissingRequireReporter
    {
        return new MissingRequireReporter(
            new CompilerFacade(),
            new NamedFileError($this->createStub(NamespaceExtractorInterface::class)),
            $paths,
        );
    }
}
