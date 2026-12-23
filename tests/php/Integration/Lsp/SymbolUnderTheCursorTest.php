<?php

declare(strict_types=1);

namespace PhelTest\Integration\Lsp;

use Phel;
use Phel\Api\ApiFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lsp\Application\Convert\LocationConverter;
use Phel\Lsp\Application\Convert\PositionConverter;
use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Document\DocumentStore;
use Phel\Lsp\Application\Handler\DefinitionHandler;
use Phel\Lsp\Application\Handler\HoverHandler;
use Phel\Lsp\Application\Handler\ReferencesHandler;
use Phel\Lsp\Application\Handler\RenameCheck;
use Phel\Lsp\Application\Handler\RenameHandler;
use Phel\Lsp\Application\Handler\SymbolResolver;
use Phel\Lsp\Application\Rpc\ParamsExtractor;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\Application\Session\WorkspaceIndexer;
use Phel\Lsp\Domain\NotificationSink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_map;
use function basename;
use function explode;
use function file_get_contents;
use function sort;
use function sprintf;
use function str_contains;
use function strpos;

/**
 * Every feature reads a name as the compiler does. `app.aaa` has functions of
 * the same names, and comes first in the index.
 */
final class SymbolUnderTheCursorTest extends TestCase
{
    private const string PROJECT = __DIR__ . '/Fixtures/names';

    private ApiFacade $facade;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        GlobalEnvironmentSingleton::initializeNew();
        $this->facade = new ApiFacade();
    }

    #[DataProvider('provideNames')]
    public function test_definition_and_hover(string $line, string $word, ?string $definition, ?string $hover): void
    {
        [$session, $params] = $this->cursorOn($line, $word);
        $symbols = new SymbolResolver($this->facade);

        $found = new DefinitionHandler($this->facade, $this->locations(), new ParamsExtractor(), $symbols)->handle($params, $session);
        self::assertSame($definition, $found === null ? null : $this->textAt($found));

        $shown = new HoverHandler($this->facade, new ParamsExtractor(), $symbols)->handle($params, $session)['contents']['value'] ?? null;
        self::assertSame($hover, $shown === null ? null : explode("\n", $shown)[0]);
    }

    /**
     * @return iterable<string, array{string, string, ?string, ?string}>
     */
    public static function provideNames(): iterable
    {
        yield 'referred' => ['(helper 1)', 'helper', 'util.phel: helper "Helps" [x] x)', '**app.util/helper** _(defn)_'];
        yield 'full name' => ['(app.util/helper 2)', 'app.util/helper', 'util.phel: helper "Helps" [x] x)', '**app.util/helper** _(defn)_'];
        yield 'alias' => ['(u/helper 3)', 'u/helper', 'util.phel: helper "Helps" [x] x)', '**app.util/helper** _(defn)_'];
        yield 'alias of the library' => ['(s/trim "a")', 's/trim', 'string.phel: trim', '**trim** _(phel/string)_'];
        yield 'full name in the library' => ['(phel.string/trim "a")', 'phel.string/trim', 'string.phel: trim', '**trim** _(phel/string)_'];
        yield 'referred from the library' => ['(upper-case "a")', 'upper-case', 'string.phel: upper-case', '**upper-case** _(phel/string)_'];
        yield 'alias with a Clojure name' => ['(str/blank? "a")', 'str/blank?', 'string.phel: blank?', '**blank?** _(phel/string)_'];
        yield 'phel.core' => ['(map inc [1])', 'map', 'seq-fns.phel: map', '**map** _(phel/core)_'];
        yield 'phel.core, with another one in the project' => ['(count [1])', 'count', 'seq-basics.phel: count', '**count** _(phel/core)_'];
        yield 'special form, which has no source' => ['(let [map 1] map)', 'let', null, '**let** _(phel/core)_'];
        yield 'local with the name of a function' => ['(let [map 1] map)', 'map)', 'main.phel: map 1] map)', null];
        yield 'parameter with the name of a function' => ['(defn size [count] count)', 'count)', 'main.phel: count] count)', null];
        yield 'in a part of the namespace' => ['(in-part 1)', 'in-part', 'part.phel: in-part "In a part" [x]', '**app.main/in-part** _(defn)_'];
        yield 'keyword with the name of a function' => ['(def data {:count "count helper"}) ; helper too', 'count "', null, null];
        yield 'in a string' => ['(def data {:count "count helper"}) ; helper too', 'helper"', null, null];
        yield 'in a comment' => ['(def data {:count "count helper"}) ; helper too', 'helper too', null, null];
        yield 'not required yet' => ['(again 1)', 'again', 'util.phel: again [y] (helper y))', '**app.util/again** _(defn)_'];
        yield 'alias that does not exist' => ['(nowhere/helper 1)', 'nowhere/helper', null, null];
    }

    #[DataProvider('provideUsesOfHelper')]
    public function test_references_and_rename_take_the_same_uses(string $line, string $word): void
    {
        [$session, $params] = $this->cursorOn($line, $word);
        $symbols = new SymbolResolver($this->facade);

        $references = new ReferencesHandler($this->facade, $this->locations(), new ParamsExtractor(), $symbols)->handle($params, $session);
        $rename = $this->renameHandler($symbols)->handle([...$params, 'newName' => 'assist'], $session);

        // Line 5 of util.phel has a parameter with that name beside `'helper`
        // and `#'helper`. In keys.phel `'helper` is a key, as `:syms` reads it.
        $uses = [
            'keys.phel:2',
            'main.phel:3', 'main.phel:6', 'main.phel:7', 'main.phel:8',
            'part.phel:4', 'part.phel:4',
            'util.phel:3', 'util.phel:4', 'util.phel:5', 'util.phel:5', 'util.phel:6', 'util.phel:7', 'util.phel:8',
        ];
        self::assertSame($uses, $this->places($references));
        $edits = [];
        foreach ($rename['changes'] as $uri => $changes) {
            foreach ($changes as $change) {
                self::assertStringStartsWith('helper', $this->textFrom($uri, $change['range']['start']), 'the alias stays');
                $edits[] = ['uri' => $uri, 'range' => $change['range']];
            }
        }

        self::assertSame($uses, $this->places($edits));
    }

    public static function provideUsesOfHelper(): iterable
    {
        yield 'referred' => ['(helper 1)', 'helper'];
        yield 'alias' => ['(u/helper 3)', 'u/helper'];
        yield 'full name' => ['(app.util/helper 2)', 'app.util/helper'];
    }

    #[DataProvider('provideNamesThatStay')]
    public function test_rename_leaves_what_it_cannot_rename_everywhere(string $line, string $word): void
    {
        [$session, $params] = $this->cursorOn($line, $word);

        self::assertNull($this->renameHandler(new SymbolResolver($this->facade))->handle([...$params, 'newName' => 'other'], $session));
    }

    public static function provideNamesThatStay(): iterable
    {
        yield 'a function of the library' => ['(s/trim "a")', 's/trim'];
        yield 'a function of phel.core' => ['(count [1])', 'count'];
        yield 'a local' => ['(let [map 1] map)', 'map)'];
        yield 'an unknown name' => ['(nowhere/helper 1)', 'nowhere/helper'];
    }

    private function renameHandler(SymbolResolver $symbols): RenameHandler
    {
        $uris = new UriConverter();
        $check = new RenameCheck($this->facade, new WorkspaceIndexer($this->facade, $uris), $uris);

        return new RenameHandler($this->facade, new PositionConverter(), $uris, new ParamsExtractor(), $symbols, $check);
    }

    /**
     * @return array{Session, array<string, mixed>}
     */
    private function cursorOn(string $line, string $word): array
    {
        $path = self::PROJECT . '/app/main.phel';
        $source = (string) file_get_contents($path);
        $session = new Session(new DocumentStore(), new class() implements NotificationSink {
            public function notify(string $method, array $params): void {}
        });
        $session->documents()->open('file://' . $path, 'phel', 1, $source);
        $session->setWorkspaceRoots([self::PROJECT]);
        $session->setProjectIndex($this->facade->indexProject([self::PROJECT]));

        foreach (explode("\n", $source) as $number => $text) {
            if ($text === $line) {
                return [$session, [
                    'textDocument' => ['uri' => 'file://' . $path],
                    'position' => ['line' => $number, 'character' => strpos($line, $word)],
                ]];
            }
        }

        self::fail(sprintf('No line "%s"', $line));
    }

    private function locations(): LocationConverter
    {
        return new LocationConverter(new PositionConverter(), new UriConverter());
    }

    /**
     * The file and the text the editor jumps to, of the library without what
     * follows the name.
     *
     * @param array{uri: string, range: array{start: array{line: int, character: int}, end: array{line: int, character: int}}} $location
     */
    private function textAt(array $location): string
    {
        $text = $this->textFrom($location['uri'], $location['range']['start']);
        if (!str_contains($location['uri'], '/Fixtures/')) {
            $text = substr($text, 0, $location['range']['end']['character'] - $location['range']['start']['character']);
        }

        return basename($location['uri']) . ': ' . $text;
    }

    /**
     * @param array{line: int, character: int} $position
     */
    private function textFrom(string $uri, array $position): string
    {
        $lines = explode("\n", (string) file_get_contents(new UriConverter()->toFilePath($uri)));

        return substr($lines[$position['line']], $position['character']);
    }

    /**
     * @param list<array{uri: string, range: array{start: array{line: int}}}> $locations
     *
     * @return list<string>
     */
    private function places(array $locations): array
    {
        $places = array_map(static fn(array $it): string => basename($it['uri']) . ':' . ($it['range']['start']['line'] + 1), $locations);
        sort($places);

        return $places;
    }
}
