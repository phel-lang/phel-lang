<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Runner;

use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Lang\SourceLocation;
use Phel\Run\Domain\Runner\NamespaceCollector;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\CommandFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class NamespaceCollectorTest extends TestCase
{
    public function test_seeds_canonical_dot_form_for_phel_test(): void
    {
        $seeds = $this->captureSeedsForBundledScan(['phel.test', 'phel.async', 'phel.json']);

        self::assertContains('phel.test', $seeds);
        self::assertNotContains('phel\\test', $seeds);
    }

    public function test_seeds_every_bundled_namespace(): void
    {
        $seeds = $this->captureSeedsForBundledScan(
            ['phel.async', 'phel.html', 'phel.json', 'phel.test', 'app.helper'],
        );

        self::assertContains('app.main', $seeds);
        self::assertContains('phel.async', $seeds);
        self::assertContains('phel.html', $seeds);
        self::assertContains('phel.json', $seeds);
        self::assertContains('phel.test', $seeds);
        self::assertNotContains('app.helper', $seeds, 'Non-bundled namespaces must not be seeded.');
    }

    public function test_deduplicates_seeds(): void
    {
        $seeds = $this->captureSeedsForBundledScan(
            ['phel.test', 'phel.async'],
            extractedFromFileNamespace: 'phel.async',
        );

        $unique = array_values(array_unique($seeds));
        sort($unique);

        self::assertSame(['phel.async', 'phel.test'], $unique);
    }

    public function test_appends_namespace_info_for_path_dropped_by_dependency_walk(): void
    {
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn(['/vendor']);
        $commandFacade->method('getTestDirectories')->willReturn(['/tests']);

        $outOfTree = new NamespaceInformation('/elsewhere/my-test.phel', 'app.my-test', ['phel.test']);

        $buildFacade->method('getNamespaceFromFile')->willReturn($outOfTree);
        $buildFacade->method('getNamespaceFromDirectories')->willReturn([]);
        // The walk cannot resolve `app.my-test` to a file: it only sees the
        // configured directories, so the result misses the explicit path.
        $buildFacade->method('getDependenciesForNamespace')->willReturn([]);

        $result = new NamespaceCollector($buildFacade, $commandFacade)
            ->getDependenciesFromPaths(['/elsewhere/my-test.phel']);

        self::assertSame([$outOfTree], $result);
    }

    public function test_without_paths_test_directories_are_scanned_strictly(): void
    {
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn(['/vendor']);
        $commandFacade->method('getTestDirectories')->willReturn(['/tests']);

        $location = new SourceLocation('/tests/broken.phel', 1, 0);
        $broken = new CompilerException(
            new AnalyzerException('Alias must be a Symbol, got nil', $location, $location),
            new CodeSnippet($location, $location, '(ns broken)'),
        );
        $buildFacade->method('getNamespaceFromDirectories')->willReturnCallback(
            static fn(array $directories, bool $failOnInvalidNsForm = false): array => $failOnInvalidNsForm
                ? throw $broken
                : [],
        );

        $this->expectExceptionObject($broken);

        new NamespaceCollector($buildFacade, $commandFacade)->getDependenciesFromPaths([]);
    }

    public function test_without_paths_finds_tests_under_windows_style_directories(): void
    {
        $buildFacade = $this->createMock(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['D:\a\proj/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn([]);
        $commandFacade->method('getTestDirectories')->willReturn(['D:\a\proj\tests\phel\\']);

        $test = new NamespaceInformation('D:\a\proj\tests\phel\core\list-test.phel', 'phel-test.core.list-test', []);
        $bundled = new NamespaceInformation('D:\a\proj\src\phel\json.phel', 'phel.json', []);
        $sibling = new NamespaceInformation('D:\a\proj\tests\phel-other\x.phel', 'other.x', []);
        $buildFacade->method('getNamespaceFromDirectories')->willReturn([$test, $bundled, $sibling]);

        $seeds = [];
        $buildFacade
            ->expects(self::once())
            ->method('getDependenciesForNamespace')
            ->with(self::anything(), self::callback(
                static function (array $namespaces) use (&$seeds): bool {
                    $seeds = $namespaces;
                    return true;
                },
            ))
            ->willReturn([]);

        new NamespaceCollector($buildFacade, $commandFacade, new PathContainment(windows: true))->getDependenciesFromPaths([]);

        self::assertSame(['phel-test.core.list-test', 'phel.json'], $seeds);
    }

    /**
     * A file outside every configured directory that requires a project
     * namespace: the walk cannot index the file, so seeding only its own
     * namespace dropped what it requires. On a warm run the cached artifact
     * then ran before its dependency was loaded, and the run alternated between
     * passing and failing (#3187).
     */
    public function test_seeds_the_dependencies_declared_by_a_path_outside_the_configured_dirs(): void
    {
        $buildFacade = $this->createMock(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn(['/vendor']);
        $commandFacade->method('getTestDirectories')->willReturn(['/tests']);

        $outOfTree = new NamespaceInformation('/bench/probe.phel', 'app-bench.probe', ['phel.test', 'app.core']);
        $appCore = new NamespaceInformation('/src/app/core.phel', 'app.core', []);

        $buildFacade->method('getNamespaceFromFile')->willReturn($outOfTree);
        $buildFacade->method('getNamespaceFromDirectories')->willReturn([$appCore]);

        $captured = [];
        $buildFacade
            ->expects(self::once())
            ->method('getDependenciesForNamespace')
            ->with(self::anything(), self::callback(
                static function (array $namespaces) use (&$captured): bool {
                    $captured = $namespaces;
                    return true;
                },
            ))
            ->willReturn([$appCore]);

        $result = new NamespaceCollector($buildFacade, $commandFacade)
            ->getDependenciesFromPaths(['/bench/probe.phel']);

        self::assertContains('app.core', $captured, 'the required project namespace is seeded into the walk');
        self::assertContains('phel.test', $captured, 'and so is the bundled one it requires');
        self::assertSame([$appCore, $outOfTree], $result, 'the dependency loads before the file that requires it');
    }

    public function test_does_not_duplicate_namespace_info_resolved_by_dependency_walk(): void
    {
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn(['/vendor']);
        $commandFacade->method('getTestDirectories')->willReturn(['/tests']);

        $inTree = new NamespaceInformation('/tests/my-test.phel', 'app.my-test', ['phel.test']);

        $buildFacade->method('getNamespaceFromFile')->willReturn($inTree);
        $buildFacade->method('getNamespaceFromDirectories')->willReturn([$inTree]);
        $buildFacade->method('getDependenciesForNamespace')->willReturn([$inTree]);

        $result = new NamespaceCollector($buildFacade, $commandFacade)
            ->getDependenciesFromPaths(['/tests/my-test.phel']);

        self::assertSame([$inTree], $result);
    }

    /**
     * Run the collector against a stubbed bundled-namespace scan and return
     * the seed list it produces.
     *
     * @param list<string> $bundledScanResult Namespace strings the BuildFacade should report on its directory scan
     *
     * @return list<string>
     */
    private function captureSeedsForBundledScan(
        array $bundledScanResult,
        string $extractedFromFileNamespace = 'app.main',
    ): array {
        $buildFacade = $this->createMock(BuildFacadeInterface::class);
        $commandFacade = $this->createStub(CommandFacadeInterface::class);

        $commandFacade->method('getSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getProjectSourceDirectories')->willReturn(['/src']);
        $commandFacade->method('getVendorSourceDirectories')->willReturn(['/vendor']);
        $commandFacade->method('getTestDirectories')->willReturn(['/tests']);

        $buildFacade
            ->method('getNamespaceFromFile')
            ->willReturn(new NamespaceInformation('/src/app.phel', $extractedFromFileNamespace, []));

        $buildFacade
            ->method('getNamespaceFromDirectories')
            ->willReturn(array_map(
                static fn(string $ns): NamespaceInformation => new NamespaceInformation('/vendor/' . $ns . '.phel', $ns, []),
                $bundledScanResult,
            ));

        $captured = [];
        $buildFacade
            ->expects(self::once())
            ->method('getDependenciesForNamespace')
            ->with(self::anything(), self::callback(
                static function (array $namespaces) use (&$captured): bool {
                    $captured = $namespaces;
                    return true;
                },
            ))
            ->willReturn([]);

        new NamespaceCollector(
            $buildFacade,
            $commandFacade,
        )->getDependenciesFromPaths(['/src/app.phel']);

        return $captured;
    }
}
