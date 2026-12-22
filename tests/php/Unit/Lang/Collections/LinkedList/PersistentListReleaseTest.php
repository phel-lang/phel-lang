<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lang\Collections\LinkedList;

use Fiber;
use Phel\Lang\Collections\LinkedList\PersistentList;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Equalizer;
use Phel\Lang\Hasher;
use PhelTest\Support\Subprocess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

use function dirname;
use function explode;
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

    /**
     * @return iterable<string, array{int}>
     */
    public static function holderIndexes(): iterable
    {
        yield 'past the first anchor' => [2000];
        yield 'in the middle' => [150_000];
        yield 'the last element' => [299_999];
    }

    #[DataProvider('holderIndexes')]
    public function test_a_long_list_in_a_garbage_cycle_through_its_own_element_is_freed_by_the_first_collection(int $holderIndex): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Holder
            {
                public $list;
            }
            $warm = \Phel::list(range(1, 2000));
            $warm = null;
            gc_collect_cycles();
            $start = memory_get_usage();
            $holder = new Holder();
            $values = range(1, 300000);
            $values[(int) $argv[2]] = $holder;
            $holder->list = \Phel::list($values);
            $holder = null;
            $values = null;
            gc_collect_cycles();
            echo intdiv(memory_get_usage() - $start, 1024 * 1024), "\n";
            gc_collect_cycles();
            $next = \Phel::list(range(1, 2000));
            $next = null;
            gc_collect_cycles();
            echo 'end';
            PHP, $this->autoloadPath(), (string) $holderIndex]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        [$heldMb, $end] = explode("\n", $process->stdout);
        self::assertLessThan(5, (int) $heldMb, 'MB still held after the first collection');
        self::assertSame('end', $end);
    }

    public function test_a_long_list_in_a_garbage_cycle_is_freed_after_a_collection_emptied_the_root_buffer(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Holder
            {
                public $list;
            }
            final class Counted
            {
                public static int $destructed = 0;
                public function __destruct()
                {
                    ++self::$destructed;
                }
            }
            $values = range(1, 300000);
            for ($i = 295000; $i < 300000; ++$i) {
                $values[$i] = new Counted();
            }
            $holder = new Holder();
            $values[2000] = $holder;
            $holder->list = \Phel::list($values);
            $values = null;
            gc_collect_cycles();
            $holder = null;
            gc_collect_cycles();
            echo 'destructed ', Counted::$destructed, "\n";
            $next = \Phel::list(range(1, 2000));
            $next = null;
            gc_collect_cycles();
            echo 'end';
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("destructed 5000\nend", $process->stdout);
    }

    public function test_a_long_list_a_destructor_saves_during_a_collection_is_read_whole_and_freed_later(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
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
            $warm = \Phel::list(range(1, 2000));
            $warm = null;
            gc_collect_cycles();
            $start = memory_get_usage();
            $reader = new Reader();
            $values = range(1, 300000);
            $values[2000] = $reader;
            $reader->list = \Phel::list($values);
            $reader = null;
            $values = null;
            gc_collect_cycles();
            Saved::$list = null;
            $next = \Phel::list(range(1, 2000));
            $next = null;
            gc_collect_cycles();
            echo intdiv(memory_get_usage() - $start, 1024 * 1024);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        [$read, $heldMb] = explode("\n", $process->stdout);
        self::assertSame('read 300000', $read);
        self::assertLessThan(5, (int) $heldMb, 'MB still held after the saved list is freed');
    }

    public function test_a_long_list_saved_during_a_collection_is_freed_by_refcount_later(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $self;
                public $list;
                public function __destruct()
                {
                    Saved::$list = $this->list;
                }
            }
            $warm = \Phel::list(range(1, 2000));
            $warm = null;
            gc_collect_cycles();
            $start = memory_get_usage();
            $reader = new Reader();
            $reader->self = $reader;
            $reader->list = \Phel::list(range(1, 300000));
            $reader = null;
            gc_collect_cycles();
            echo count(Saved::$list), "\n";
            Saved::$list = null;
            echo intdiv(memory_get_usage() - $start, 1024 * 1024);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        [$count, $heldMb] = explode("\n", $process->stdout);
        self::assertSame('300000', $count);
        self::assertLessThan(5, (int) $heldMb, 'MB still held after the saved list is dropped');
    }

    public function test_a_long_list_dropped_by_a_destructor_the_collector_runs_is_freed(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Builder
            {
                public $self;
                public function __destruct()
                {
                    $list = \Phel::list(range(1, 300000));
                    echo count($list), "\n";
                    $list = null;
                }
            }
            $warm = \Phel::list(range(1, 2000));
            $warm = null;
            gc_collect_cycles();
            $start = memory_get_usage();
            $builder = new Builder();
            $builder->self = $builder;
            $builder = null;
            gc_collect_cycles();
            echo intdiv(memory_get_usage() - $start, 1024 * 1024);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        [$count, $heldMb] = explode("\n", $process->stdout);
        self::assertSame('300000', $count);
        self::assertLessThan(5, (int) $heldMb, 'MB still held after the collection');
    }

    public function test_an_anchor_that_survived_a_collection_links_only_the_next_anchor_on_its_rest_chain(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            use Phel\Lang\Collections\LinkedList\PersistentList;
            use Phel\Lang\Collections\LinkedList\ReleaseAnchorList;
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $list;
                public function __destruct()
                {
                    Saved::$list = $this->list;
                }
            }
            $link = new ReflectionProperty(ReleaseAnchorList::class, 'nextAnchor');
            $nextAnchorOnRest = static function (PersistentList $cell): ?ReleaseAnchorList {
                for ($cell = $cell->rest(); $cell instanceof PersistentList; $cell = $cell->rest()) {
                    if ($cell instanceof ReleaseAnchorList) {
                        return $cell;
                    }
                }
                return null;
            };
            $links = static function (PersistentList $list) use ($link, $nextAnchorOnRest): array {
                $found = [];
                for ($cell = $list; $cell instanceof PersistentList; $cell = $cell->rest()) {
                    if ($cell instanceof ReleaseAnchorList) {
                        $held = iterator_to_array($link->getValue($cell), false);
                        $found[] = match (true) {
                            $held === [] => 'none',
                            $held === [$nextAnchorOnRest($cell)] => 'next',
                            default => 'other',
                        };
                    }
                }
                return $found;
            };
            $reader = new Reader();
            $values = range(1, 5000);
            $values[2000] = $reader;
            $reader->list = \Phel::list($values);
            $reader = null;
            $values = null;
            gc_collect_cycles();
            echo 'survivor ', implode(' ', $links(Saved::$list)), "\n";
            $anchor = Saved::$list;
            while (!$anchor instanceof ReleaseAnchorList) {
                $anchor = $anchor->rest();
            }
            $below = $anchor->rest();
            while ($below->count() !== 1023) {
                $below = $below->rest();
            }
            $consed = $below->cons(0);
            echo 'withMeta ', implode(' ', $links($anchor->withMeta(\Phel::map()))), "\n";
            echo 'cons ', $consed instanceof ReleaseAnchorList ? implode(' ', $links($consed)) : 'no anchor', "\n";
            echo 'fresh ', implode(' ', $links(\Phel::list(range(1, 5000)))), "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame(
            "survivor next next next none\nwithMeta none next next none\ncons none\nfresh none none none none\n",
            $process->stdout,
        );
    }

    public function test_a_list_that_survived_a_collection_still_finds_its_key_in_sorted_collections(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $self;
                public $list;
                public function __destruct()
                {
                    Saved::$list = $this->list;
                }
            }
            $rescue = static function ($list) {
                $reader = new Reader();
                $reader->self = $reader;
                $reader->list = $list;
                $list = null;
                $reader = null;
                gc_collect_cycles();
                $saved = Saved::$list;
                Saved::$list = null;
                return $saved;
            };
            $rescued = $rescue(\Phel::list(range(1, 2048)));
            $twice = $rescue($rescue(\Phel::list(range(1, 3000))));
            $map = \Phel::sortedMap($rescued, 'v');
            $set = \Phel::sortedSet([$rescued]);
            $fresh = \Phel::list(range(1, 2048));
            echo 'map ', $map->find($fresh), ' ', count($map->put($fresh, 'w')), "\n";
            echo 'set ', var_export($set->contains($fresh), true), ' ', count($set->add($fresh)), "\n";
            echo 'php ', $rescued <=> $fresh, ' ', var_export($rescued == $fresh, true), "\n";
            echo 'twice ', var_export($twice == \Phel::list(range(1, 3000)), true), "\n";
            $back = unserialize(serialize($rescued));
            echo 'serialized ', var_export($back == $fresh, true), ' ', var_export($back->equals($fresh), true), ' ', count($back), "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("map v 1\nset true 1\nphp 0 true\ntwice true\nserialized true true 2048\n", $process->stdout);
    }

    public function test_a_list_serialized_before_the_anchor_link_restores_as_a_sorted_map_key(): void
    {
        // `serialize(\Phel::list(range(1, 1024)))` on main at fe2e62734, gzip and base64.
        $payload = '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nSX7qLNkH3WW7KPOkn3UWbKPOkv2UWfJPuos2UedJfuos2QfdZbso86SfdRZso86S/ZRZ8k+6izZR50l+6izZB91luyjzpJ91FmyjzpL9lFnyT7qLNlHnSX7qLNkH3WW7KPOkn3UWbKPOkv2UWfJPuos2UedJfuos2QfdZbso86SfdRZso86S/ZRZ8k+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qlOyjRsk+apTso0bJPmqU7KNGyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqW7KNmyT5qluyjZsk+apbso2bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+apXso1bJPmqV7KNWyT5qleyjVsk+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPmqX7KN2yT5ql+yjdsk+apfso3bJPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso46XkoHUtw9ytDzI2fIgo+VBZsuDrJYHuVoe5G55kN3yIC2X9Wi5rEfLZT1aLuvRclmPlst6tFzWo+WyHi2X9Wi5rEfLZT1bLuvZclnPlst6tlzWP9Nw6t8ApgY1jhmxCgA=';
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $self;
                public $list;
                public function __destruct()
                {
                    Saved::$list = $this->list;
                }
            }
            set_error_handler(static function (int $level, string $message): bool {
                echo "warning: {$message}\n";
                return true;
            });
            $old = gzdecode(base64_decode($argv[2]));
            $restored = unserialize($old);
            $fresh = \Phel::list(range(1, 1024));
            $map = \Phel::sortedMap($restored, 'v');
            echo 'restored ', var_export($restored == $fresh, true), ' ', $map->find($fresh), ' ', count($map->put($fresh, 'w')), "\n";
            $reader = new Reader();
            $reader->self = $reader;
            $reader->list = \Phel::list(range(1, 3072));
            $reader = null;
            gc_collect_cycles();
            echo 'written ', var_export(serialize($fresh) === $old, true), ' ', var_export(serialize(Saved::$list) === serialize(\Phel::list(range(1, 3072))), true), "\n";
            PHP, $this->autoloadPath(), $payload]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("restored true v 1\nwritten true true\n", $process->stdout);
    }

    public function test_an_element_that_reads_the_list_while_waking_up_sees_it_whole(): void
    {
        // On main at fe2e62734: a 1,024-cell list whose first element, a `Waker`, holds the list; gzip and base64.
        $payload = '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9lHnavmQ55J7WrKPOkv2UWfJPuos2UedJfuos2QfdZbso86SfdRZso86S/ZRZ8k+6izZR50l+6izZB91luyjzpJ91FmyjzpL9lFnyT7qLNlHnSX7qLNkH3WW7KPOkn3UWbKPOkv2UWfJPuos2UedJfuos2QfdZbso86SfdRZso86S/ZRZ8k+6izZR50l+6izZB91luyjzpJ91FmyjzpL9lFnyT7qLNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UeNkn3UKNlHjZJ91CjZR42SfdQo2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR82SfdQs2UfNkn3ULNlHzZJ91CzZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHrZJ91CrZR62SfdQq2Uetkn3UKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UVbKPukr2UVfJPuoq2UddJfuoq2QfdZXso66SfdRVso+6SvZRV8k+6irZR10l+6irZB91leyjrpJ91FWyj7pK9lFXyT7qKtlHXSX7qKtkH3WV7KOukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2UfdJfuou2QfdZfso+6SfdRdso+6S/ZRd8k+6i7ZR90l+6i7ZB91l+yj7pJ91F2yj7pL9lF3yT7qLtlH3SX7qLtkH3WX7KPukn3UXbKPukv2UXfJPuou2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZR+2SfdQu2Uftkn3ULtlH7ZJ91C7ZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91FOyj3pK9lFPyT7qKdlHPSX7qKdkH/WU7KOekn3UU7KPekr2UU/JPuop2Uc9Jfuop2Qf9ZTso56SfdRTso96SvZRT8k+6inZRz0l+6inZB/1lOyjnpJ91PFSMpD67kGOlgc5Wx5ktDzIbHmQ1fIgV8uD3C0PslsepOWyHi2X9Wi5rEfLZT1aLuvRclmPlst6tFzWo+WyHi2X9Wi5rGfLZT1bLuvZclnPlsv6PzSc+ld6UFi3NLEKAA==';
        $process = Subprocess::run([PHP_BINARY, '-r', <<<'PHP'
            require $argv[1];
            final class Waker
            {
                public $list;
                public function __wakeup(): void
                {
                    echo 'woke ', count($this->list), "\n";
                }
            }
            $list = unserialize(gzdecode(base64_decode($argv[2])));
            echo 'restored ', count($list), ' ', var_export($list->first()->list === $list, true), "\n";
            PHP, $this->autoloadPath(), $payload]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("woke 1024\nrestored 1024 true\n", $process->stdout);
    }

    public function test_dumping_a_list_that_survived_a_collection_inspects_each_element_once(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Saved
            {
                public static $list;
            }
            final class Reader
            {
                public $self;
                public $list;
                public function __destruct()
                {
                    Saved::$list = $this->list;
                }
            }
            final class Last
            {
                public static int $inspected = 0;
                public function __debugInfo(): array
                {
                    ++self::$inspected;
                    return [];
                }
            }
            $values = range(1, 3071);
            $values[] = new Last();
            $reader = new Reader();
            $reader->self = $reader;
            $reader->list = \Phel::list($values);
            $values = null;
            $reader = null;
            gc_collect_cycles();
            ob_start();
            var_dump(Saved::$list);
            ob_end_clean();
            echo 'var_dump ', Last::$inspected, "\n";
            Last::$inspected = 0;
            print_r(Saved::$list, true);
            echo 'print_r ', Last::$inspected, "\n";
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("var_dump 1\nprint_r 1\n", $process->stdout);
    }

    public function test_heads_sharing_one_tail_do_not_each_rescan_it_during_a_collection(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Owner
            {
                public $self;
                public $heads = [];
            }
            // CPU time of the fastest round: on a busy machine a collection
            // also waits for its turn, and the ratio of two waits says nothing.
            // Windows counts CPU time in steps of 16 ms, longer than a round.
            $cpuMicroseconds = static function (): int {
                if (DIRECTORY_SEPARATOR === '\\') {
                    return intdiv(hrtime(true), 1000);
                }
                $usage = getrusage();
                return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000
                    + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
            };
            $collect = static function (int $tailLength) use ($cpuMicroseconds): int {
                $times = [];
                for ($round = 0; $round < 3; ++$round) {
                    $tail = \Phel::list(range(1, $tailLength));
                    $owner = new Owner();
                    $owner->self = $owner;
                    for ($i = 0; $i < 20000; ++$i) {
                        $owner->heads[] = $tail->cons($i);
                    }
                    $tail = null;
                    $owner = null;
                    $start = $cpuMicroseconds();
                    gc_collect_cycles();
                    $times[] = $cpuMicroseconds() - $start;
                }
                return max(1, min($times));
            };
            $plainHeads = $collect(2046);
            $anchorHeads = $collect(2047);
            echo intdiv($anchorHeads, $plainHeads);
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        // A rescan per head measured about 200 times the plain heads; one scan 5 to 10 times.
        self::assertLessThan(50, (int) $process->stdout, 'anchor heads over plain heads, collection time');
    }

    public function test_a_million_cell_list_in_a_garbage_cycle_through_its_own_element_is_freed(): void
    {
        $process = Subprocess::run([PHP_BINARY, '-d', 'memory_limit=-1', '-r', <<<'PHP'
            require $argv[1];
            final class Holder
            {
                public $list;
            }
            $collect = static function (): void {
                $holder = new Holder();
                $values = range(1, 1000000);
                $values[2000] = $holder;
                $holder->list = \Phel::list($values);
                $holder = null;
                $values = null;
                gc_collect_cycles();
            };
            $collect();
            echo "freed\n";
            $fiber = new Fiber($collect);
            $fiber->start();
            echo $fiber->isTerminated() ? 'freed in a fiber' : 'fiber still running';
            PHP, $this->autoloadPath()]);

        self::assertSame(0, $process->exitCode, $process->stderr);
        self::assertSame("freed\nfreed in a fiber", $process->stdout);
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
