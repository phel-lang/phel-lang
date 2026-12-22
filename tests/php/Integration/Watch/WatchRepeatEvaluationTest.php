<?php

declare(strict_types=1);

namespace PhelTest\Integration\Watch;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Run\RunFacade;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use Phel\Watch\Application\NamespaceReloader;
use Phel\Watch\Application\NamespaceResolver;
use Phel\Watch\Application\ReloadOrchestrator;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Domain\ReloadEventPublisherInterface;
use Phel\Watch\Transfer\WatchEvent;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use Throwable;

final class WatchRepeatEvaluationTest extends TestCase implements ReloadEventPublisherInterface
{
    use RemoveDirTrait;

    private string $directory;

    private ReloadOrchestrator $watch;

    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $this->directory = sys_get_temp_dir() . '/phel-watch-repeat-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o700);
        $this->watch = new ReloadOrchestrator(
            new NamespaceResolver(),
            new NamespaceReloader(new RunFacade(), new BuildFacade(), $this),
            new RunFacade(),
            $this->createStub(ProjectReindexerInterface::class),
            $this,
        );
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function publish(array $events, array $reloadedNamespaces): void {}

    public function publishFailure(Throwable $error): void
    {
        $this->failures[] = $error->getMessage();
    }

    public function test_reloading_previous_file_contents_repeats_the_top_level_effect(): void
    {
        foreach ([1, 2, 1] as $value) {
            self::assertSame(['watched'], $this->save('watched', "(ns watched) {$this->write('result', (string) $value)}"));
            self::assertSame((string) $value, $this->read('result'));
        }

        self::assertSame([], $this->failures);
    }

    public function test_every_change_of_a_function_is_loaded(): void
    {
        foreach ([1, 2, 3] as $value) {
            self::assertSame(['watched'], $this->save('watched', "(ns watched) (def value (fn [] {$value})) {$this->write('result', '(value)')}"));
            self::assertSame((string) $value, $this->read('result'));
        }

        self::assertSame([], $this->failures);
    }

    public function test_a_defonce_keeps_its_value(): void
    {
        foreach ([1, 2] as $value) {
            $this->save('watched', "(ns watched) (defonce started {$value}) {$this->write('result', 'started')}");
            self::assertSame('1', $this->read('result'));
        }
    }

    public function test_a_change_that_fails_is_reported_and_the_next_one_loads(): void
    {
        self::assertSame(['watched'], $this->save('watched', '(ns watched) (def value (fn [] 1))'));
        self::assertSame([], $this->save('watched', '(ns watched) (def value (fn [] (not-defined 2)))'));
        self::assertCount(1, $this->failures);
        self::assertStringContainsString('not-defined', $this->failures[0]);

        self::assertSame(['watched'], $this->save('watched', "(ns watched) (def value (fn [] 3)) {$this->write('result', '(value)')}"));
        self::assertSame('3', $this->read('result'));
        self::assertCount(1, $this->failures);
    }

    public function test_the_interactive_mode_ends_with_the_reload(): void
    {
        foreach ([true, false] as $mode) {
            Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, $mode);
            $this->save('watched', '(ns watched) (def value 1)');
            $this->save('watched', '(ns watched) (def value (not-defined))');
            self::assertSame($mode, Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE));
        }
    }

    /**
     * Its state would start over whenever a file that requires it is saved.
     */
    public function test_an_unchanged_dependency_is_loaded_once(): void
    {
        $this->save('dep', "(ns dep) (def value 1) {$this->append('loads', 'd')}");
        self::assertSame(['watched'], $this->save('watched', '(ns watched (:require dep)) (def value dep/value)'));
        self::assertSame(['watched'], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));
        self::assertSame('d', $this->read('loads'));

        self::assertSame(['dep'], $this->save('dep', "(ns dep) (def value 2) {$this->append('loads', 'd')}"));
        self::assertSame(['watched'], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));
        self::assertSame('dd', $this->read('loads'));
        self::assertSame('2', $this->read('result'));
        self::assertSame([], $this->failures);
    }

    public function test_a_dependency_changed_outside_the_watched_paths_is_loaded_again(): void
    {
        $this->save('dep', '(ns dep) (def value 1)');
        $this->save('watched', '(ns watched (:require dep)) (def value dep/value)');
        file_put_contents($this->directory . '/dep.phel', '(ns dep) (def value 2)');

        self::assertSame(['dep', 'watched'], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));
        self::assertSame('2', $this->read('result'));
    }

    /**
     * The file that requires it cannot load, and its error would only hide
     * the one to fix.
     */
    public function test_only_the_error_of_a_broken_dependency_is_reported(): void
    {
        file_put_contents($this->directory . '/dep.phel', "(ns dep) {$this->append('loads', 'd')} (def value (not-defined))");

        self::assertSame([], $this->save('watched', '(ns watched (:require dep)) (def value dep/value)'));
        self::assertSame(["Cannot resolve symbol 'not-defined'"], $this->failures);
        self::assertSame('d', $this->read('loads'));
    }

    public function test_a_file_that_waited_for_a_broken_dependency_loads_once_that_is_fixed(): void
    {
        file_put_contents($this->directory . '/dep.phel', '(ns dep) (def value (not-defined))');
        file_put_contents($this->directory . '/mid.phel', '(ns mid (:require dep)) (def value dep/value)');
        self::assertSame([], $this->save('watched', "(ns watched (:require mid)) {$this->append('result', 'w')}"));

        self::assertSame(['dep', 'mid', 'watched'], $this->save('dep', '(ns dep) (def value 1)'));
        self::assertSame(['dep'], $this->save('dep', '(ns dep) (def value 2)'));
        self::assertSame('w', $this->read('result'));
        self::assertCount(1, $this->failures);
    }

    public function test_a_waiting_file_leaves_the_saves_of_other_files_alone(): void
    {
        file_put_contents($this->directory . '/dep.phel', "(ns dep) {$this->append('loads', 'd')} (def value (not-defined))");
        $this->save('watched', '(ns watched (:require dep)) (def value dep/value)');

        self::assertSame(['other'], $this->save('other', '(ns other) (def value 1)'));
        unlink($this->directory . '/dep.phel');
        self::assertSame(['other'], $this->save('other', '(ns other) (def value 2)'));
        self::assertCount(1, $this->failures);
        self::assertSame('d', $this->read('loads'));
    }

    public function test_a_require_that_cannot_be_found_does_not_stop_the_other_changed_files(): void
    {
        $paths = [];
        foreach (['bad' => '(ns bad (:require not.there))', 'consumer' => '(ns consumer (:require good))', 'good' => "(ns good) (def value 1) {$this->append('loads', 'g')}"] as $file => $source) {
            $paths[$file] = $this->directory . '/' . $file . '.phel';
            file_put_contents($paths[$file], $source);
        }

        self::assertSame(['good', 'consumer'], $this->watch->handleChanges(array_map(static fn(string $path): WatchEvent => new WatchEvent($path), array_values($paths)), [$this->directory]));
        self::assertSame('g', $this->read('loads'));
        self::assertCount(1, $this->failures);
        self::assertStringContainsString('not.there', $this->failures[0]);
    }

    public function test_a_file_loads_once_the_one_it_requires_is_created(): void
    {
        self::assertSame([], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));

        self::assertSame(['dep', 'watched'], $this->save('dep', '(ns dep) (def value 5)'));
        self::assertSame('5', $this->read('result'));
        self::assertCount(1, $this->failures);
    }

    public function test_a_circular_require_is_reported_once(): void
    {
        $events = [];
        foreach (['one' => 'two', 'two' => 'one'] as $file => $required) {
            $path = $this->directory . '/' . $file . '.phel';
            file_put_contents($path, "(ns {$file} (:require {$required}))");
            $events[] = new WatchEvent($path);
        }

        self::assertSame([], $this->watch->handleChanges($events, [$this->directory]));
        self::assertCount(1, $this->failures);
    }

    public function test_a_file_waits_for_the_one_it_requires_and_not_for_the_broken_one_behind(): void
    {
        file_put_contents($this->directory . '/dep.phel', '(ns dep) (def value (not-defined))');
        file_put_contents($this->directory . '/mid.phel', '(ns mid (:require dep)) (def value dep/value)');
        $this->save('watched', "(ns watched (:require mid)) {$this->write('result', 'mid/value')}");

        self::assertSame(['mid', 'watched'], $this->save('mid', '(ns mid) (def value 7)'));
        self::assertSame('7', $this->read('result'));
    }

    /**
     * The old version of `dep` is in memory, but the `ns` form of `watched`
     * would load what the new one requires.
     */
    public function test_a_file_waits_for_the_new_version_of_what_it_requires_when_that_one_waits(): void
    {
        $this->save('dep', '(ns dep) (def value 1)');
        file_put_contents($this->directory . '/broken.phel', '(ns broken) (def value (not-defined))');
        self::assertSame([], $this->save('dep', '(ns dep (:require broken)) (def value broken/value)'));
        self::assertSame([], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));

        self::assertSame(['broken', 'dep', 'watched'], $this->save('broken', '(ns broken) (def value 3)'));
        self::assertSame('3', $this->read('result'));
    }

    public function test_a_file_that_failed_runs_again_when_one_it_requires_was_fixed(): void
    {
        $this->save('dep', '(ns dep) (def value 1)');
        self::assertSame([], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/other')}"));
        self::assertCount(1, $this->failures);

        self::assertSame(['dep', 'watched'], $this->save('dep', '(ns dep) (def value 1) (def other 2)'));
        self::assertSame('2', $this->read('result'));
    }

    public function test_a_file_that_failed_runs_again_when_one_behind_what_it_requires_was_fixed(): void
    {
        $this->save('dep', '(ns dep) (def value (fn [] (php/intdiv 1 0)))');
        $this->save('mid', '(ns mid (:require dep)) (def value (fn [] (dep/value)))');
        self::assertSame([], $this->save('watched', "(ns watched (:require mid)) {$this->write('result', '(mid/value)')}"));

        self::assertSame(['dep', 'watched'], $this->save('dep', '(ns dep) (def value (fn [] 4))'));
        self::assertSame('4', $this->read('result'));
    }

    public function test_a_file_loads_with_the_last_good_version_of_what_it_requires(): void
    {
        $this->save('dep', '(ns dep) (def value 1)');
        $this->save('dep', '(ns dep) (def value (not-defined))');

        self::assertSame(['watched'], $this->save('watched', "(ns watched (:require dep)) {$this->write('result', 'dep/value')}"));
        self::assertSame('1', $this->read('result'));
    }

    public function test_a_file_that_is_new_or_changes_its_namespace_is_found(): void
    {
        $this->save('watched', '(ns watched) (def value 1)');

        self::assertSame(['added'], $this->save('added', '(ns added) (def value 2)'));
        self::assertSame(['watched'], $this->save('watched', "(ns watched (:require added)) {$this->write('result', 'added/value')}"));
        self::assertSame('2', $this->read('result'));
        self::assertSame(['renamed'], $this->save('added', '(ns renamed) (def value 3)'));
        self::assertSame([], $this->failures);
    }

    private function write(string $file, string $form): string
    {
        return '(php/file_put_contents ' . $this->path($file) . ' ' . $form . ')';
    }

    private function append(string $file, string $text): string
    {
        return '(php/file_put_contents ' . $this->path($file) . ' "' . $text . '" php/FILE_APPEND)';
    }

    private function path(string $file): string
    {
        return json_encode($this->directory . '/' . $file, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->directory . '/' . $file);
    }

    /**
     * @return list<string> the namespaces that were loaded
     */
    private function save(string $file, string $source): array
    {
        $path = $this->directory . '/' . $file . '.phel';
        file_put_contents($path, $source);

        return $this->watch->handleChanges([new WatchEvent($path)], [$this->directory]);
    }
}
