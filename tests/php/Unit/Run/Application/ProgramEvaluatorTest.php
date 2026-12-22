<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application;

use Phel\Run\Application\ProgramEvaluator;
use Phel\Shared\CompiledFile;
use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\NamespaceInformation;
use PHPUnit\Framework\TestCase;

final class ProgramEvaluatorTest extends TestCase
{
    public function test_the_index_is_saved_before_the_namespace_the_program_starts_with(): void
    {
        $calls = [];
        $buildFacade = $this->createStub(BuildFacadeInterface::class);
        $buildFacade->method('flushCompiledCodeCache')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'save';
        });
        $buildFacade->method('evalFile')->willReturnCallback(static function (string $file) use (&$calls): CompiledFile {
            $calls[] = $file;

            return new CompiledFile($file, '', '');
        });

        new ProgramEvaluator($buildFacade)->evaluate([
            new NamespaceInformation('lib.phel', 'app.lib', []),
            new NamespaceInformation('main.phel', 'app\\main', ['app.lib']),
            new NamespaceInformation('json.phel', 'phel.json', []),
        ], 'app.main');

        self::assertSame(['lib.phel', 'save', 'main.phel', 'json.phel'], $calls);
    }
}
