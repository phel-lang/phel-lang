<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel\Build\Application\CachedTypes;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironment;
use Phel\Lang\Symbol;
use Phel\Shared\Facade\CompilerFacadeInterface;
use PHPUnit\Framework\TestCase;

final class CachedTypesTest extends TestCase
{
    private GlobalEnvironment $environment;

    private CachedTypes $cachedTypes;

    protected function setUp(): void
    {
        $this->environment = new GlobalEnvironment();
        $compilerFacade = self::createStub(CompilerFacadeInterface::class);
        $compilerFacade->method('getGlobalEnvironment')->willReturn($this->environment);
        $this->cachedTypes = new CachedTypes($compilerFacade);
    }

    public function test_no_other_type_can_take_the_php_class_of_a_type_of_the_entry(): void
    {
        self::assertTrue($this->cachedTypes->reserve($this->entry(['app' => ['point', 'line'], 'other' => ['Point']])));
        $this->environment->addPhpClass('app', Symbol::create('point'));
        $this->environment->addPhpClass('other', Symbol::create('line'));

        $this->expectExceptionMessage("'line' and 'Line' compile to the same PHP class in namespace 'app'");
        $this->environment->addPhpClass('app', Symbol::create('Line'));
    }

    public function test_an_ns_form_gives_the_names_free(): void
    {
        $this->cachedTypes->reserve($this->entry(['app' => ['point']]));
        $this->environment->clearPhpClasses('app');

        self::assertTrue($this->cachedTypes->reserve($this->entry(['app' => ['Point']])));
    }

    public function test_the_compiler_does_not_take_them_for_declared(): void
    {
        $this->cachedTypes->reserve($this->entry(['app' => ['DateTime']]));

        self::assertSame([], $this->environment->getPhpClasses('app'));
    }

    public function test_an_entry_can_be_reserved_again(): void
    {
        $this->cachedTypes->reserve($this->entry(['app' => ['point']]));

        self::assertTrue($this->cachedTypes->reserve($this->entry(['app' => ['point']])));
    }

    public function test_the_entry_is_refused_when_a_type_has_the_php_class_of_another_one(): void
    {
        $this->environment->addPhpClass('app', Symbol::create('Point'));

        self::assertFalse($this->cachedTypes->reserve($this->entry(['app' => ['point']])));
    }

    public function test_the_types_are_not_those_of_the_file_that_loads_the_entry(): void
    {
        $this->environment->enterCompileUnit();
        $this->environment->addPhpClass('app', Symbol::create('own'));
        $this->cachedTypes->reserve($this->entry(['app' => ['point']]));

        self::assertSame(['app' => ['own']], $this->environment->leaveCompileUnit()['types']);
    }

    /**
     * @param array<string, list<string>> $types
     */
    private function entry(array $types): CompiledEntry
    {
        return new CompiledEntry('key', [], [], [], ['refers' => [], 'require_aliases' => [], 'use_aliases' => []], [], $types);
    }
}
