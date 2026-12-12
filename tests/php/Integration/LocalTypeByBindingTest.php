<?php

declare(strict_types=1);

namespace PhelTest\Integration;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Symbol;
use Phel\Shared\CompileOptions;
use PHPUnit\Framework\TestCase;

use function preg_match;
use function str_replace;

final class LocalTypeByBindingTest extends TestCase
{
    private const string FORM = '(let [^string OUTER "abc"] (loop [x [1 2]] (count x)))';

    private CompilerFacade $compilerFacade;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        new BuildFacade()->compileFile(
            __DIR__ . '/../../../src/phel/core.phel',
            tempnam(sys_get_temp_dir(), 'phel-core'),
        );
        $this->compilerFacade = new CompilerFacade();
    }

    public function test_a_loop_local_keeps_its_own_type_when_an_outer_local_has_its_generated_name(): void
    {
        $loopName = $this->generatedLoopName();
        $form = str_replace('OUTER', $loopName, self::FORM);

        Symbol::resetGen();
        $php = $this->compilerFacade->compile($form, new CompileOptions()->setSource('local-type-probe'))->getPhpCode();
        self::assertMatchesRegularExpression('/\$' . $loopName . ' = \S+::vector\(/', $php);

        Symbol::resetGen();
        $count = $this->compilerFacade->eval($form, new CompileOptions()->setSource('local-type-eval'));

        self::assertSame(2, $count);
    }

    private function generatedLoopName(): string
    {
        Symbol::resetGen();
        $php = $this->compilerFacade->compile(
            str_replace('OUTER', 'outer', self::FORM),
            new CompileOptions()->setSource('local-type-name'),
        )->getPhpCode();
        self::assertSame(1, preg_match('/\$(__phel_local_\d+) = \S+::vector\(/', $php, $match));

        return $match[1];
    }
}
