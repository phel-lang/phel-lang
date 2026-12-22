<?php

declare(strict_types=1);

namespace PhelTest\Integration\Watch;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Run\RunFacade;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use Phel\Watch\Application\NamespaceResolver;
use Phel\Watch\Application\ReloadOrchestrator;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Phel\Watch\Transfer\WatchEvent;
use PHPUnit\Framework\TestCase;
use Throwable;

final class WatchRepeatEvaluationTest extends TestCase implements ReloadEventPublisherInterface
{
    private string $directory;

    private string $source;

    private string $result;

    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $this->directory = sys_get_temp_dir() . '/phel-watch-repeat-' . bin2hex(random_bytes(6));
        $this->source = $this->directory . '/watched.phel';
        $this->result = $this->directory . '/result.txt';
        mkdir($this->directory, 0o700);
    }

    protected function tearDown(): void
    {
        foreach ([$this->result, $this->source] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        rmdir($this->directory);
    }

    public function publish(array $events, array $reloadedNamespaces): void {}

    public function publishFailure(Throwable $error): void
    {
        $this->failures[] = $error->getMessage();
    }

    public function test_reloading_previous_file_contents_repeats_the_top_level_effect(): void
    {
        foreach ([1, 2, 1] as $value) {
            self::assertSame(['watched'], $this->save('(ns watched) ' . $this->writeResult((string) $value)));
            self::assertStringEqualsFile($this->result, (string) $value);
        }

        self::assertSame([], $this->failures);
    }

    public function test_every_change_of_a_function_is_loaded(): void
    {
        foreach ([1, 2, 3] as $value) {
            self::assertSame(['watched'], $this->save("(ns watched) (def value (fn [] {$value})) " . $this->writeResult('(value)')));
            self::assertStringEqualsFile($this->result, (string) $value);
        }

        self::assertSame([], $this->failures);
        self::assertFalse(
            (bool) Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE),
            'only a reload may define a name again',
        );
    }

    public function test_a_change_that_fails_is_reported_and_the_next_one_loads(): void
    {
        self::assertSame(['watched'], $this->save('(ns watched) (def value (fn [] 1))'));
        self::assertSame([], $this->save('(ns watched) (def value (fn [] (not-defined 2)))'));
        self::assertCount(1, $this->failures);
        self::assertStringContainsString('not-defined', $this->failures[0]);

        self::assertSame(['watched'], $this->save('(ns watched) (def value (fn [] 3)) ' . $this->writeResult('(value)')));
        self::assertStringEqualsFile($this->result, '3');
        self::assertCount(1, $this->failures);
    }

    private function writeResult(string $form): string
    {
        return '(php/file_put_contents ' . json_encode($this->result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ' ' . $form . ')';
    }

    /**
     * @return list<string> the namespaces that were loaded
     */
    private function save(string $source): array
    {
        file_put_contents($this->source, $source);

        return new ReloadOrchestrator(
            new NamespaceResolver(),
            new RunFacade(),
            new BuildFacade(),
            $this->createStub(ProjectReindexerInterface::class),
            $this,
        )->handleChanges([new WatchEvent($this->source)], [$this->directory]);
    }
}
