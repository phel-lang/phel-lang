<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Closure;
use Phel;
use Phel\Build\Application\BundledNamespaceIndex;
use Phel\Build\Application\CachedNamespaceExtractor;
use Phel\Build\Application\DependenciesForNamespace;
use Phel\Build\Application\LooseFiles;
use Phel\Build\Application\MissingRequireReporter;
use Phel\Build\Application\NamedFileError;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\SourcePrecedence;
use Phel\Build\Domain\Extractor\TopologicalNamespaceSorter;
use Phel\Build\Infrastructure\Cache\NullNamespaceCache;
use Phel\Compiler\CompilerFacade;
use Phel\Lang\Registry;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\ErrorCode;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use function array_map;
use function basename;
use function bin2hex;
use function chdir;
use function dirname;
use function getcwd;
use function in_array;
use function mkdir;
use function random_bytes;
use function realpath;
use function strlen;
use function sys_get_temp_dir;
use function touch;
use function unlink;

final class DependenciesForNamespaceTest extends TestCase
{
    use RemoveDirTrait;

    /**
     * A missing-namespace message asks the real CompilerFacade for "did you
     * mean" names, which needs Gacela; without this the tests pass only after
     * another test happened to bootstrap it.
     */
    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
    }

    protected function tearDown(): void
    {
        Registry::getInstance()->clear();
    }

    public function test_returns_empty_for_unknown_namespace(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
            ]);

        $deps = $this->deps($extractor);
        $result = $deps->getDependenciesForNamespace(['/src'], ['foo']);

        self::assertSame([], $result);
    }

    public function test_returns_dependencies_for_existing_namespace(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('app.phel', 'app\\main', ['phel.core']),
            ]);

        $deps = $this->deps($extractor);
        $result = $deps->getDependenciesForNamespace(['/src'], ['app\\main']);

        self::assertCount(2, $result);
        self::assertSame('phel.core', $result[0]->getNamespace());
        self::assertSame('app\\main', $result[1]->getNamespace());
    }

    /**
     * Not in the order of the scan, which is up to the file system.
     */
    public function test_siblings_come_in_the_order_in_which_they_are_required(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')->willReturn([
            new NamespaceInformation('/core.phel', 'phel.core', []),
            new NamespaceInformation('/c.phel', 'app.c', ['phel.core']),
            new NamespaceInformation('/b.phel', 'app.b', ['app.c', 'phel.core']),
            new NamespaceInformation('/a.phel', 'app.a', ['phel.core']),
            new NamespaceInformation('/main.phel', 'app.main', ['app.a', 'app.b', 'app.c', 'phel.core']),
        ]);

        self::assertSame(
            ['phel.core', 'app.a', 'app.c', 'app.b', 'app.main'],
            $this->namesOf($this->deps($extractor)->getDependenciesForNamespace(['/'], ['app.main', 'phel.core'])),
        );
    }

    /**
     * `phel test` asks for the modules that a file names without a require.
     */
    public function test_wanted_modules_of_the_library_come_before_the_project(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')->willReturn([
            new NamespaceInformation('/core.phel', 'phel.core', []),
            new NamespaceInformation('/main.phel', 'app.main', ['phel.core']),
            new NamespaceInformation('/async.phel', 'phel.async', ['phel.core']),
        ]);

        self::assertSame(
            ['phel.core', 'phel.async', 'app.main'],
            $this->namesOf($this->deps($extractor)->getDependenciesForNamespace(['/'], ['app.main', 'phel.async'])),
        );
    }

    public function test_it_asserts_that_a_namespace_has_all_that_it_requires(): void
    {
        $infos = [
            new NamespaceInformation('/core.phel', 'phel.core', []),
            new NamespaceInformation('/main.phel', 'app.main', ['app.mid', 'phel.core']),
            new NamespaceInformation('/mid.phel', 'app.mid', ['phel.core']),
            new NamespaceInformation('/optional.phel', 'app.optional', ['acme.redis']),
        ];
        $deps = $this->deps($this->createStub(NamespaceExtractorInterface::class));

        $deps->assertComplete($infos, ['/src'], 'app.main');
        $deps->assertComplete($infos, ['/src'], 'app.nowhere');

        $this->expectExceptionMessage("Cannot find namespace 'acme.redis' required by 'app.optional'");
        $deps->assertComplete($infos, ['/src'], 'app\\optional');
    }

    public function test_a_cycle_that_the_scan_let_through_ends(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')->willReturn([
            new NamespaceInformation('/a.phel', 'app.a', ['app.b']),
            new NamespaceInformation('/b.phel', 'app.b', ['app.a']),
        ]);

        self::assertSame(['app.b', 'app.a'], $this->namesOf($this->deps($extractor)->getDependenciesForNamespace(['/'], ['app.a'])));
    }

    public function test_throws_when_resolved_namespace_requires_a_missing_namespace(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('app.phel', 'app\\main', ['phel.core', 'some.missing.ns']),
            ]);

        $deps = $this->deps($extractor);

        $this->expectException(ExtractorException::class);
        // The requiring namespace is reported in canonical dot form, whichever
        // separator its `(ns ...)` used.
        $this->expectExceptionMessage("Cannot find namespace 'some.missing.ns' required by 'app.main'");

        $deps->getDependenciesForNamespace(['/src'], ['app\\main']);
    }

    public function test_a_missing_require_points_at_the_namespace_in_the_requiring_file(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phel-missing-ns');
        file_put_contents($file, "(ns app.util\n  (:require [app.helpers :as h]))\n");

        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([new NamespaceInformation($file, 'app.util', ['app.helpers'])]);

        try {
            $this->deps($extractor)->getDependenciesForNamespace(['/src'], ['app.util']);
            self::fail('Expected a CompilerException.');
        } catch (CompilerException $compilerException) {
            $located = $compilerException->getNestedException();
            self::assertSame(ErrorCode::MISSING_NAMESPACE, $located->getErrorCode());
            self::assertStringStartsWith("Cannot find namespace 'app.helpers' required by 'app.util'", $located->getMessage());
            self::assertSame($file, $located->getStartLocation()?->getFile());
            self::assertSame(2, $located->getStartLocation()?->getLine());
            self::assertSame(13, $located->getStartLocation()?->getColumn());
            self::assertSame('searched: /src', $located->getRelatedLocationNote());
        } finally {
            unlink($file);
        }
    }

    public function test_clojure_set_require_resolves_to_phel_core(): void
    {
        // The clojure-test-suite requires `clojure.set`; Phel ships no
        // `phel.set`, its functions live in phel.core.
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('nnext.cljc', 'clojure.core-test.nnext', ['clojure.set']),
            ]);

        $result = $this->deps($extractor)->getDependenciesForNamespace(['/src'], ['clojure.core-test.nnext']);

        self::assertSame(
            ['phel.core', 'clojure.core-test.nnext'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_a_clojure_seed_resolves_to_its_phel_target(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('string.phel', 'phel.string', ['phel.core']),
            ]);

        $result = $this->deps($extractor)->getDependenciesForNamespace(['/src'], ['clojure.string']);

        self::assertSame(
            ['phel.core', 'phel.string'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_throws_with_a_suggestion_for_a_misspelled_phel_require(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('app.phel', 'app.main', ['phel.strng']),
            ]);

        $this->expectException(ExtractorException::class);
        $this->expectExceptionMessage("Cannot find namespace 'phel.strng' required by 'app.main'. Did you mean 'phel.string'?");

        $this->deps($extractor, ['phel.core', 'phel.string'])->getDependenciesForNamespace(['/src'], ['app.main']);
    }

    public function test_throws_for_a_phel_require_that_nothing_ships(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('app.phel', 'app.main', ['phel.nonexistent']),
            ]);

        $this->expectException(ExtractorException::class);
        $this->expectExceptionMessage("Cannot find namespace 'phel.nonexistent' required by 'app.main'.");

        $this->deps($extractor)->getDependenciesForNamespace(['/src'], ['app.main']);
    }

    public function test_throws_for_a_clojure_require_with_no_phel_target(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('app.phel', 'app.main', ['clojure.nothere']),
            ]);

        $this->expectException(ExtractorException::class);
        $this->expectExceptionMessage("Cannot find namespace 'clojure.nothere' required by 'app.main'.");

        $this->deps($extractor)->getDependenciesForNamespace(['/src'], ['app.main']);
    }

    public function test_does_not_throw_for_bundled_phel_require_absent_from_scan_index(): void
    {
        // A vendored build's scan can lack the stdlib; a `phel.*` namespace
        // shipped on the configured source or vendor dirs still resolves.
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('app.phel', 'app\\main', ['phel.core', 'phel.json']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['app\\main']);

        self::assertSame(
            ['phel.core', 'app\\main'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_does_not_throw_for_unresolved_seed_with_no_requiring_namespace(): void
    {
        // A seed that resolves to nothing is the caller's concern (the REPL
        // checks the empty result itself); only an unresolved *dependency* of
        // a resolved namespace is a broken require.
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
            ]);

        $deps = $this->deps($extractor);

        self::assertSame([], $deps->getDependenciesForNamespace(['/src'], ['some.missing.ns']));
    }

    public function test_does_not_throw_when_clojure_dependency_maps_to_a_bundled_phel_namespace(): void
    {
        // The extractor records `clojure.string` raw at cold scan time (the
        // `phel.string` target is not registered yet), but it resolves through
        // the same `clojure.* -> phel.*` remap the analyzer/runner use.
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('string.phel', 'phel.string', ['phel.core']),
                new NamespaceInformation('app.phel', 'app\\main', ['phel.core', 'clojure.string']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['app\\main']);

        self::assertSame(
            ['phel.core', 'phel.string', 'app\\main'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_resolves_a_seed_with_kebab_case_segments(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('lib.phel', 'fixtures.cross-require.lib', ['phel.core']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['fixtures.cross-require.lib']);

        self::assertSame(
            ['phel.core', 'fixtures.cross-require.lib'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_resolves_a_seed_given_with_the_legacy_backslash_separator(): void
    {
        // `Watch`'s file-change resolver hands over the backslash form; a plain
        // string match against the canonical dot form returned nothing at all,
        // with no error, so the reload was a silent no-op.
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('lib.phel', 'fixtures.cross-require.lib', ['phel.core']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['fixtures\\cross-require\\lib']);

        self::assertSame(
            ['phel.core', 'fixtures.cross-require.lib'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_resolves_a_dependency_declared_with_the_legacy_backslash_separator(): void
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('lib.phel', 'fixtures.cross-require.lib', ['phel.core']),
                new NamespaceInformation('app.phel', 'app.main', ['phel.core', 'fixtures\\cross-require\\lib']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['app.main']);

        self::assertSame(
            ['phel.core', 'fixtures.cross-require.lib', 'app.main'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    public function test_does_not_throw_when_required_namespace_is_already_registered(): void
    {
        // Namespaces already loaded into the runtime registry (e.g. a lazily
        // loaded bundled module) have no source file in the scan but are still
        // resolvable, so requiring them must not error.
        Registry::getInstance()->registerNamespace('already.loaded');

        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')
            ->willReturn([
                new NamespaceInformation('core.phel', 'phel.core', []),
                new NamespaceInformation('app.phel', 'app\\main', ['phel.core', 'already.loaded']),
            ]);

        $deps = $this->deps($extractor);

        $result = $deps->getDependenciesForNamespace(['/src'], ['app\\main']);

        self::assertSame(
            ['phel.core', 'app\\main'],
            array_map(static fn(NamespaceInformation $i): string => $i->getNamespace(), $result),
        );
    }

    /**
     * It can be a home directory, or hold other projects with their library.
     */
    public function test_the_working_directory_is_read_only_for_what_is_nowhere_else(): void
    {
        $scanned = [];
        $deps = $this->deps($this->extractorWithLooseHelper($scanned));
        $directories = ['/library', (string) getcwd()];

        self::assertSame(['phel.core', 'phel.string'], $this->namesOf($deps->getDependenciesForNamespace($directories, ['clojure.string'])));
        self::assertSame([['/library']], $scanned);

        self::assertSame(['phel.core', 'phel.string', 'helper'], $this->namesOf($deps->getDependenciesForNamespace($directories, ['phel.core', 'helper'])));
        self::assertContains($directories, $scanned);
    }

    public function test_a_configured_file_finds_what_it_requires_in_the_working_directory(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'phel-app');
        // With a source, the error of the first look names a place in it.
        file_put_contents($file, '(ns app (:require helper))');

        foreach (['/src/app.phel', $file] as $app) {
            $scanned = [];
            $deps = $this->deps($this->extractorWithLooseHelper($scanned, new NamespaceInformation($app, 'app', ['helper'])));

            $found = $deps->getDependenciesForNamespace(['/library', (string) getcwd()], ['app']);

            self::assertSame(['phel.core', 'phel.string', 'helper', 'app'], $this->namesOf($found));
        }

        unlink($file);
    }

    /**
     * Not even its neighbors are read, which can be a whole home directory.
     */
    public function test_a_loose_file_is_found_by_the_name_of_its_namespace(): void
    {
        $this->inTemporaryDirectory(['my_helper.phel', 'other.phel', 'a/b.phel', 'c.phel'], function (string $directory): void {
            $namespaces = ['my_helper.phel' => ['my-helper', ['a.b', 'phel.string']], 'a/b.phel' => ['a.b', []], 'other.phel' => ['not.other', []]];
            $scanned = [];
            $extractor = $this->extractorWithLooseHelper($scanned);
            $extractor->method('getNamespaceFromFile')->willReturnCallback(
                static function (string $file) use ($directory, $namespaces): NamespaceInformation {
                    [$namespace, $requires] = $namespaces[substr($file, strlen($directory) + 1)];

                    return new NamespaceInformation($file, $namespace, $requires);
                },
            );
            $deps = $this->deps($extractor);

            $found = $deps->getDependenciesForNamespace(['/library', $directory], ['my-helper']);
            self::assertSame(['a.b', 'phel.core', 'phel.string', 'my-helper'], $this->namesOf($found));
            self::assertNotContains(['/library', $directory], $scanned);

            // `other.phel` has another namespace in it, so the search goes on.
            $deps->getDependenciesForNamespace(['/library', $directory], ['other']);
            self::assertContains(['/library', $directory], $scanned);
        });
    }

    /**
     * Without a config, `src/` can hold every project of a home directory.
     */
    public function test_a_guessed_directory_is_read_only_for_what_is_not_elsewhere(): void
    {
        $this->inTemporaryDirectory(['src/phel/string.phel', 'src/clojure/edn.phel'], function (string $directory): void {
            $scanned = [];
            $named = ['/repl', '/library'];
            $configured = [...$named, $directory . '/src'];
            $deps = $this->deps(
                $this->extractorWithLooseHelper($scanned, new NamespaceInformation('/repl/startup.phel', 'user', ['phel.core']), new NamespaceInformation('/library/edn.phel', 'phel.edn', [])),
                precedence: new SourcePrecedence(['/library'], [$directory . '/src']),
            );

            foreach ([$configured, [...$configured, $directory]] as $directories) {
                self::assertSame(['phel.core', 'user'], $this->namesOf($deps->getDependenciesForNamespace($directories, ['user', 'phel.core'])));
                self::assertSame([$named], $scanned);
                $scanned = [];

                // It has a file for each of these.
                foreach (['phel.string', 'clojure.edn'] as $replaced) {
                    $deps->getDependenciesForNamespace($directories, [$replaced]);
                    self::assertSame([$named, $configured], $scanned, $replaced);
                    $scanned = [];
                }
            }
        });
    }

    public function test_a_root_layout_reads_the_working_directory_as_a_source_directory(): void
    {
        $scanned = [];
        $cwd = (string) getcwd();
        $deps = $this->deps($this->extractorWithLooseHelper($scanned), phelDirectories: ['/library', $cwd]);

        $deps->getDependenciesForNamespace(['/library', $cwd], ['phel.core']);

        self::assertSame([['/library', $cwd]], $scanned);
    }

    /**
     * Each `ns` form looks up what it requires, so a folder of loose files
     * would be read once for each of them.
     */
    public function test_the_directories_are_read_anew_only_for_a_missing_namespace(): void
    {
        $this->inTemporaryDirectory(['x-helper.phel'], function (string $directory): void {
            $read = [];
            $inner = $this->createStub(NamespaceExtractorInterface::class);
            // With other names than their namespaces, so the directory is read.
            $inner->method('getNamespaceFromFile')->willReturnCallback(static function (string $path) use (&$read): NamespaceInformation {
                $read[] = basename($path, '.phel');

                return new NamespaceInformation($path, substr(basename($path, '.phel'), 2), []);
            });
            $deps = $this->deps(new CachedNamespaceExtractor($inner, new NullNamespaceCache(), new TopologicalNamespaceSorter()));

            self::assertSame(['helper'], $this->namesOf($deps->getDependenciesForNamespace([$directory], ['helper'])));
            touch($directory . '/x-late.phel');
            $deps->getDependenciesForNamespace([$directory], ['helper']);
            self::assertSame(['x-helper'], $read);

            self::assertSame(['late'], $this->namesOf($deps->getDependenciesForNamespace([$directory], ['late'])));
        });
    }

    /**
     * @param list<string>          $files
     * @param Closure(string): void $test  runs in the directory
     */
    private function inTemporaryDirectory(array $files, Closure $test): void
    {
        $directory = realpath(sys_get_temp_dir()) . '/phel-loose-' . bin2hex(random_bytes(6));
        foreach ($files as $file) {
            @mkdir(dirname($directory . '/' . $file), recursive: true);
            touch($directory . '/' . $file);
        }

        $before = (string) getcwd();
        chdir($directory);

        try {
            $test($directory);
        } finally {
            chdir($before);
            $this->removeDir($directory);
        }
    }

    /**
     * @param list<list<string>> $scanned the directories of each scan
     */
    private function extractorWithLooseHelper(array &$scanned, NamespaceInformation ...$configured): NamespaceExtractorInterface&Stub
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespacesFromDirectories')->willReturnCallback(
            static function (array $directories) use (&$scanned, $configured): array {
                $scanned[] = $directories;

                return [
                    new NamespaceInformation('/library/core.phel', 'phel.core', []),
                    new NamespaceInformation('/library/string.phel', 'phel.string', ['phel.core']),
                    ...in_array(getcwd(), $directories, true)
                        ? [new NamespaceInformation('helper.phel', 'helper', ['phel.string'])]
                        : [],
                    ...$configured,
                ];
            },
        );

        return $extractor;
    }

    /**
     * @param list<NamespaceInformation> $infos
     *
     * @return list<string>
     */
    private function namesOf(array $infos): array
    {
        return array_map(static fn(NamespaceInformation $info): string => $info->getNamespace(), $infos);
    }

    /**
     * @param list<string> $bundled         namespaces shipped on the configured source and vendor dirs
     * @param list<string> $phelDirectories
     */
    private function deps(
        NamespaceExtractorInterface $extractor,
        array $bundled = ['phel.core', 'phel.json'],
        array $phelDirectories = [],
        SourcePrecedence $precedence = new SourcePrecedence(),
    ): DependenciesForNamespace {
        $bundledExtractor = $this->createStub(NamespaceExtractorInterface::class);
        $bundledExtractor->method('getNamespacesFromDirectories')->willReturn(array_map(
            static fn(string $ns): NamespaceInformation => new NamespaceInformation($ns . '.phel', $ns, []),
            $bundled,
        ));
        $commandFacade = $this->createStub(CommandFacadeInterface::class);
        $commandFacade->method('getSourceDirectories')->willReturn(['/phel/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn([]);
        $commandFacade->method('getAllPhelDirectories')->willReturn($phelDirectories);

        return new DependenciesForNamespace(
            $extractor,
            new BundledNamespaceIndex($bundledExtractor, $commandFacade, new CompilerFacade()),
            new MissingRequireReporter(new CompilerFacade(), new NamedFileError($extractor)),
            $commandFacade,
            new LooseFiles($extractor),
            new NamedFileError($extractor),
            $precedence,
        );
    }
}
