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
