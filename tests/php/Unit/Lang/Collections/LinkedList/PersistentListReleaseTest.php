<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LinkedList;

use Fiber;
use Phel\Lang\Collections\LinkedList\PersistentList;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function dirname;
use function range;

// A recursive release kills the process, so each case runs in its own.
final class PersistentListReleaseTest extends TestCase
{
    private const int LONG = 300_000;

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_releasing_a_long_list_does_not_crash(): void
    {
        $list = $this->longList();
        $this->assertCount(self::LONG, $list);

        $list = null;

        $this->assertNull($list);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_releasing_a_long_list_inside_a_fiber_does_not_crash(): void
    {
        $fiber = new Fiber(function (): int {
            $list = $this->longList();
            $count = $list->count();
            $list = null;
            Fiber::suspend($count);

            return $count;
        });

        $this->assertSame(self::LONG, $fiber->start());
        $fiber->resume();
        $this->assertTrue($fiber->isTerminated());
        $this->assertSame(self::LONG, $fiber->getReturn());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_a_shared_tail_survives_releasing_one_head(): void
    {
        $tail = $this->longList();
        $head = $tail->cons('a')->cons('b');

        $head = null;

        $this->assertNull($head);
        $this->assertCount(self::LONG, $tail);
        $this->assertSame(0, $tail->first());
        $this->assertSame(self::LONG - 1, $tail->get(self::LONG - 1));
        $sum = 0;
        foreach ($tail as $value) {
            $sum += $value;
        }

        $this->assertSame(array_sum(range(0, self::LONG - 1)), $sum);
    }

    public function test_a_long_list_still_held_at_script_end_does_not_crash(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            $list = \Phel::list(range(1, 300000));
            echo count($list);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame('300000', $process->stdout);
    }

    public function test_a_destructor_at_shutdown_still_reads_a_whole_long_list(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Holder
            {
                public static $list;
                public static $reader;
            }
            final class Reader
            {
                public function __destruct()
                {
                    echo iterator_count(Holder::$list->getIterator());
                }
            }
            Holder::$list = \Phel::list(range(1, 300000));
            Holder::$reader = new Reader();
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame('300000', $process->stdout);
    }

    public function test_a_destructor_in_the_same_garbage_cycle_still_reads_and_saves_the_whole_list(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            set_error_handler(static function (int $level, string $message): bool {
                echo "warning: {$message}\n";
                return true;
            });
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $list;
                public function __destruct()
                {
                    echo 'read ', iterator_count($this->list->getIterator()), "\n";
                    Saved::$list = $this->list;
                }
            }
            $reader = new Reader();
            $list = \Phel::list([...range(1, 5000), $reader]);
            $reader->list = $list;
            $reader = null;
            $list = null;
            gc_collect_cycles();
            gc_collect_cycles();
            echo 'saved ', iterator_count(Saved::$list->getIterator()), "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("read 5001\nsaved 5001\n", $process->stdout);
    }

    public function test_a_throwing_element_destructor_does_not_strand_the_rest_of_the_list(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Element
            {
                public static int $destructed = 0;
                public function __construct(private bool $throws) {}
                public function __destruct()
                {
                    ++self::$destructed;
                    if ($this->throws) {
                        throw new RuntimeException('element ' . self::$destructed);
                    }
                }
            }
            $list = \Phel::list(array_map(static fn(int $i): Element => new Element($i === 3000), range(1, 5000)));
            try {
                $list = null;
            } catch (RuntimeException $e) {
                echo 'caught ', $e->getMessage(), "\n";
            }
            echo 'destructed ', Element::$destructed, "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertMatchesRegularExpression('/^caught element \d+\ndestructed 5000\n$/', $process->stdout);
    }

    public function test_a_suspended_drain_in_a_fiber_does_not_stall_releases_elsewhere(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Pause
            {
                public function __destruct()
                {
                    Fiber::suspend();
                }
            }
            final class Counted
            {
                public static int $destructed = 0;
                public function __destruct()
                {
                    ++self::$destructed;
                }
            }
            $fiber = new Fiber(static function (): void {
                $list = \Phel::list([...range(1, 3000), new Pause(), ...range(1, 3000)]);
                $list = null;
            });
            $fiber->start();
            echo $fiber->isSuspended() ? "suspended\n" : "not suspended\n";
            $other = \Phel::list(array_map(static fn(): Counted => new Counted(), range(1, 5000)));
            $other = null;
            echo 'destructed ', Counted::$destructed, "\n";
            $fiber->resume();
            echo $fiber->isTerminated() ? "terminated\n" : "running\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("suspended\ndestructed 5000\nterminated\n", $process->stdout);
    }

    public function test_tails_kept_during_cycle_collections_do_not_pile_up(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Owner
            {
                public $list;
            }
            $round = static function (): void {
                $owner = new Owner();
                $owner->list = \Phel::list([...range(1, 5000), $owner]);
                $owner = null;
                gc_collect_cycles();
            };
            for ($i = 0; $i < 50; ++$i) {
                $round();
            }
            $before = memory_get_usage();
            for ($i = 0; $i < 300; ++$i) {
                $round();
            }
            echo intdiv(memory_get_usage() - $before, 1024 * 1024);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertLessThan(5, (int) $process->stdout, 'MB still held after 300 more rounds');
    }

    public function test_every_error_from_element_destructors_is_kept_in_the_chain(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Element
            {
                public function __construct(private ?string $error) {}
                public function __destruct()
                {
                    if ($this->error !== null) {
                        throw new RuntimeException($this->error);
                    }
                }
            }
            $list = \Phel::list(array_map(
                static fn(int $i): Element => new Element(in_array($i, [1500, 4000], true) ? "boom{$i}" : null),
                range(1, 5000),
            ));
            try {
                $list = null;
            } catch (RuntimeException $e) {
                $messages = [];
                for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                    $messages[] = $link->getMessage();
                }
                sort($messages);
                echo implode(' ', $messages);
            }
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame('boom1500 boom4000', $process->stdout);
    }

    public function test_a_tail_left_by_a_fiber_dropped_mid_release_is_freed_by_the_next_long_list(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Pause
            {
                public function __destruct()
                {
                    Fiber::suspend();
                }
            }
            final class Counted
            {
                public static int $destructed = 0;
                public function __destruct()
                {
                    ++self::$destructed;
                }
            }
            $fiber = new Fiber(static function (): void {
                $counted = static fn(int $n): array => array_map(static fn(): Counted => new Counted(), range(1, $n));
                $list = \Phel::list([...$counted(2000), new Pause(), ...$counted(3000)]);
                $list = null;
            });
            $fiber->start();
            $fiber = null;
            $kept = Counted::$destructed;
            $next = \Phel::list(range(1, 2048));
            echo $kept < 5000 ? 'kept ' : 'none kept ', Counted::$destructed, "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("kept 5000\n", $process->stdout);
    }

    public function test_a_long_list_collected_in_a_garbage_cycle_is_freed_without_crashing(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Owner
            {
                public $list;
            }
            $owner = new Owner();
            $owner->list = \Phel::list(range(1, 300000))->cons($owner);
            $owner = null;
            gc_collect_cycles();
            $next = \Phel::list(range(1, 2000));
            $next = null;
            echo 'freed';
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame('freed', $process->stdout);
    }

    public function test_errors_sharing_a_cause_or_wrapping_the_first_keep_a_finite_chain(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Element
            {
                public static ?Throwable $first = null;
                public static ?Throwable $shared = null;
                public function __construct(private string $mode) {}
                public function __destruct()
                {
                    $error = match ($this->mode) {
                        'shared' => new RuntimeException('shared-' . (self::$first === null ? 'one' : 'two'), 0, self::$shared),
                        'wrap' => new RuntimeException(self::$first === null ? 'plain' : 'wrapper', 0, self::$first),
                        default => null,
                    };
                    if ($error === null) {
                        return;
                    }
                    self::$first ??= $error;
                    throw $error;
                }
            }
            $run = static function (string $mode): string {
                Element::$first = null;
                Element::$shared = new LogicException('cause');
                $list = \Phel::list(array_map(
                    static fn(int $i): Element => new Element(in_array($i, [1500, 4000], true) ? $mode : ''),
                    range(1, 5000),
                ));
                try {
                    $list = null;
                } catch (Throwable $e) {
                    $messages = [];
                    for ($link = $e, $steps = 0; $link !== null && $steps < 20; $link = $link->getPrevious(), ++$steps) {
                        $messages[] = $link->getMessage();
                    }
                    sort($messages);
                    return implode(' ', $messages);
                }
                return 'nothing thrown';
            };
            echo $run('shared'), "\n", $run('wrap'), "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("cause shared-one shared-two\nplain wrapper\n", $process->stdout);
    }

    public function test_an_element_error_from_a_drain_during_a_build_waits_for_the_next_release(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Pause
            {
                public function __destruct()
                {
                    Fiber::suspend();
                }
            }
            final class Thrower
            {
                public function __destruct()
                {
                    throw new RuntimeException('late');
                }
            }
            $fiber = new Fiber(static function (): void {
                $list = \Phel::list([...range(1, 2000), new Pause(), ...range(1, 2500), new Thrower(), ...range(1, 499)]);
                $list = null;
            });
            $fiber->start();
            $fiber = null;
            try {
                $built = \Phel::list(range(1, 2048));
                echo 'built ', count($built), "\n";
            } catch (Throwable $e) {
                echo 'build threw ', $e->getMessage(), "\n";
            }
            try {
                $released = \Phel::list(range(1, 1100));
                $released = null;
                echo "release threw nothing\n";
            } catch (RuntimeException $e) {
                echo 'release threw ', $e->getMessage(), "\n";
            }
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("built 2048\nrelease threw late\n", $process->stdout);
    }

    private function autoloadPath(): string
    {
        return dirname(__DIR__, 6) . '/vendor/autoload.php';
    }

    /**
     * @return PersistentListInterface<int>
     */
    private function longList(): PersistentListInterface
    {
        /** @var PersistentListInterface<int> $list */
        $list = PersistentList::fromArray(new Hasher(), new Equalizer(), range(0, self::LONG - 1));

        return $list;
    }
}
