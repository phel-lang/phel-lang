<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Repl;

use Phel;
use Phel\Nrepl\NreplFactory;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use PhelTest\Support\RemoveDirTrait;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function array_map;
use function array_push;
use function array_values;
use function bin2hex;
use function chdir;
use function dirname;
use function file_put_contents;
use function getcwd;
use function implode;
use function mkdir;
use function preg_match_all;
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;

use const PHP_BINARY;

/**
 * `load-file` leaves a program in the namespace of the file, and a prompt goes
 * back to its own once the input is done (#4297).
 */
final class LoadFileAtAPromptTest extends TestCase
{
    use RemoveDirTrait;

    /** What the prompt in `my-app.core` reads, and where it is after that. */
    private const array INPUTS = [
        '(load-file "other.phel")' => 'my-app.core',
        '(do (load-file "other.phel") (f))' => 'my-app.core',
        '(do (load-file "other.phel") (phel.repl/require \'third.file))' => 'my-app.core',
        '(load-file "throws.phel")' => 'my-app.core',
        '(load-file "plain.phel")' => 'my-app.core',
        '(do (load-file "other.phel") (in-ns other.file))' => 'other.file',
    ];

    private string $directory;

    private string $previousDirectory;

    protected function setUp(): void
    {
        $this->directory = realpath(sys_get_temp_dir()) . '/phel-load-file-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/third', recursive: true);
        foreach ([
            'other.phel' => '(ns other.file) (defn f [] :of-file)',
            'throws.phel' => '(ns throws.file) (throw (new \RuntimeException "stop"))',
            'plain.phel' => '(def defined-here 1)',
            'third/file.phel' => '(ns third.file)',
        ] as $file => $source) {
            file_put_contents($this->directory . '/' . $file, $source);
        }

        $this->previousDirectory = (string) getcwd();
        chdir($this->directory);
    }

    protected function tearDown(): void
    {
        chdir($this->previousDirectory);
        $this->removeDir($this->directory);
    }

    public function test_the_terminal_goes_back(): void
    {
        $lines = [];
        foreach (array_keys(self::INPUTS) as $input) {
            array_push($lines, '(in-ns my-app.core)', $input, '[:in *ns*]');
        }

        $result = Subprocess::run(
            [PHP_BINARY, dirname(__DIR__, 6) . '/bin/phel', 'repl'],
            $this->directory,
            stdin: implode("\n", ['(ns my-app.core)', ...$lines, '']),
            env: Subprocess::ownStateEnvironment(),
        );
        preg_match_all('/\[:in "([^"]+)"\]/', $result->stdout, $namespaces);

        self::assertSame(array_values(self::INPUTS), $namespaces[1], $result->stdout . $result->stderr);
        self::assertStringContainsString(':of-file', $result->stdout, 'the rest of an input knows the names of the file');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_an_editor_session_goes_back(): void
    {
        Phel::bootstrap($this->directory);
        $factory = new NreplFactory();
        $factory->getRunFacade()->loadPhelNamespaces();
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
        $dispatcher = $factory->createOpDispatcher();
        $session = $dispatcher->dispatch(['op' => 'clone'])[0]->payload['new-session'];
        $eval = static fn(string $code): array => $dispatcher->dispatch(['op' => 'eval', 'code' => $code, 'session' => $session])[0]->payload;
        $eval('(ns my-app.core)');

        $namespaces = [];
        $values = [];
        foreach (array_keys(self::INPUTS) as $input) {
            $eval('(in-ns my-app.core)');
            $values[] = $eval($input)['value'] ?? 'an error';
            $namespaces[$input] = $eval('*ns*')['value'];
        }

        self::assertSame(array_map(static fn(string $ns): string => '"' . $ns . '"', self::INPUTS), $namespaces);
        self::assertSame(["#'other.file/f", ':of-file', 'third.file', 'an error', "#'my-app.core/defined-here", 'nil'], $values);
    }
}
