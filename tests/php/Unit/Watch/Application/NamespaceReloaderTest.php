<?php

declare(strict_types=1);

namespace PhelTest\Unit\Watch\Application;

use LogicException;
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
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function bin2hex;
use function file_put_contents;
use function implode;
use function in_array;
use function mkdir;
use function random_bytes;
use function range;
use function sys_get_temp_dir;

/**
 * Random saves in a project of a few namespaces. For a while some of them are
 * broken, require each other in a circle or require what does not exist.
 */
final class NamespaceReloaderTest extends TestCase
{
    use RemoveDirTrait;

    private const int NAMESPACES = 6;

    private const string NOWHERE = 'nowhere';

    private string $directory;

    /** @var array<string, array{version: int, broken: bool, requires: list<string>}> */
    private array $disk = [];

    /** @var array<string, int> the version of each namespace in memory */
    private array $memory = [];

    /** @var list<string> */
    private array $changed = [];

    /** @var list<string> */
    private array $tried = [];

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
    public function test_what_was_saved_is_loaded_once_all_it_requires_is(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $reloader = $this->reloader();
        $names = array_map(static fn(int $i): string => 'n' . $i, range(0, self::NAMESPACES - 1));
        foreach ($names as $name) {
            $this->write($random, $names, $name);
        }

        $saved = [];
        $history = [];
        foreach (range(1, 25) as $_) {
            $this->changed = $this->pick($random, $names, 3) ?: ['n0'];
            foreach ($this->changed as $name) {
                $this->write($random, $names, $name);
                $saved[$name] = true;
            }

            $this->tried = [];
            $reloaded = $reloader->reload($this->changed, ['/src']);

            $history[] = 'save ' . implode(' ', $this->changed) . ' -> ' . implode(' ', $reloaded);
            $message = 'seed ' . $seed . "\n" . implode("\n", $history);
            foreach (array_keys($saved) as $name) {
                if ($this->canLoad($name)) {
                    self::assertSame($this->disk[$name]['version'], $this->memory[$name] ?? null, $name . ' is not the saved version, ' . $message);
                }
            }
        }
    }

    public static function seeds(): iterable
    {
        foreach (range(1, 60) as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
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
        $earlier = array_filter($names, static fn(string $other): bool => $other < $name);
        $this->disk[$name] = [
            'version' => $version,
            'broken' => $random->getInt(1, 4) === 1,
            'requires' => [
                ...$this->pick($random, $earlier, 3),
                ...$this->pick($random, array_values(array_diff($names, $earlier)), 20),
                ...$this->pick($random, [self::NOWHERE], 10),
            ],
        ];
        file_put_contents($this->directory . '/' . $name, $name . ' ' . $version);
    }

    private function canLoad(string $name): bool
    {
        try {
            $this->filesFor([$name]);
        } catch (RuntimeException) {
            return false;
        }

        return !$this->disk[$name]['broken'] && $this->hasAllItRequires($name);
    }

    private function hasAllItRequires(string $name): bool
    {
        return array_all($this->disk[$name]['requires'], fn(string $required): bool => isset($this->memory[$required]));
    }

    /**
     * @param list<string> $namespaces
     *
     * @return list<NamespaceInformation>
     */
    private function filesFor(array $namespaces): array
    {
        $files = [];
        $visit = function (string $name, array $path) use (&$visit, &$files): void {
            if ($name === self::NOWHERE || in_array($name, $path, true)) {
                throw new RuntimeException(implode(' ', [...$path, $name]));
            }

            foreach ($this->disk[$name]['requires'] as $required) {
                $visit($required, [...$path, $name]);
            }

            $files[$name] ??= new NamespaceInformation($this->directory . '/' . $name, $name, $this->disk[$name]['requires']);
        };
        foreach ($namespaces as $namespace) {
            $visit($namespace, []);
        }

        return array_values($files);
    }

    private function reloader(): NamespaceReloader
    {
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $buildFacade->method('getDependenciesForNamespace')->willReturnCallback(fn(array $_, array $namespaces): array => $this->filesFor($namespaces));

        $runFacade = $this->createStub(RunFacadeInterface::class);
        $runFacade->method('evalFile')->willReturnCallback(function (NamespaceInformation $file): void {
            $name = $file->getNamespace();
            $version = $this->disk[$name]['version'];
            if (in_array($name, $this->tried, true)) {
                throw new LogicException($name . ' runs twice in one save');
            }

            if (($this->memory[$name] ?? null) === $version && !in_array($name, $this->changed, true)) {
                throw new LogicException($name . ' runs although this version is loaded');
            }

            if (!$this->hasAllItRequires($name)) {
                throw new LogicException($name . ' runs before what it requires');
            }

            $this->tried[] = $name;
            if ($this->disk[$name]['broken']) {
                throw new RuntimeException($name . ' is broken');
            }

            $this->memory[$name] = $version;
        });

        $publisher = $this->createStub(ReloadEventPublisherInterface::class);
        $publisher->method('publishFailure')->willReturnCallback(static function (Throwable $throwable): void {
            if ($throwable instanceof LogicException) {
                self::fail($throwable->getMessage());
            }
        });

        return new NamespaceReloader($runFacade, $buildFacade, $publisher);
    }
}
