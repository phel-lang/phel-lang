<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel;
use Phel\Build\Application\LoadedSources;
use Phel\Build\Application\LoadingFile;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Lang\Keyword;
use Phel\Lang\Registry;
use Phel\Lang\TagHandlers\BuiltinTagHandlers;
use Phel\Lang\TagRegistry;
use Phel\Shared\CompilerConstants;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\ReplConstants;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function sys_get_temp_dir;

final class LoadedSourcesTest extends TestCase
{
    use RemoveDirTrait;

    /** @var array<string, mixed> */
    private array $definitionsOfOtherTests = [];

    protected function setUp(): void
    {
        $this->definitionsOfOtherTests = Registry::getInstance()->snapshot();
        Phel::clear();
    }

    protected function tearDown(): void
    {
        Registry::getInstance()->restore($this->definitionsOfOtherTests);
    }

    public function test_the_key_follows_the_source_and_all_that_it_requires(): void
    {
        $key = $this->mainKey();

        self::assertSame($key, $this->mainKey());
        self::assertNotSame($key, $this->mainKey(main: 'changed'));
        self::assertNotSame($key, $this->mainKey(lib: 'changed'));
        self::assertNotSame($key, $this->mainKey(base: 'changed'), 'what lib requires');
        self::assertSame($key, $this->mainKey(other: 'changed'), 'a file that main does not require');
        self::assertNotSame($key, $this->mainKey(level: 2));
        self::assertNotSame($key, $this->mainKey(compiler: 'another version'));
        self::assertNotSame($key, $this->mainKey(environment: 'MODE=a'));
    }

    public function test_the_key_does_not_depend_on_the_order_in_which_others_were_loaded(): void
    {
        $sources = new LoadedSources('test');
        $this->load($sources, 'app.other', 'other');
        $this->load($sources, 'app.base', 'base');
        $this->load($sources, 'app.lib', 'lib', ['app.base']);

        self::assertSame($this->mainKey(), $sources->key($this->start($sources, 'app.main', 'main', ['app.lib'])));
    }

    public function test_a_clojure_name_stands_for_the_phel_namespace(): void
    {
        $keys = [];
        foreach (['a', 'b'] as $code) {
            $sources = new LoadedSources('test');
            $this->load($sources, 'phel.string', $code);
            $keys[] = $sources->key($this->start($sources, 'app.main', 'main', ['clojure.string']));
        }

        self::assertNotSame($keys[0], $keys[1]);
    }

    public function test_what_requires_a_split_namespace_follows_its_parts(): void
    {
        $key = function (string $first, string $second): ?string {
            $sources = new LoadedSources('test');
            $lib = $this->start($sources, 'app.lib', 'lib');
            $this->loadPart($sources, 'app.lib', '/first.phel', $first);
            $this->loadPart($sources, 'app.lib', '/second.phel', $second);
            $sources->finish($lib);

            return $sources->key($this->start($sources, 'app.main', 'main', ['app.lib']));
        };

        self::assertSame($key('1', '2'), $key('1', '2'));
        self::assertNotSame($key('1', '2'), $key('changed', '2'));
        self::assertNotSame($key('1', '2'), $key('1', 'changed'));
    }

    public function test_an_entry_goes_with_the_parts_it_was_compiled_with(): void
    {
        $directory = sys_get_temp_dir() . '/phel-loaded-sources-' . bin2hex(random_bytes(6));
        mkdir($directory);
        try {
            file_put_contents($directory . '/first.phel', '1');
            file_put_contents($directory . '/second.phel', '2');
            $sources = new LoadedSources('test');
            $lib = $this->start($sources, 'app.lib', 'lib');
            $this->loadPart($sources, 'app.lib', $directory . '/first.phel', '1');
            $second = $this->loadPart($sources, 'app.lib', $directory . '/second.phel', '2');
            $sources->finish($lib);

            $ofLib = $this->entryOf($sources, $lib);
            $ofSecond = $this->entryOf($sources, $second);
            self::assertTrue($sources->isCurrent($lib, $ofLib));
            self::assertTrue($sources->isCurrent($second, $ofSecond));

            file_put_contents($directory . '/first.phel', 'changed');
            $later = new LoadedSources('test');
            $lib = $this->start($later, 'app.lib', 'lib');
            self::assertFalse($later->isCurrent($lib, $ofLib), 'it will load another version');
            $this->loadPart($later, 'app.lib', $directory . '/first.phel', 'changed');
            $second = $this->startPart($later, 'app.lib', $directory . '/second.phel', '2');
            self::assertSame($ofSecond->key, $later->key($second));
            self::assertFalse($later->isCurrent($second, $ofSecond), 'another version came before it');
        } finally {
            $this->removeDir($directory);
        }
    }

    public function test_a_part_that_is_loaded_again_keeps_its_key_and_its_place(): void
    {
        $sources = new LoadedSources('test');
        $this->load($sources, 'app.lib', 'lib');
        $first = $this->loadPart($sources, 'app.lib', '/first.phel', '1');
        $second = $this->loadPart($sources, 'app.lib', '/second.phel', '2');
        $again = $this->loadPart($sources, 'app.lib', '/first.phel', '1');

        self::assertSame($sources->key($first), $sources->key($again));
        self::assertTrue($sources->isCurrent($again, $this->entryOf($sources, $first)));
        self::assertSame(['/first.phel'], array_keys($second->loadedBefore));
    }

    public function test_what_requires_a_file_that_failed_has_a_key_for_the_place_where_it_stopped(): void
    {
        $key = function (bool $fails, string ...$defined): ?string {
            Phel::clear();
            $sources = new LoadedSources('test');
            $lib = $this->start($sources, 'app.lib', 'lib');
            foreach ($defined as $name) {
                Phel::addDefinition('app.lib', $name, true);
            }

            $fails ? $sources->fail($lib) : $sources->finish($lib);

            return $sources->key($this->start($sources, 'app.main', 'main', ['app.lib']));
        };

        self::assertNotSame($key(false, 'a'), $key(true, 'a'));
        self::assertSame($key(true, 'a'), $key(true, 'a'));
        self::assertNotSame($key(true, 'a'), $key(true, 'a', 'b'));
    }

    public function test_a_primary_that_goes_on_after_a_part_failed_is_not_taken_from_the_cache(): void
    {
        $sources = new LoadedSources('test');
        $lib = $this->start($sources, 'app.lib', 'lib');
        $part = $this->startPart($sources, 'app.lib', __FILE__, (string) file_get_contents(__FILE__));
        $sources->fail($part);

        self::assertFalse($sources->isCurrent($lib, $this->entryOf($sources, $lib)));
    }

    public function test_what_was_typed_at_the_prompt_is_not_cached(): void
    {
        $this->startPrompt();
        $sources = new LoadedSources('test');
        $this->load($sources, 'phel.core', 'core');
        $this->load($sources, 'app.lib', 'lib', defines: 'macro');
        $this->load($sources, 'app.page', 'page', ['app.lib']);
        self::assertNotNull($sources->key($this->start($sources, 'app.main', 'main', ['phel.core', 'app.page'])));

        Phel::addDefinition('phel.core', '*ns*', 'user');
        self::assertNotNull($sources->key($this->start($sources, 'app.main', 'main', ['phel.core', 'app.page'])));

        Phel::addDefinition('app.lib', 'macro', 'typed');
        $page = $this->start($sources, 'app.page', 'page', ['app.lib']);
        self::assertNull($sources->key($page), 'it requires the namespace with the typed macro');
        $sources->finish($page);
        self::assertNull($sources->key($this->start($sources, 'app.main', 'main', ['app.page'])));
        self::assertNull($sources->key($this->startPart($sources, 'app.lib', '/part.phel', 'part')), 'a part of that namespace');

        Phel::addDefinition('typed.here', 'f', 'typed');
        self::assertNull($sources->key($this->start($sources, 'app.other', 'other', ['typed.here'])));
    }

    /**
     * A macro that the file does not have any more is still defined, and only
     * here.
     */
    public function test_a_namespace_that_was_loaded_in_two_versions_is_not_cached(): void
    {
        $this->startPrompt();
        $sources = new LoadedSources('test');
        $this->load($sources, 'app.lib', 'lib');
        $this->load($sources, 'app.lib', 'lib');
        self::assertNotNull($sources->key($this->start($sources, 'app.main', 'main', ['app.lib'])));

        $changed = $this->start($sources, 'app.lib', 'changed');
        self::assertNull($sources->key($changed));
        $sources->finish($changed);
        self::assertNull($sources->key($this->start($sources, 'app.main', 'main', ['app.lib'])));
    }

    public function test_a_split_namespace_with_two_versions_of_a_part_is_not_cached(): void
    {
        $this->startPrompt();
        $sources = new LoadedSources('test');
        foreach (['part', 'changed'] as $code) {
            $lib = $this->start($sources, 'app.lib', 'lib');
            $this->loadPart($sources, 'app.lib', '/part.phel', $code);
            $sources->finish($lib);
        }

        self::assertNull($sources->key($this->start($sources, 'app.main', 'main', ['app.lib'])));
    }

    public function test_a_namespace_that_a_host_defines_in_php_can_be_required_by_cached_code(): void
    {
        Phel::addDefinition('host.functions', 'f', true);
        $sources = new LoadedSources('test');

        self::assertNotNull($sources->key($this->start($sources, 'app.main', 'main', ['host.functions'])));
    }

    /**
     * The compiler finds a loaded namespace by its full name, too.
     */
    public function test_an_entry_names_what_the_file_uses_without_a_require(): void
    {
        $uses = function (string $other): array {
            $sources = new LoadedSources('test');
            $this->load($sources, 'app.base', 'base');
            $this->load($sources, 'app.other', $other);
            $main = $this->start($sources, 'app.main', 'main', ['app.base']);

            return [$sources, $main, $sources->noteUses($main, ['app.main', 'app.base', 'app\\other'])];
        };

        [$sources, $main, $used] = $uses('other');
        self::assertSame(['app.other'], array_keys($used));
        $entry = new CompiledEntry((string) $sources->key($main), [], [], $used, ['refers' => [], 'require_aliases' => [], 'use_aliases' => []], []);
        self::assertTrue($sources->isCurrent($main, $entry));

        [$sources, $main] = $uses('changed');
        self::assertSame($entry->key, $sources->key($main));
        self::assertFalse($sources->isCurrent($main, $entry));

        $sources = new LoadedSources('test');
        self::assertFalse($sources->isCurrent($this->start($sources, 'app.main', 'main', ['app.base']), $entry), 'it is not loaded');
    }

    /**
     * Its macros have in them what it uses.
     */
    public function test_what_requires_a_file_follows_what_that_uses_without_a_require(): void
    {
        $key = function (string $other): ?string {
            $sources = new LoadedSources('test');
            $this->load($sources, 'app.other', $other);
            $lib = $this->start($sources, 'app.lib', 'lib');
            $sources->noteUses($lib, ['app.other']);
            $sources->finish($lib);

            return $sources->key($this->start($sources, 'app.main', 'main', ['app.lib']));
        };

        self::assertSame($key('other'), $key('other'));
        self::assertNotSame($key('other'), $key('changed'));
    }

    /**
     * Its code has the macros of its parts in it.
     */
    public function test_an_entry_names_what_the_parts_use_that_it_was_compiled_with(): void
    {
        $sources = new LoadedSources('test');
        $this->load($sources, 'app.other', 'other');
        $lib = $this->start($sources, 'app.lib', 'lib');
        $part = $this->startPart($sources, 'app.lib', '/part.phel', 'part');
        $sources->noteUses($part, ['app.other']);
        $sources->finish($part);

        self::assertSame(['app.other'], array_keys($sources->noteUses($lib, ['app.lib'])));
    }

    public function test_the_key_follows_the_reader_tags_in_the_source(): void
    {
        $key = function (string $readers, string $main): ?string {
            TagRegistry::getInstance()->clear();
            BuiltinTagHandlers::registerAll(TagRegistry::getInstance());
            $sources = new LoadedSources('test');
            $file = $this->start($sources, 'data-readers', $readers);
            TagRegistry::getInstance()->register('app/twice', static fn(mixed $form): mixed => $form);
            $sources->finish($file);

            return $sources->key($this->start($sources, 'app.main', $main));
        };

        try {
            self::assertSame($key('readers', '#app/twice 1'), $key('readers', '#app/twice 1'));
            self::assertNotSame($key('readers', '#app/twice 1'), $key('changed', '#app/twice 1'));
            self::assertSame($key('readers', '#inst "2026"'), $key('changed', '#inst "2026"'), 'the tag is not in the source');
        } finally {
            TagRegistry::getInstance()->clear();
            BuiltinTagHandlers::registerAll(TagRegistry::getInstance());
        }
    }

    /**
     * It can be a macro of a file that `load-file` has read.
     */
    public function test_what_uses_code_without_a_known_file_is_not_cached(): void
    {
        Phel::addDefinition('app.helpers', 'm', true, Phel::map(Keyword::create('macro'), true));
        $sources = new LoadedSources('test');
        $main = $this->start($sources, 'app.main', 'main');
        self::assertNotNull($sources->key($main));

        self::assertSame([], $sources->noteUses($main, ['app.helpers']));
        self::assertNull($sources->key($main));
    }

    public function test_a_namespace_that_comes_compiled_stands_for_the_version_it_comes_with(): void
    {
        $key = function (?string $core, string $version): ?string {
            $sources = new LoadedSources($version);
            $sources->finish($sources->start(new NamespaceInformation('/core.phel', 'phel.core', []), '/core.phel', $core, 0));

            return $sources->key($this->start($sources, 'app.main', 'main', ['phel.core']));
        };

        self::assertSame($key(null, '1.0.0'), $key(null, '1.0.0'));
        self::assertNotSame($key(null, '1.0.0'), $key(null, '1.1.0'));
        self::assertNotSame($key(null, '1.0.0'), $key('core', '1.0.0'));
    }

    private function mainKey(
        string $main = 'main',
        string $lib = 'lib',
        string $base = 'base',
        string $other = 'other',
        int $level = 0,
        string $compiler = 'test',
        string $environment = '',
    ): ?string {
        $sources = new LoadedSources($compiler, $environment);
        $this->load($sources, 'app.base', $base);
        $this->load($sources, 'app.lib', $lib, ['app.base']);
        $this->load($sources, 'app.other', $other);

        return $sources->key($sources->start(new NamespaceInformation('/main.phel', 'app.main', ['app.lib']), '/main.phel', $main, $level));
    }

    /**
     * @param list<string> $requires
     */
    private function load(LoadedSources $sources, string $namespace, string $code, array $requires = [], ?string $defines = null): void
    {
        $file = $this->start($sources, $namespace, $code, $requires);
        if ($defines !== null) {
            Phel::addDefinition($namespace, $defines, $code);
        }

        $sources->finish($file);
    }

    /**
     * @param list<string> $requires
     */
    private function start(LoadedSources $sources, string $namespace, string $code, array $requires = []): LoadingFile
    {
        $path = '/' . $namespace . '.phel';

        return $sources->start(new NamespaceInformation($path, $namespace, $requires), $path, $code, 0);
    }

    private function startPart(LoadedSources $sources, string $namespace, string $path, string $code): LoadingFile
    {
        return $sources->start(new NamespaceInformation($path, $namespace, [], isPrimaryDefinition: false), $path, $code, 0);
    }

    private function loadPart(LoadedSources $sources, string $namespace, string $path, string $code): LoadingFile
    {
        $file = $this->startPart($sources, $namespace, $path, $code);
        $sources->finish($file);

        return $file;
    }

    private function entryOf(LoadedSources $sources, LoadingFile $file): CompiledEntry
    {
        return new CompiledEntry((string) $sources->key($file), $file->loadedBefore, $file->loads, [], ['refers' => [], 'require_aliases' => [], 'use_aliases' => []], []);
    }

    private function startPrompt(): void
    {
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);
    }
}
