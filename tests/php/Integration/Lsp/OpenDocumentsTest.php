<?php

declare(strict_types=1);

namespace PhelTest\Integration\Lsp;

use Phel;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lsp\Application\Rpc\RequestDispatcher;
use Phel\Lsp\Application\Rpc\ResponseBuilder;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Domain\NotificationSink;
use Phel\Lsp\LspFactory;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_keys;
use function file_put_contents;
use function is_file;
use function json_encode;
use function mkdir;
use function realpath;
use function symlink;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * An answer is applied to what the editor shows. The index was read on start and
 * on save, so behind an unsaved line a rename wrote over the wrong text.
 */
final class OpenDocumentsTest extends TestCase
{
    use RemoveDirTrait;

    private const string SAVED = "(ns app.main)\n\n(defn total [x] x)\n(total 1)\n";

    private const string EDITED = "(ns app.main)\n\n(def new-line 1)\n(defn total [x] x)\n(total 1)\n";

    private string $dir;

    private Session $session;

    private RequestDispatcher $dispatcher;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        GlobalEnvironmentSingleton::initializeNew();

        $dir = sys_get_temp_dir() . '/' . uniqid('phel-lsp-open-', true);
        mkdir($dir . '/project', 0o777, true);
        $this->dir = (string) realpath($dir);
        file_put_contents($this->dir . '/project/main.phel', self::SAVED);
        file_put_contents($this->dir . '/project/other.phel', "(ns app.other\n  (:require app.main :refer [total]))\n\n(total 2)\n");

        $factory = new LspFactory();
        $this->dispatcher = $factory->createDispatcher();
        $this->session = new Session($factory->createDocumentStore(), new class() implements NotificationSink {
            public function notify(string $method, array $params): void {}
        });
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    public function test_rename_takes_the_places_of_the_buffer(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);

        $changes = $this->request('rename', ['newName' => 'sum', ...$this->position($main, 3, 6)])['result']['changes'];

        self::assertSame(['3:6-11', '4:1-6'], $this->places($changes[$main]));
        self::assertSame(['1:29-34', '3:1-6'], $this->places($changes['file://' . $this->dir . '/project/other.phel']));
    }

    public function test_every_answer_with_a_place_knows_the_buffer(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);

        self::assertSame(['3:6-11'], $this->places([$this->request('definition', $this->position($main, 4, 2))['result']]));
        // The files come in the order of the file system.
        self::assertEqualsCanonicalizing(
            ['3:6-11', '4:1-6', '1:29-34', '3:1-6'],
            $this->places($this->request('references', $this->position($main, 4, 2))['result']),
        );
        self::assertSame(
            ['new-line', 'total'],
            array_column($this->request('documentSymbol', $this->position($main, 0, 0))['result'], 'name'),
        );
        self::assertSame(
            ['new-line'],
            array_column($this->request('symbol', ['query' => 'new'], 'workspace')['result'], 'name'),
        );
    }

    public function test_the_file_counts_again_when_a_document_is_closed_without_saving(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);
        $this->request('definition', $this->position($main, 4, 2));

        $this->session->documents()->close($main);
        $other = 'file://' . $this->dir . '/project/other.phel';
        $this->session->documents()->open($other, 'phel', 1, "(ns app.other (:require app.main))\n(app.main/total 1)");

        self::assertSame(['2:6-11'], $this->places([$this->request('definition', $this->position($other, 1, 12))['result']]));
    }

    public function test_a_missing_bracket_hides_one_form(): void
    {
        // `subtotal` and `:total` are other names.
        $main = $this->open($this->dir . '/project', "(ns app.main)\n\n(defn subtotal [x {:total 1}\n(defn total [x] x)\n(total 1)\n");

        $changes = $this->request('rename', ['newName' => 'sum', ...$this->position($main, 4, 1)])['result']['changes'];

        self::assertSame(['3:6-11', '4:1-6'], $this->places($changes[$main]));
    }

    #[TestWith(['(total x)'])]
    #[TestWith(['(app.main/total x)'])]
    #[TestWith(["#'total"])]
    #[TestWith(['"(total 1)"'])]
    public function test_rename_says_so_when_it_cannot_read_a_use(string $use): void
    {
        $main = $this->open($this->dir . '/project', "(ns app.main)\n\n(defn total [x] x)\n(defn broken [x] {$use}\n(def a 1)\n");

        $this->assertRefused('/project/main.phel mentions it, and the form in line 4 cannot be read.', $this->rename($main, 2, 6));
    }

    public function test_a_use_that_was_read_as_a_string_is_not_lost(): void
    {
        // `m` lacks its last bracket. Reading goes on inside of its docstring, where code and strings are swapped.
        $main = $this->open(
            $this->dir . '/project',
            "(ns app.main)\n(defn total [x] x)\n(defn m\n  \"Doc\n(m 1)\"\n  [x] x\n\n(defn b [] (total 1))\n\n(defn c \"Doc\" [] 1)\n",
        );

        $this->assertRefused('/project/main.phel mentions it, and the form in line 3 cannot be read.', $this->rename($main, 1, 6));
    }

    public function test_a_missing_quote_hides_a_use_in_front_of_the_error(): void
    {
        // The string of `m` reaches to the next quote, and `done` is a symbol in it.
        $main = $this->open(
            $this->dir . '/project',
            "(ns app.main)\n(defn total [x] x)\n(def m \"x)\n(defn b []\n  (total 1)\n  (println \"done)\"))\n(def z 1)\n",
        );

        $this->assertRefused('/project/main.phel mentions it, and the form in line 6 cannot be read.', $this->rename($main, 1, 6));
    }

    #[TestWith(["(ns app.other)\n  (:require app.main :as m))\n(m/total 2)\n", 2])]
    #[TestWith(["(ns app.other)\n  (:require app.main :as m)\n(m/total 2)\n", 2])]
    #[TestWith(["(ns app.other)\n  (:require app.main :refer [total])\n(total 2)\n", 2])]
    #[TestWith(["(ns app.other\n  (:require app.main :as m)\n(def x (m/total 2)))\n", 1])]
    #[TestWith(["(ns app.other\n  (:require app.main) :as m))\n(m/total 2)\n", 1])]
    #[TestWith(["(ns app.other\n  (:require app.main) :as m)\n(m/total 2)\n", 1])]
    #[TestWith(["(ns app.other\n  (:require phel.string :as s\n  (:require app.main :as m)))\n(m/total 2)\n", 1])]
    #[TestWith(["(ns app.other\n  (:require app.main :as m)\n[(m/total 2)])\n", 1])]
    public function test_a_namespace_form_with_a_bracket_at_the_wrong_place_is_broken(string $other, int $line): void
    {
        $main = $this->open($this->dir . '/project', self::SAVED);
        $this->openFile('/project/other.phel', $other);

        $this->assertRefused('/project/other.phel mentions it, and the form in line ' . $line . ' cannot be read.', $this->rename($main, 2, 6));
    }

    public function test_a_file_with_a_broken_namespace_form_can_use_everything(): void
    {
        $main = $this->open($this->dir . '/project', self::SAVED);
        $this->openFile('/project/other.phel', "(ns app.other\n  (:require app.main :refer [total])\n\n(total 2)\n");

        $this->assertRefused('/project/other.phel mentions it, and the form in line 1 cannot be read.', $this->rename($main, 2, 6));
    }

    public function test_two_files_with_a_broken_namespace_form_are_two_namespaces(): void
    {
        $main = $this->open($this->dir . '/project', "(ns app.main\n\n(defn total [x] x)\n");
        $this->openFile('/project/other.phel', "(ns app.other\n\n(defn total [x] x)\n");

        $this->assertRefused('mentions it, and the form in line 1 cannot be read.', $this->rename($main, 2, 6));
        self::assertSame([], $this->request('symbol', ['query' => 'total'], 'workspace')['result']);
    }

    public function test_a_loaded_file_needs_the_aliases_of_the_namespace_form(): void
    {
        file_put_contents($this->dir . '/project/part.phel', "(in-ns app.other)\n(m/total 3)\n");
        $main = $this->open($this->dir . '/project', self::SAVED);
        $this->openFile('/project/other.phel', "(ns app.other\n  (:require app.main :as m)\n(load \"part\")\n");

        $this->assertRefused(
            '/project/part.phel mentions it, and the form in line 1 of ' . $this->dir . '/project/other.phel cannot be read.',
            $this->rename($main, 2, 6),
        );
    }

    public function test_a_broken_file_that_cannot_use_the_name_does_not_stop_a_rename(): void
    {
        file_put_contents($this->dir . '/project/broken.phel', "(ns app.broken)\n(defn total [x\n");
        file_put_contents($this->dir . '/project/notes.phel', "(ns app.notes (:require app.main :as m))\n(def a\n  ; the total of all\n");
        file_put_contents($this->dir . '/project/fixture.phel', "(ns app.fixture\n(defn total [x] x)\n");
        $main = $this->open($this->dir . '/project', self::EDITED);

        self::assertCount(2, $this->rename($main, 3, 6)['result']['changes']);
    }

    public function test_a_namespace_is_its_own_alias(): void
    {
        file_put_contents($this->dir . '/project/other.phel', "(ns app.other\n  (:require app.main))\n\n(main/total 2)\n");
        $main = $this->open($this->dir . '/project', self::EDITED);

        self::assertSame(['3:6-11'], $this->places($this->rename($main, 3, 6)['result']['changes']['file://' . $this->dir . '/project/other.phel']));
    }

    public function test_a_document_without_a_file_belongs_to_the_project(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);
        $new = $this->openFile('/project/new.phel', "(ns app.new (:require app.main :as m))\n(m/total 1)\n");

        self::assertSame(['1:3-8'], $this->places($this->rename($main, 3, 6)['result']['changes'][$new]));
    }

    public function test_a_document_that_was_never_saved_belongs_to_the_project(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);
        $new = 'untitled:Untitled-1';
        $this->session->documents()->open($new, 'phel', 1, "(ns app.new (:require app.main))\n(main/total 1)\n");

        self::assertSame(['1:6-11'], $this->places($this->rename($main, 3, 6)['result']['changes'][$new]));
        self::assertSame(['3:6-11'], $this->places([$this->request('definition', $this->position($new, 1, 8))['result']]));
    }

    public function test_a_copy_in_a_new_document_does_not_hide_the_original(): void
    {
        $main = $this->open($this->dir . '/project', self::EDITED);
        $this->session->documents()->open('untitled:Untitled-1', 'phel', 1, self::EDITED);

        self::assertSame($main, $this->request('definition', $this->position($main, 4, 2))['result']['uri']);
    }

    public function test_a_new_document_in_a_new_directory_behind_a_link_belongs_to_the_project(): void
    {
        if (!@symlink($this->dir . '/project', $this->dir . '/link')) {
            self::markTestSkipped('No symbolic links here');
        }

        $main = $this->open($this->dir . '/link', self::EDITED);
        $new = $this->openFile('/link/new/deep/file.phel', "(ns app.new (:require app.main :as m))\n(m/total 1)\n");

        self::assertSame(['1:3-8'], $this->places($this->rename($main, 3, 6)['result']['changes'][$new]));
    }

    public function test_one_file_under_two_spellings_is_changed_once(): void
    {
        if (!is_file($this->dir . '/project/OTHER.phel')) {
            self::markTestSkipped('This disk tells upper from lower case');
        }

        $main = $this->open($this->dir . '/project', self::EDITED);
        $other = $this->openFile('/project/OTHER.phel', "(ns app.other\n  (:require app.main :as m))\n(m/total 2)\n");

        $changes = $this->rename($main, 3, 6)['result']['changes'];

        self::assertSame([$main, $other], array_keys($changes));
        self::assertSame(['2:3-8'], $this->places($changes[$other]));
    }

    public function test_the_document_of_the_request_counts_when_a_file_is_open_twice(): void
    {
        if (!@symlink($this->dir . '/project/main.phel', $this->dir . '/link.phel')) {
            self::markTestSkipped('No symbolic links here');
        }

        $main = $this->open($this->dir . '/project', self::EDITED);
        $link = $this->openFile('/link.phel', self::SAVED);

        self::assertSame(['3:6-11', '4:1-6'], $this->places($this->rename($main, 3, 6)['result']['changes'][$main]));
        self::assertSame(['2:6-11', '3:1-6'], $this->places($this->rename($link, 2, 6)['result']['changes'][$link]));
    }

    public function test_a_document_of_another_project_does_not_change_this_one(): void
    {
        $this->open($this->dir . '/project', self::SAVED);
        $second = $this->openFile('/second/main.phel', self::SAVED);

        $this->assertRefused('/second/main.phel is not part of the project, so its uses are unknown.', $this->rename($second, 2, 6));
        self::assertSame($second, $this->request('definition', $this->position($second, 3, 2))['result']['uri']);
    }

    public function test_a_document_outside_of_the_project_is_not_renamed(): void
    {
        $this->open($this->dir . '/project', self::SAVED);
        $outside = $this->openFile('/outside.phel', "(ns outside)\n(defn fresh [x] x)\n(fresh 1)\n");

        $this->assertRefused('/outside.phel is not part of the project, so its uses are unknown.', $this->rename($outside, 1, 6), 'fresh');
    }

    public function test_a_project_behind_a_symbolic_link_keeps_the_path_of_the_editor(): void
    {
        if (!@symlink($this->dir . '/project', $this->dir . '/link')) {
            self::markTestSkipped('No symbolic links here');
        }

        $main = $this->open($this->dir . '/link', self::EDITED);

        $changes = $this->request('rename', ['newName' => 'sum', ...$this->position($main, 3, 6)])['result']['changes'];

        self::assertSame(['3:6-11', '4:1-6'], $this->places($changes[$main]));
        self::assertArrayHasKey('file://' . $this->dir . '/link/other.phel', $changes);
        self::assertCount(2, $changes);
    }

    public function test_a_file_behind_a_symbolic_link_is_read_from_the_buffer(): void
    {
        file_put_contents($this->dir . '/shared.phel', self::SAVED);
        unlink($this->dir . '/project/main.phel');
        if (!@symlink($this->dir . '/shared.phel', $this->dir . '/project/main.phel')) {
            self::markTestSkipped('No symbolic links here');
        }

        $main = $this->open($this->dir . '/project', self::EDITED);

        self::assertSame(['3:6-11', '4:1-6'], $this->places($this->rename($main, 3, 6)['result']['changes'][$main]));
        self::assertSame($main, $this->request('documentSymbol', $this->position($main, 0, 0))['result'][0]['location']['uri']);
    }

    public function test_an_answer_names_a_document_as_the_editor_does(): void
    {
        if (!@symlink($this->dir . '/project', $this->dir . '/link')) {
            self::markTestSkipped('No symbolic links here');
        }

        $this->request('initialize', ['rootUri' => 'file://' . $this->dir . '/link'], '');
        $main = $this->openFile('/project/main.phel', self::EDITED);
        $odd = $this->openFile('/project/a+(1).phel', "(ns app.odd (:require app.main :as m))\n\"😀\" (m/total 1)\n");

        $changes = $this->rename($main, 3, 6)['result']['changes'];

        self::assertSame(['3:6-11', '4:1-6'], $this->places($changes[$main]));
        self::assertSame(['1:8-13'], $this->places($changes[$odd]));
        self::assertCount(3, $changes);
    }

    private function openFile(string $path, string $text): string
    {
        $uri = 'file://' . $this->dir . $path;
        $this->session->documents()->open($uri, 'phel', 1, $text);

        return $uri;
    }

    /**
     * @return array<string, mixed>
     */
    private function rename(string $uri, int $line, int $character): array
    {
        return $this->request('rename', ['newName' => 'sum', ...$this->position($uri, $line, $character)]);
    }

    /**
     * @param array<string, mixed> $response
     */
    private function assertRefused(string $reason, array $response, string $name = 'total'): void
    {
        self::assertSame(ResponseBuilder::REQUEST_FAILED, $response['error']['code'] ?? null, (string) json_encode($response));
        self::assertStringStartsWith('Cannot rename ' . $name . ': ' . $this->dir, $response['error']['message']);
        self::assertStringEndsWith($reason, $response['error']['message']);
    }

    private function open(string $project, string $text): string
    {
        $this->request('initialize', ['rootUri' => 'file://' . $project], '');
        $uri = 'file://' . $project . '/main.phel';
        $this->session->documents()->open($uri, 'phel', 1, self::SAVED);
        $this->session->documents()->replace($uri, 2, $text);

        return $uri;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params, string $scope = 'textDocument'): array
    {
        $method = $scope === '' ? $method : $scope . '/' . $method;

        return (array) $this->dispatcher->dispatch(['id' => 1, 'method' => $method, 'params' => $params], $this->session);
    }

    /**
     * @return array<string, mixed>
     */
    private function position(string $uri, int $line, int $character): array
    {
        return ['textDocument' => ['uri' => $uri], 'position' => ['line' => $line, 'character' => $character]];
    }

    /**
     * @param list<array{range: array{start: array{line: int, character: int}, end: array{character: int}}}> $items
     *
     * @return list<string>
     */
    private function places(array $items): array
    {
        $places = [];
        foreach ($items as ['range' => ['start' => $start, 'end' => $end]]) {
            $places[] = $start['line'] . ':' . $start['character'] . '-' . $end['character'];
        }

        return $places;
    }
}
