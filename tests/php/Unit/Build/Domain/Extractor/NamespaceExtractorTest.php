<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Extractor;

use Phel\Build\Application\NamespaceExtractor;
use Phel\Build\Domain\Extractor\ExcludedScanPaths;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Phel;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\CapturesDeprecationsTrait;
use PhelTest\Support\Paths;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function basename;
use function dirname;
use function realpath;
use function sprintf;

final class NamespaceExtractorTest extends TestCase
{
    use CapturesDeprecationsTrait;
    use RemoveDirTrait;

    /** @var list<string> */
    private array $tempDirs = [];

    public static function setUpBeforeClass(): void
    {
        Phel::bootstrap(__DIR__);
    }

    protected function tearDown(): void
    {
        $this->stopCapturingDeprecations();
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
    }

    public function test_get_namespace_from_file(): void
    {
        $fileContent = '(ns get\\ns\\from\\file)';
        $result = $this->extractNamespace($fileContent);

        $this->assertSame('get.ns.from.file', $result->getNamespace());
        $this->assertSame(['phel.core'], $result->getDependencies());
    }

    public function test_an_unreadable_directory_does_not_hide_the_ones_beside_it(): void
    {
        $dir = realpath(sys_get_temp_dir()) . '/phel-extractor-unreadable-' . uniqid();
        $this->tempDirs[] = $dir;
        foreach (['aaa', 'locked', 'zzz'] as $name) {
            mkdir($dir . '/' . $name, 0777, true);
            file_put_contents($dir . '/' . $name . '/file.phel', '(ns app.' . $name . ')');
        }

        chmod($dir . '/locked', 0);
        try {
            if (is_readable($dir . '/locked')) {
                self::markTestSkipped('chmod has no effect (running as root or on Windows)');
            }

            $extractor = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo());
            $namespaces = array_map(
                static fn(NamespaceInformation $info): string => $info->getNamespace(),
                $extractor->getNamespacesFromDirectories([$dir]),
            );
        } finally {
            chmod($dir . '/locked', 0777);
        }

        self::assertEqualsCanonicalizing(['app.aaa', 'app.zzz'], $namespaces);
    }

    public function test_a_strict_scan_names_what_cannot_be_read(): void
    {
        $dir = realpath(sys_get_temp_dir()) . '/phel-extractor-strict-' . uniqid();
        $this->tempDirs[] = $dir;
        mkdir($dir . '/app/locked', 0777, true);
        mkdir($dir . '/node_modules');
        file_put_contents($dir . '/app/main.phel', '(ns app.main)');
        file_put_contents($dir . '/app/locked/extra.phel', '(ns app.locked.extra)');
        $extractor = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo());

        chmod($dir . '/node_modules', 0);
        try {
            if (is_readable($dir . '/node_modules')) {
                self::markTestSkipped('chmod has no effect (running as root or on Windows)');
            }

            self::assertCount(2, $extractor->getNamespacesFromDirectories([$dir], true), 'a directory that is never scanned');

            foreach ([0, 0o444] as $mode) {
                chmod($dir . '/app/locked', $mode);
                self::assertSame('Cannot read directory: ' . $dir . '/app/locked', $this->strictScanError($extractor, $dir));
            }

            $ofProject = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo(), projectRoot: $dir);
            self::assertNull($this->strictScanError($ofProject, $dir), 'the project root can hold directories of others');
            self::assertNull($this->strictScanError($ofProject, dirname($dir) . '/' . basename($dir) . '/../' . basename($dir)));
            self::assertNotNull($this->strictScanError($ofProject, $dir . '/app'));
            $ofSibling = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo(), projectRoot: $dir . '/node_modules');
            self::assertNull($this->strictScanError($ofSibling, $dir), 'a directory above the project root');
            $ignoring = new NamespaceExtractor(new CompilerFacade(), new TopologicalNamespaceSorter(), new SystemFileIo(), ignoredPaths: ['app/locked']);
            self::assertNull($this->strictScanError($ignoring, $dir), 'left out on purpose');

            chmod($dir . '/app', 0o444);
            self::assertSame('Cannot read directory: ' . $dir . '/app', $this->strictScanError($ofProject, $dir . '/app'));
            chmod($dir . '/app', 0o777);

            chmod($dir . '/app/locked', 0777);
            chmod($dir . '/app/locked/extra.phel', 0);
            self::assertStringContainsString('extra.phel', (string) $this->strictScanError($ofProject, $dir));
        } finally {
            chmod($dir . '/node_modules', 0777);
            chmod($dir . '/app', 0777);
            chmod($dir . '/app/locked', 0777);
            chmod($dir . '/app/locked/extra.phel', 0666);
        }
    }

    public function test_get_namespace_from_file_with_dependencies(): void
    {
        $fileContent = '(ns get\\ns\\from\\file (:require phel\html))';
        $result = $this->extractNamespace($fileContent);

        $this->assertSame('get.ns.from.file', $result->getNamespace());
        $this->assertSame(['phel.core', 'phel.html'], $result->getDependencies());
    }

    public function test_get_namespace_from_file_with_in_ns(): void
    {
        $fileContent = '(in-ns get\\ns\\from\\file)';
        $result = $this->extractNamespace($fileContent);

        $this->assertSame('get.ns.from.file', $result->getNamespace());
        $this->assertSame(['phel.core'], $result->getDependencies());
    }

    public function test_get_namespace_from_file_not_parsable(): void
    {
        $this->expectException(ExtractorException::class);
        $fileContent = '(';
        $this->extractNamespace($fileContent);
    }

    public function test_get_namespace_from_file_empty_file(): void
    {
        $this->expectException(ExtractorException::class);
        $fileContent = '';
        $this->extractNamespace($fileContent);
    }

    public function test_get_namespace_from_file_no_namespace_node(): void
    {
        $this->expectException(ExtractorException::class);
        $fileContent = '(php/+ 1 1)';
        $this->extractNamespace($fileContent);
    }

    public function test_an_inst_literal_as_first_form_is_a_file_without_namespace(): void
    {
        $this->expectException(ExtractorException::class);
        $this->extractNamespace('#inst "2026-01-01T00:00:00Z"');
    }

    public function test_unresolved_symbol_in_a_first_form_that_is_not_ns_names_the_missing_ns(): void
    {
        try {
            $this->extractNamespace("(no-such-macro helper [] 1)\n(ns app\\main)");
            self::fail('Expected a MissingNsFormException.');
        } catch (MissingNsFormException $missingNsFormException) {
            $previous = $missingNsFormException->getPrevious();

            self::assertInstanceOf(AnalyzerException::class, $previous);
            self::assertSame(ErrorCode::UNDEFINED_SYMBOL, $previous->getErrorCode());
            self::assertStringContainsString('does not start with an (ns ...) form', $missingNsFormException->getMessage());
        }
    }

    #[DataProvider('providerUnresolvableNamesThatAreNotSymbolReads')]
    public function test_an_unresolvable_name_that_is_not_a_symbol_read_is_not_a_missing_ns(string $firstForm): void
    {
        try {
            $this->extractNamespace($firstForm . "\n(ns app\\main)");
            self::fail('Expected an AnalyzerException.');
        } catch (AnalyzerException $analyzerException) {
            self::assertSame(ErrorCode::UNDEFINED_SYMBOL, $analyzerException->getErrorCode());
        }
    }

    public static function providerUnresolvableNamesThatAreNotSymbolReads(): iterable
    {
        yield 'var target' => ['(var nope)'];
        yield 'catch type' => ['(try 1 (catch nope e 2))'];
    }

    public function test_other_analyzer_errors_in_a_first_form_that_is_not_ns_are_left_alone(): void
    {
        $this->expectException(AnalyzerException::class);
        $this->extractNamespace('(def)');
    }

    public function test_get_namespace_from_file_unlexable_content_throws(): void
    {
        $this->expectException(ExtractorException::class);
        $fileContent = '## markdown-style comments are not valid phel';
        $this->extractNamespace($fileContent);
    }

    public function test_parse_failure_keeps_the_underlying_reason(): void
    {
        try {
            $this->extractNamespace('## markdown-style comments are not valid phel');
            self::fail('Expected an ExtractorException.');
        } catch (ExtractorException $extractorException) {
            $previous = $extractorException->getPrevious();

            self::assertInstanceOf(CompilerException::class, $previous);
            self::assertInstanceOf(LexerValueException::class, $previous->getNestedException());
            self::assertStringContainsString(
                $previous->getMessage(),
                $extractorException->getMessage(),
                'The lexer/parser reason must survive into the ExtractorException message.',
            );
        }
    }

    public function test_scan_skips_unparseable_files(): void
    {
        $dir = $this->tempDir();
        mkdir($dir, 0777, true);

        $goodPath = $dir . '/good.phel';
        $badPath = $dir . '/bad.phel';

        file_put_contents($goodPath, '(ns good\\ns)');
        file_put_contents($badPath, '## not valid phel, lexer will throw');

        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
        );

        $infos = $nsExtractor->getNamespacesFromDirectories([$dir]);

        self::assertCount(1, $infos, 'Malformed file must be skipped, good file still returned.');
        self::assertSame('good.ns', $infos[0]->getNamespace());
    }

    public function test_scan_skips_a_file_that_does_not_start_with_an_ns_form(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/sub', 0777, true);

        $goodPath = $dir . '/good.phel';
        $strayPath = $dir . '/sub/stray.cljc';

        file_put_contents($goodPath, '(ns good.ns)');
        file_put_contents($strayPath, "(defn x [] 1)\n");
        $badLetPath = $dir . '/sub/bad-let.cljc';
        file_put_contents($badLetPath, "(let [a] a)\n");

        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
        );

        try {
            $infos = $nsExtractor->getNamespacesFromDirectories([$dir]);
        } finally {
            unlink($goodPath);
            unlink($strayPath);
            unlink($badLetPath);
            rmdir($dir . '/sub');
            rmdir($dir);
        }

        self::assertCount(1, $infos, 'A file with no ns form is not a namespace; the scan goes on without it.');
        self::assertSame('good.ns', $infos[0]->getNamespace());
    }

    public function test_an_ns_form_that_does_not_analyse_is_located_in_its_file(): void
    {
        try {
            $this->extractNamespace("(ns app.bad\n  (:require [phel.string :refer :all]))");
            self::fail('Expected a CompilerException.');
        } catch (CompilerException $compilerException) {
            $nested = $compilerException->getNestedException();
            self::assertStringContainsString(':refer :all is not supported', $nested->getMessage());
            self::assertSame(ErrorCode::INVALID_SPECIAL_FORM, $nested->getErrorCode());
            self::assertSame(2, $nested->getStartLocation()?->getLine());
            self::assertSame(
                realpath(sys_get_temp_dir()),
                realpath(dirname($nested->getStartLocation()?->getFile())),
                'macOS resolves /var to /private/var, so both sides are resolved',
            );
        }
    }

    public function test_scan_skips_a_file_whose_ns_form_does_not_analyse_unless_asked_to_fail(): void
    {
        $dir = $this->tempDir();
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/good.phel', '(ns good.ns)');
        file_put_contents($dir . '/bad.phel', '(ns bad.ns (:require [phel.string :refer :all]))');

        try {
            $infos = $this->newExtractor()->getNamespacesFromDirectories([$dir]);
            self::assertSame(['good.ns'], array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $infos));

            $this->expectException(CompilerException::class);
            $this->newExtractor()->getNamespacesFromDirectories([$dir], failOnInvalidNsForm: true);
        } finally {
            unlink($dir . '/good.phel');
            unlink($dir . '/bad.phel');
            rmdir($dir);
        }
    }

    public function test_primary_ns_file_comes_before_its_in_ns_siblings(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/split', 0777, true);

        $primaryPath = $dir . '/main.phel';
        $secondaryPath = $dir . '/split/part.phel';

        // Intentionally write the secondary first so directory-scan order
        // does not accidentally put the primary first on its own.
        file_put_contents($secondaryPath, '(in-ns split\\ns)');
        file_put_contents($primaryPath, '(ns split\\ns)');

        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
        );

        $infos = $nsExtractor->getNamespacesFromDirectories([$dir]);

        $matches = array_values(array_filter(
            $infos,
            static fn(NamespaceInformation $i): bool => $i->getNamespace() === 'split.ns',
        ));

        self::assertCount(2, $matches, 'Both primary and secondary files must be surfaced for build emission.');
        self::assertTrue(
            $matches[0]->isPrimaryDefinition(),
            'Primary `(ns ...)` file must come before any `(in-ns ...)` sibling.',
        );
        self::assertStringEndsWith(Paths::native('/main.phel'), $matches[0]->getFile());
        self::assertFalse($matches[1]->isPrimaryDefinition());
        self::assertStringEndsWith(Paths::native('/split/part.phel'), $matches[1]->getFile());
    }

    public function test_a_file_reached_through_two_scanned_dirs_is_read_once(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/split', 0777, true);
        file_put_contents($dir . '/main.phel', '(ns split\\ns)');
        file_put_contents($dir . '/split/part.phel', '(in-ns split\\ns)');

        $warnings = [];
        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
            warningWriter: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        try {
            $infos = $nsExtractor->getNamespacesFromDirectories([$dir, $dir . '/split', $dir], failOnInvalidNsForm: true);
        } finally {
            unlink($dir . '/split/part.phel');
            unlink($dir . '/main.phel');
            rmdir($dir . '/split');
            rmdir($dir);
        }

        self::assertSame(
            ['main.phel', 'part.phel'],
            array_map(static fn(NamespaceInformation $i): string => basename($i->getFile()), $infos),
        );
        self::assertSame([], $warnings);
    }

    public function test_the_same_namespace_in_two_files_still_warns(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/a', 0777, true);
        mkdir($dir . '/b', 0777, true);
        file_put_contents($dir . '/a/dup.phel', '(ns dup\\ns)');
        file_put_contents($dir . '/b/dup.phel', '(ns dup\\ns)');

        $warnings = [];
        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
            warningWriter: static function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            },
        );

        try {
            $nsExtractor->getNamespacesFromDirectories([$dir . '/a', $dir . '/b']);
        } finally {
            unlink($dir . '/a/dup.phel');
            unlink($dir . '/b/dup.phel');
            rmdir($dir . '/a');
            rmdir($dir . '/b');
            rmdir($dir);
        }

        self::assertCount(1, $warnings);
        self::assertStringContainsString("Namespace 'dup.ns' is defined in multiple locations", $warnings[0]);
    }

    public function test_scan_skips_configured_output_subdirectory(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/out/phel', 0777, true);

        $sourcePath = $dir . '/src.phel';
        $outputCopyPath = $dir . '/out/phel/src.phel';

        file_put_contents($sourcePath, '(ns app\\main)');
        file_put_contents($outputCopyPath, '(ns app\\main)');

        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
            new ExcludedScanPaths(destDirBasename: 'out'),
        );

        $infos = $nsExtractor->getNamespacesFromDirectories([$dir]);

        self::assertCount(1, $infos, 'Output subtree must not be walked.');
        self::assertStringEndsWith(Paths::native('/src.phel'), $infos[0]->getFile());
    }

    public function test_scan_skips_absolute_excluded_directory(): void
    {
        $dir = $this->tempDir();
        mkdir($dir . '/vendor-build', 0777, true);

        $sourcePath = $dir . '/src.phel';
        $excludedPath = $dir . '/vendor-build/copy.phel';

        file_put_contents($sourcePath, '(ns app\\main)');
        file_put_contents($excludedPath, '(ns app\\main)');

        $nsExtractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
            new ExcludedScanPaths(excludedDirectories: [$dir . '/vendor-build']),
        );

        $infos = $nsExtractor->getNamespacesFromDirectories([$dir]);

        self::assertCount(1, $infos, 'Excluded directory subtree must not be walked.');
        self::assertStringEndsWith(Paths::native('/src.phel'), $infos[0]->getFile());
    }

    public function test_unreadable_file_raises_an_extractor_exception(): void
    {
        // Asking for one specific file must still fail loudly - only the
        // directory scan is allowed to skip.
        $this->expectException(ExtractorException::class);
        $this->expectExceptionMessageMatches('~Cannot read file: .*does-not-exist\.phel~');

        $this->newExtractor()->getNamespaceFromFile(
            sys_get_temp_dir() . '/phel-does-not-exist.phel',
        );
    }

    public function test_directory_scan_skips_a_file_that_vanished_mid_scan(): void
    {
        // A file listed by the scan can be deleted before it is read - another
        // process writing a temp `.phel` and removing it is enough. The scan
        // must skip it and still return the namespaces it could read.
        $dir = sys_get_temp_dir() . '/phel-vanishing-' . bin2hex(random_bytes(8));
        mkdir($dir, 0o777, true);
        file_put_contents($dir . '/kept.phel', '(ns vanishing\\kept)');

        $vanishing = $dir . '/vanishing.phel';
        file_put_contents($vanishing, '(ns vanishing\\gone)');

        $extractor = new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            // Matched on basename: the scan realpaths the directory first, and
            // on macOS sys_get_temp_dir() resolves /var -> /private/var, so the
            // path the scan hands us is not the string we wrote.
            new readonly class(basename($vanishing)) implements FileContentsIoInterface {
                public function __construct(private string $vanishingName) {}

                public function getContents(string $filename): string
                {
                    if (basename($filename) === $this->vanishingName) {
                        throw new RuntimeException(sprintf('Unable to read file "%s".', $filename));
                    }

                    return new SystemFileIo()->getContents($filename);
                }

                public function putContents(string $filename, string $content): void
                {
                    new SystemFileIo()->putContents($filename, $content);
                }

                public function removeFile(string $filename): void
                {
                    new SystemFileIo()->removeFile($filename);
                }
            },
        );

        try {
            $infos = $extractor->getNamespacesFromDirectories([$dir]);
        } finally {
            @unlink($dir . '/kept.phel');
            @unlink($vanishing);
            @rmdir($dir);
        }

        $namespaces = array_map(
            static fn(NamespaceInformation $i): string => $i->getNamespace(),
            $infos,
        );

        self::assertSame(['vanishing.kept'], $namespaces);
    }

    public function test_extracting_a_namespace_reports_no_deprecation(): void
    {
        $this->startCapturingDeprecations();
        $filePath = tempnam(sys_get_temp_dir(), self::class);
        file_put_contents($filePath, '(ns extracted\\ns)');

        try {
            $info = $this->newExtractor()->getNamespaceFromFile($filePath);
        } finally {
            unlink($filePath);
        }

        self::assertSame('extracted.ns', $info->getNamespace());
        self::assertSame([], $this->capturedDeprecations());
    }

    private function newExtractor(): NamespaceExtractor
    {
        return new NamespaceExtractor(
            new CompilerFacade(),
            new TopologicalNamespaceSorter(),
            new SystemFileIo(),
        );
    }

    private function extractNamespace(string $code): NamespaceInformation
    {
        $filePath = tempnam(sys_get_temp_dir(), self::class);
        file_put_contents($filePath, $code);

        try {
            return $this->newExtractor()->getNamespaceFromFile($filePath);
        } finally {
            unlink($filePath);
        }
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/phel-extractor-test-' . uniqid();
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function strictScanError(NamespaceExtractor $extractor, string $dir): ?string
    {
        try {
            $extractor->getNamespacesFromDirectories([$dir], true);
        } catch (ExtractorException $extractorException) {
            return $extractorException->getMessage();
        }

        return null;
    }
}
