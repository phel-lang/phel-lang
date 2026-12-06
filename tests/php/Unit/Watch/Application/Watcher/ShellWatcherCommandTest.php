<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application\Watcher;

use Phel\Watch\Application\Watcher\AbstractShellWatcher;
use Phel\Watch\Application\Watcher\FswatchWatcher;
use Phel\Watch\Application\Watcher\InotifyWatcher;
use Phel\Watch\Domain\FileSystemScannerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function array_map;
use function array_pop;
use function escapeshellarg;
use function explode;
use function implode;
use function shell_exec;

/**
 * The watchers start without a shell. These tests pin that the argument list
 * is what the shell made of the command line the watchers used to build.
 */
final class ShellWatcherCommandTest extends TestCase
{
    private const array PATHS = ['/tmp/src dir', "/tmp/it's", '/tmp/$HOME'];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('compares with the arguments a POSIX shell parses');
        }
    }

    public function test_fswatch_arguments_match_the_former_shell_command(): void
    {
        $paths = implode(' ', array_map(escapeshellarg(...), self::PATHS));
        $formerCommand = escapeshellarg('fswatch')
            . ' -r -0 -L -0 --event-flags '
            . '--event Created --event Updated --event Removed --event Renamed '
            . '--include=\'\\.phel$\' --include=\'\\.cljc$\' --exclude=\'.*\' '
            . $paths;

        self::assertSame(
            $this->shellArguments($formerCommand),
            $this->arguments(new FswatchWatcher($this->scanner())),
        );
    }

    public function test_inotify_arguments_match_the_former_shell_command(): void
    {
        $paths = implode(' ', array_map(escapeshellarg(...), self::PATHS));
        $formerCommand = escapeshellarg('inotifywait')
            . ' -m -r --format ' . escapeshellarg("%w%f\t%e") . ' --quiet '
            . '-e close_write -e create -e delete -e move '
            . $paths;

        self::assertSame(
            $this->shellArguments($formerCommand),
            $this->arguments(new InotifyWatcher($this->scanner())),
        );
    }

    /**
     * @return list<string>
     */
    private function arguments(AbstractShellWatcher $watcher): array
    {
        /** @var list<string> $command */
        $command = new ReflectionMethod($watcher, 'buildCommand')->invoke($watcher, self::PATHS);

        return $command;
    }

    /**
     * @return list<string>
     */
    private function shellArguments(string $commandLine): array
    {
        $output = (string) shell_exec("printf '%s\\0' " . $commandLine);
        $arguments = explode("\0", $output);
        array_pop($arguments);

        return $arguments;
    }

    private function scanner(): FileSystemScannerInterface
    {
        return new class() implements FileSystemScannerInterface {
            public function snapshot(array $paths): array
            {
                return [];
            }
        };
    }
}
