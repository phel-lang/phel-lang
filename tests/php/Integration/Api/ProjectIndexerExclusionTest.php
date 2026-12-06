<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\Application\ProjectIndexer;
use Phel\Api\Application\SymbolExtractor;
use Phel\Compiler\CompilerFacade;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sort;
use function sys_get_temp_dir;

final class ProjectIndexerExclusionTest extends TestCase
{
    use RemoveDirTrait;

    private string $root = '';

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        $this->root = sys_get_temp_dir() . '/phel-indexer-exclusion-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0777, true);
        mkdir($this->root . '/out', 0777, true);
        file_put_contents($this->root . '/src/app.phel', "(ns app.real)\n(defn a [] 1)");
        file_put_contents($this->root . '/out/app.phel', "(ns app.copy)\n(defn a [] 1)");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_an_output_directory_written_with_a_trailing_separator_is_excluded(): void
    {
        self::assertSame(['app.real'], $this->indexedNamespaces(['out/']));
    }

    public function test_a_lone_separator_excludes_nothing(): void
    {
        self::assertSame(['app.copy', 'app.real'], $this->indexedNamespaces(['/']));
    }

    /**
     * @param list<string> $excludedDirs
     *
     * @return list<string>
     */
    private function indexedNamespaces(array $excludedDirs): array
    {
        $indexer = new ProjectIndexer(new SymbolExtractor(new CompilerFacade()), $excludedDirs);
        $namespaces = $indexer->index([$this->root])->namespaces();
        sort($namespaces);

        return $namespaces;
    }
}
