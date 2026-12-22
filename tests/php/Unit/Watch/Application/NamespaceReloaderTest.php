<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application;

use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Watch\Application\NamespaceReloader;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

use function array_all;
use function array_any;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function bin2hex;
use function file_put_contents;
use function implode;
use function in_array;
use function json_encode;
use function ksort;
use function mkdir;
use function random_bytes;
use function range;
use function sort;
use function sprintf;
use function sys_get_temp_dir;

/**
 * Random saves in a project of a few namespaces, compared after each one to
 * what the files on disk ask for. For a while some of them are broken, use a
 * name that only a later version of another one has, require each other in a
 * circle or require what does not exist.
 *
 * @phpstan-type SourceFile array{version: int, broken: bool, uses: array<string, int>, requires: list<string>}
 */
final class NamespaceReloaderTest extends TestCase
{
    use RemoveDirTrait;

    private const int NAMESPACES = 6;

    private const int SAVES = 25;

    private const string NOWHERE = 'nowhere';

    private string $directory;

    /** @var array<string, SourceFile> */
    private array $disk = [];

    /** @var array<string, int> the version of each namespace in memory */
    private array $memory = [];

    /** @var list<string> */
    private array $ran = [];

    /** @var list<string> */
    private array $ranTooEarly = [];

    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-reloader-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    #[DataProvider('seeds')]
    public function test_each_save_loads_what_the_files_ask_for(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $reloader = $this->reloader();
        $names = array_map(static fn(int $i): string => 'n' . $i, range(0, self::NAMESPACES - 1));
        foreach ($names as $name) {
            $this->write($random, $names, $name);
        }

        $saved = [];
        $lastRun = [];
        $story = sprintf("seed %d\n%s", $seed, json_encode($this->disk));
        foreach (range(1, self::SAVES) as $_) {
            $changed = $this->pick($random, $names, 3) ?: ['n0'];
            foreach ($changed as $name) {
                $this->write($random, $names, $name);
                $story .= "\n  " . $name . ' ' . json_encode($this->disk[$name]);
            }

            $saved = [...$saved, ...$changed];
            $before = $this->memory;
            $expected = $this->expectedMemory($saved);
            $this->ran = [];
            $this->failures = [];

            $reloaded = $reloader->reload($changed, ['/src']);

            $story .= sprintf("\nsave %s: ran %s, loaded %s", implode(' ', $changed), implode(' ', $this->ran), implode(' ', $reloaded));
            ksort($this->memory);
            self::assertSame($expected, $this->memory, 'In memory, ' . $story);
            self::assertSame([], $this->ranTooEarly, 'Ran before something it requires, ' . $story);
            self::assertSame(array_unique($this->ran), $this->ran, 'Ran twice, ' . $story);
            self::assertSame(array_values(array_filter($this->ran, $this->isLoaded(...))), $reloaded, 'The result, ' . $story);
            self::assertSame($this->expectedFailures($changed), $this->failures, 'Reported, ' . $story);
            foreach ($this->ran as $name) {
                $version = $this->disk[$name]['version'];
                self::assertTrue(
                    in_array($name, $changed, true) || (
                        ($before[$name] ?? null) !== $version && (
                            in_array($name, $this->closureOf($changed), true)
                            || ($lastRun[$name] ?? null) !== $version
                            || array_intersect($this->disk[$name]['requires'], $reloaded) !== []
                        )
                    ),
                    $name . ' had no reason to run, ' . $story,
                );
                $lastRun[$name] = $version;
            }
        }
    }

    public static function seeds(): iterable
    {
        foreach (range(1, 100) as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    /**
     * Everything that was saved and all it requires, as far as it can load.
     *
     * @param list<string> $saved
     *
     * @return array<string, int>
     */
    private function expectedMemory(array $saved): array
    {
        $expected = $this->memory;
        foreach ($this->closureOf($saved) as $name) {
            $requires = array_diff($this->closure($name), [$name]);
            if (array_all($requires, static fn(string $required): bool => isset($expected[$required])) && $this->loads($name, $expected)) {
                $expected[$name] = $this->disk[$name]['version'];
            }
        }

        ksort($expected);

        return $expected;
    }

    /**
     * @param list<string> $changed
     *
     * @return list<string>
     */
    private function expectedFailures(array $changed): array
    {
        $failures = array_map(
            static fn(string $name): string => $name . ' is broken',
            array_values(array_filter($this->ran, fn(string $name): bool => !$this->isLoaded($name))),
        );
        foreach ($changed as $name) {
            try {
                $this->closure($name);
            } catch (RuntimeException $exception) {
                $failures[] = $exception->getMessage();
            }
        }

        $failures = array_values(array_unique($failures));
        sort($failures);
        sort($this->failures);

        return $failures;
    }

    private function isLoaded(string $name): bool
    {
        return ($this->memory[$name] ?? null) === $this->disk[$name]['version'];
    }

    /**
     * @param array<string, int> $memory
     */
    private function loads(string $name, array $memory): bool
    {
        return !$this->disk[$name]['broken']
            && !array_any($this->disk[$name]['uses'], static fn(int $version, string $used): bool => $memory[$used] < $version);
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> one of so many
     */
    private function pick(Randomizer $random, array $names, int $oneOf): array
    {
        return array_values(array_filter($names, static fn(string $_): bool => $random->getInt(1, $oneOf) === 1));
    }

    /**
     * @param list<string> $names
     */
    private function write(Randomizer $random, array $names, string $name): void
    {
        $version = ($this->disk[$name]['version'] ?? 0) + 1;
        $earlier = array_values(array_filter($names, static fn(string $other): bool => $other < $name));
        $requires = $this->pick($random, $earlier, 2);
        $uses = [];
        foreach ($this->pick($random, $requires, 5) as $used) {
            $uses[$used] = $this->disk[$used]['version'] + 1;
        }

        $this->disk[$name] = [
            'version' => $version,
            'broken' => $random->getInt(1, 4) === 1,
            'uses' => $uses,
            'requires' => [
                ...$requires,
                ...$this->pick($random, array_values(array_diff($names, $earlier)), 30),
                ...$this->pick($random, [self::NOWHERE], 10),
            ],
        ];
        file_put_contents($this->directory . '/' . $name, $name . ' ' . $version);
    }

    /**
     * @param list<string> $path
     *
     * @return list<string> with all it requires, in dependency order
     */
    private function closure(string $name, array $path = []): array
    {
        if (in_array($name, $path, true)) {
            throw new RuntimeException('circular');
        }

        $closure = [];
        foreach ($this->disk[$name]['requires'] as $required) {
            if ($required === self::NOWHERE) {
                throw new RuntimeException($name . ' requires what does not exist');
            }

            $closure[] = $this->closure($required, [...$path, $name]);
        }

        return array_values(array_unique([...array_merge(...$closure), $name]));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> without those that require what does not exist
     */
    private function closureOf(array $names): array
    {
        $closures = [];
        foreach ($names as $name) {
            try {
                $closures[] = $this->closure($name);
            } catch (RuntimeException) {
            }
        }

        return array_values(array_unique(array_merge(...$closures)));
    }

    private function reloader(): NamespaceReloader
    {
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $buildFacade->method('getDependenciesForNamespace')->willReturnCallback(fn(array $_, array $namespaces): array => array_map(
            fn(string $name): NamespaceInformation => new NamespaceInformation($this->directory . '/' . $name, $name, $this->disk[$name]['requires']),
            array_values(array_unique(array_merge(...array_map(fn(string $name): array => $this->closure($name), $namespaces)))),
        ));

        $runFacade = $this->createStub(RunFacadeInterface::class);
        $runFacade->method('evalFile')->willReturnCallback(function (NamespaceInformation $file): void {
            $name = $file->getNamespace();
            $this->ran[] = $name;
            if (array_diff($this->closure($name), [$name, ...array_keys($this->memory)]) !== []) {
                $this->ranTooEarly[] = $name;
            }

            if (!$this->loads($name, $this->memory + [$name => 0])) {
                throw new RuntimeException($name . ' is broken');
            }

            $this->memory[$name] = $this->disk[$name]['version'];
        });

        $publisher = $this->createStub(ReloadEventPublisherInterface::class);
        $publisher->method('publishFailure')->willReturnCallback(function (Throwable $throwable): void {
            $this->failures[] = $throwable->getMessage();
        });

        return new NamespaceReloader($runFacade, $buildFacade, $publisher);
    }
}
