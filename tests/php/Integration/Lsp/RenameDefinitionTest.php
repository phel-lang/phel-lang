<?php

declare(strict_types=1);

namespace PhelTest\Integration\Lsp;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lsp\Application\Rpc\RequestDispatcher;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Domain\NotificationSink;
use Phel\Lsp\LspFactory;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_reverse;
use function explode;
use function file_put_contents;
use function implode;
use function mkdir;
use function realpath;
use function strlen;
use function strpos;
use function substr;
use function substr_count;
use function substr_replace;
use function sys_get_temp_dir;
use function uniqid;
use function usort;

/**
 * Renames in a project of two files and reads the whole result.
 */
final class RenameDefinitionTest extends TestCase
{
    use RemoveDirTrait;

    private const string SHAPES = <<<'PHEL'
    (ns app.shapes)
    (defprotocol Shape (area [this]))
    (defrecord Point [x y] Shape (area [this] 0))
    (defn origin [] (->Point 0 0))
    (defn point? [x] (and (Point? x) (:point? x)))

    PHEL;

    private const string MAIN = <<<'PHEL'
    (ns app.main (:require app.shapes :as s :refer [->Point area]))
    (defrecord Square [a] s/Shape (area [this] (* a a)) \Countable (count [this] 1))
    (extend-type :string s/Shape (area [this] 1))
    (def ^{:maker s/->Point :from ->Point} p (s/map->Point {:x 1}))
    (println (area p) (s/Point? p) (let [area 1] area) (count p) :area)

    PHEL;

    private string $dir;

    private Session $session;

    private RequestDispatcher $dispatcher;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        GlobalEnvironmentSingleton::initializeNew();

        $dir = sys_get_temp_dir() . '/' . uniqid('phel-lsp-rename-', true);
        mkdir($dir, 0o777, true);
        $this->dir = (string) realpath($dir);
        file_put_contents($this->dir . '/shapes.phel', self::SHAPES);
        file_put_contents($this->dir . '/main.phel', self::MAIN);

        $factory = new LspFactory();
        $this->dispatcher = $factory->createDispatcher();
        $this->session = new Session($factory->createDocumentStore(), new class() implements NotificationSink {
            public function notify(string $method, array $params): void {}
        });
        $this->request('initialize', ['rootUri' => 'file://' . $this->dir]);
        $this->session->documents()->open($this->uri('shapes'), 'phel', 1, self::SHAPES);
        $this->session->documents()->open($this->uri('main'), 'phel', 1, self::MAIN);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    #[TestWith(['shapes', 'Point', 'Dot'])]
    #[TestWith(['shapes', '->Point', '->Dot'])]
    #[TestWith(['main', 'map->Point', 'map->Dot'])]
    #[TestWith(['main', 'Point?', 'Dot?'])]
    public function test_a_record_and_the_functions_that_come_with_it(string $file, string $word, string $newName): void
    {
        [$shapes, $main] = $this->rename($file, $word, $newName);

        self::assertSame(<<<'PHEL'
        (ns app.shapes)
        (defprotocol Shape (area [this]))
        (defrecord Dot [x y] Shape (area [this] 0))
        (defn origin [] (->Dot 0 0))
        (defn point? [x] (and (Dot? x) (:point? x)))

        PHEL, $shapes);
        self::assertSame(<<<'PHEL'
        (ns app.main (:require app.shapes :as s :refer [->Dot area]))
        (defrecord Square [a] s/Shape (area [this] (* a a)) \Countable (count [this] 1))
        (extend-type :string s/Shape (area [this] 1))
        (def ^{:maker s/->Dot :from ->Dot} p (s/map->Dot {:x 1}))
        (println (area p) (s/Dot? p) (let [area 1] area) (count p) :area)

        PHEL, $main);
    }

    #[TestWith(['shapes', 'area'])]
    #[TestWith(['main', 'area'])]
    public function test_a_protocol_method_and_its_implementations(string $file, string $word): void
    {
        [$shapes, $main] = $this->rename($file, $word, 'size');

        self::assertSame(<<<'PHEL'
        (ns app.shapes)
        (defprotocol Shape (size [this]))
        (defrecord Point [x y] Shape (size [this] 0))
        (defn origin [] (->Point 0 0))
        (defn point? [x] (and (Point? x) (:point? x)))

        PHEL, $shapes);
        self::assertSame(<<<'PHEL'
        (ns app.main (:require app.shapes :as s :refer [->Point size]))
        (defrecord Square [a] s/Shape (size [this] (* a a)) \Countable (count [this] 1))
        (extend-type :string s/Shape (size [this] 1))
        (def ^{:maker s/->Point :from ->Point} p (s/map->Point {:x 1}))
        (println (size p) (s/Point? p) (let [area 1] area) (count p) :area)

        PHEL, $main);
    }

    public function test_a_derived_name_needs_its_form(): void
    {
        $response = $this->request('textDocument/rename', ['newName' => 'make-point', ...$this->cursorOn('shapes', '->Point')]);

        self::assertSame(
            '->Point comes from the name Point. Its new name needs the same form, such as ->NewName.',
            $response['error']['message'],
        );
    }

    public function test_the_outline_shows_what_is_written(): void
    {
        $symbols = $this->request('textDocument/documentSymbol', ['textDocument' => ['uri' => $this->uri('shapes')]])['result'];

        self::assertSame(['Shape', 'area', 'Point', 'origin', 'point?'], array_column($symbols, 'name'));
        self::assertSame(['Point', 'point?'], array_column($this->request('workspace/symbol', ['query' => 'Point'])['result'], 'name'));
    }

    public function test_definition_and_hover_of_a_derived_name(): void
    {
        $definition = $this->request('textDocument/definition', $this->cursorOn('main', 'map->Point'))['result'];
        $hover = $this->request('textDocument/hover', $this->cursorOn('shapes', '->Point'))['result'];

        self::assertSame($this->uri('shapes'), $definition['uri']);
        self::assertSame(['line' => 2, 'character' => 11], $definition['range']['start']);
        self::assertSame(['line' => 2, 'character' => 16], $definition['range']['end']);
        self::assertStringContainsString('(->Point [x y])', (string) $hover['contents']['value']);
    }

    /**
     * @return array{string, string} both files after the rename
     */
    private function rename(string $file, string $word, string $newName): array
    {
        $changes = $this->request('textDocument/rename', ['newName' => $newName, ...$this->cursorOn($file, $word)])['result']['changes'];

        return [
            $this->apply(self::SHAPES, $changes[$this->uri('shapes')] ?? []),
            $this->apply(self::MAIN, $changes[$this->uri('main')] ?? []),
        ];
    }

    /**
     * @param list<array{range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}, newText: string}> $edits
     */
    private function apply(string $source, array $edits): string
    {
        usort($edits, static fn(array $a, array $b): int => $a['range']['start'] <=> $b['range']['start']);
        $lines = explode("\n", $source);
        foreach (array_reverse($edits) as ['range' => ['start' => $start, 'end' => $end], 'newText' => $text]) {
            $lines[$start['line']] = substr_replace($lines[$start['line']], $text, $start['character'], $end['character'] - $start['character']);
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed> the place of the first use of the word, behind an alias or not
     */
    private function cursorOn(string $file, string $word): array
    {
        $source = $file === 'main' ? self::MAIN : self::SHAPES;
        $offset = strpos($source, $word);
        self::assertNotFalse($offset);
        $before = substr($source, 0, $offset);
        $line = substr_count($before, "\n");

        return [
            'textDocument' => ['uri' => $this->uri($file)],
            'position' => ['line' => $line, 'character' => strlen(explode("\n", $before)[$line])],
        ];
    }

    private function uri(string $file): string
    {
        return 'file://' . $this->dir . '/' . $file . '.phel';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params): array
    {
        return (array) $this->dispatcher->dispatch(['id' => 1, 'method' => $method, 'params' => $params], $this->session);
    }
}
