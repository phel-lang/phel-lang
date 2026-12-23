<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\Application\ProjectIndexer;
use Phel\Api\Application\SymbolExtractor;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\Api\ProjectIndex;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function sort;
use function symlink;
use function sys_get_temp_dir;

final class ProjectIndexerSourcesTest extends TestCase
{
    use RemoveDirTrait;

    private string $root = '';

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        $root = sys_get_temp_dir() . '/phel-indexer-sources-' . bin2hex(random_bytes(4));
        mkdir($root . '/src/sub', 0777, true);
        mkdir($root . '/out', 0777, true);
        $this->root = (string) realpath($root);
        file_put_contents($this->root . '/src/a.phel', "(ns app.a)\n(defn total [x] x)\n(total 1)\n");
        file_put_contents($this->root . '/src/sub/b.phel', "(ns app.b (:require app.a :as a))\n(a/total 1)\n");
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->root);
    }

    public function test_a_second_root_does_not_double_the_references(): void
    {
        self::assertCount(3, $this->index([$this->root . '/src', $this->root . '/src/sub'])->references['app.a/total']);
    }

    public function test_a_link_does_not_double_the_references(): void
    {
        if (!@symlink($this->root . '/src/a.phel', $this->root . '/src/link.phel')) {
            self::markTestSkipped('No symbolic links here');
        }

        self::assertCount(3, $this->index([$this->root . '/src'])->references['app.a/total']);
    }

    public function test_an_open_text_counts_instead_of_the_file(): void
    {
        $index = $this->index([$this->root . '/src'], [$this->root . '/src/a.phel' => "(ns app.a)\n(def fresh 1)\n"]);

        self::assertSame(['app.a/fresh'], array_keys($index->definitions));
    }

    public function test_an_open_text_without_a_file_counts_when_its_file_would(): void
    {
        $index = $this->index([$this->root], [
            $this->root . '/src/new.phel' => "(ns app.new)\n(def fresh 1)\n",
            $this->root . '/out/copy.phel' => "(ns app.copy)\n(def copied 1)\n",
            $this->root . '/src/notes.txt' => "(ns app.notes)\n(def noted 1)\n",
            '/elsewhere/other.phel' => "(ns app.other)\n(def other 1)\n",
        ]);
        $names = array_keys($index->definitions);
        sort($names);

        self::assertSame(['app.a/total', 'app.new/fresh'], $names);
    }

    public function test_a_file_with_a_broken_namespace_form_is_not_in_the_index(): void
    {
        file_put_contents($this->root . '/src/a.phel', "(ns app.a\n(defn total [x] x)\n(total 1)\n");

        $index = $this->index([$this->root . '/src']);

        self::assertSame([], $index->definitions);
        self::assertCount(1, $index->unread);
        self::assertSame([$this->root . '/src/a.phel', 1, false], [$index->unread[0]->uri, $index->unread[0]->brokenForm->line, $index->unread[0]->hasAliases]);
        self::assertContains('app.a', $index->unread[0]->namespaces);
    }

    /**
     * @param list<string>          $roots
     * @param array<string, string> $openTexts
     */
    private function index(array $roots, array $openTexts = []): ProjectIndex
    {
        return new ProjectIndexer(new SymbolExtractor(new CompilerFacade()), ['out'])->index($roots, $openTexts);
    }
}
