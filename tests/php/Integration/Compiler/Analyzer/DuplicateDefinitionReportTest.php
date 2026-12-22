<?php

declare(strict_types=1);

namespace PhelTest\Integration\Compiler\Analyzer;

use Phel\Build\BuildFacade;
use Phel\Shared\CompileOptions;
use Phel\Shared\Exceptions\CompilerException;
use PhelTest\Integration\Compiler\AbstractCompilerRuntimeTestCase;
use PhelTest\Support\RendersExceptionReportTrait;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;

/**
 * Pins what a redefinition actually prints: the error code, the wording, the
 * line and column the caret lands on, and the line naming the first definition.
 */
final class DuplicateDefinitionReportTest extends AbstractCompilerRuntimeTestCase
{
    use RendersExceptionReportTrait;

    private const string SOURCE = 'duplicate.phel';

    public function test_a_redefinition_names_the_code_the_caret_and_the_first_definition(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] Symbol 'f' is already bound in namespace 'repro.b'
            in duplicate.phel:3

            3| (defn f [x y] x)
                     ^

              first defined at duplicate.phel:2

            REPORT;

        $phelCode = "(ns repro.b)\n(defn f [x] x)\n(defn f [x y] x)";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_a_redefinition_of_a_def_underlines_the_whole_name(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] Symbol 'answer' is already bound in namespace 'repro.c'
            in duplicate.phel:3

            3| (def answer 43)
                    ^^^^^^

              first defined at duplicate.phel:2

            REPORT;

        $phelCode = "(ns repro.c)\n(def answer 42)\n(def answer 43)";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_an_alias_bound_to_two_namespaces_points_at_the_second_alias(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] Alias 's' already names phel.string in repro.d, so it cannot also name phel.json.
            in duplicate.phel:3

            1| (ns repro.d
            2|   (:require [phel.string :as s]
            3|             [phel.json :as s]))
                                          ^

            REPORT;

        $phelCode = "(ns repro.d\n  (:require [phel.string :as s]\n            [phel.json :as s]))";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_a_name_referred_from_two_namespaces_points_at_the_second_refer(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] 'join' is already referred from phel.string in repro.e, so it cannot also be referred from phel.core.
            in duplicate.phel:3

            1| (ns repro.e
            2|   (:require [phel.string :refer [join]]
            3|             [phel.core :refer [join]]))
                                              ^^^^

            REPORT;

        $phelCode = "(ns repro.e\n  (:require [phel.string :refer [join]]\n            [phel.core :refer [join]]))";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_two_implicit_aliases_for_different_namespaces_point_at_the_second_entry(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] Alias 'string' already names phel.string in repro.f, so it cannot also name app.string.
            in duplicate.phel:3

            1| (ns repro.f
            2|   (:require [phel.string]
            3|             [app.string]))
                            ^^^^^^^^^^

            REPORT;

        $phelCode = "(ns repro.f\n  (:require [phel.string]\n            [app.string]))";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_two_structs_whose_names_differ_only_in_case_point_at_the_second_name(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] 'point' and 'Point' compile to the same PHP class in namespace 'repro.g'
            in duplicate.phel:3

            3| (defstruct Point [x])
                          ^^^^^

              first defined at duplicate.phel:2

            REPORT;

        $phelCode = "(ns repro.g)\n(defstruct point [x])\n(defstruct Point [x])";

        self::assertSame($expected, $this->report($phelCode));
    }

    public function test_a_deftype_that_reuses_an_exception_class_points_at_the_deftype_name(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] 'NotFound' and 'notfound' compile to the same PHP class in namespace 'repro.h'
            in duplicate.phel:3

            3| (deftype notfound [x])
                        ^^^^^^^^

              first defined at duplicate.phel:2

            REPORT;

        $phelCode = "(ns repro.h)\n(defexception NotFound)\n(deftype notfound [x])";

        self::assertSame($expected, $this->report($phelCode));
    }

    #[DoesNotPerformAssertions]
    public function test_a_struct_rejected_for_its_fields_does_not_claim_its_php_class(): void
    {
        $this->report("(ns repro.i)\n(defstruct* point 1)");

        $this->compilerFacade->compile("(ns repro.i)\n(defstruct Point [x])", new CompileOptions()->setSource(self::SOURCE));
    }

    /**
     * `phel build` used to skip this check, so a file `phel run` rejects built.
     */
    public function test_a_redefinition_during_a_build_names_the_code(): void
    {
        $expected = <<<'REPORT'
            [PHEL004] Symbol 'f' is already bound in namespace 'repro.build'
            in duplicate.phel:3

            3| (defn f [x y] x)
                     ^

              first defined at duplicate.phel:2

            REPORT;

        BuildFacade::enableBuildMode();
        try {
            $report = $this->report("(ns repro.build)\n(defn f [x] x)\n(defn f [x y] x)");
        } finally {
            BuildFacade::disableBuildMode();
        }

        self::assertSame($expected, $report);
    }

    private function report(string $phelCode): string
    {
        try {
            $this->compilerFacade->compile($phelCode, new CompileOptions()->setSource(self::SOURCE));
        } catch (CompilerException $compilerException) {
            return $this->exceptionReport(
                $compilerException->getNestedException(),
                $compilerException->getCodeSnippet(),
            );
        }

        self::fail('Expected the compiler to reject: ' . $phelCode);
    }
}
