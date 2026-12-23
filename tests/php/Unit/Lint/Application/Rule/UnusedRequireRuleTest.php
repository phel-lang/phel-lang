<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Rule;

use Phel\Lint\Application\Rule\UnusedRequireRule;
use Phel\Shared\LintRuleCodes;
use PHPUnit\Framework\Attributes\TestWith;

final class UnusedRequireRuleTest extends RuleTestCase
{
    public function test_it_flags_require_whose_alias_is_never_used(): void
    {
        $rule = new UnusedRequireRule();
        $source = <<<PHEL
(ns user
  (:require foo\\bar :as b))

42
PHEL;
        $analysis = $this->buildAnalysis($source);

        $diagnostics = $rule->apply($analysis);

        self::assertNotEmpty($diagnostics);
        self::assertSame(LintRuleCodes::UNUSED_REQUIRE, $diagnostics[0]->code);
    }

    public function test_it_does_not_flag_require_whose_alias_is_used(): void
    {
        $rule = new UnusedRequireRule();
        $source = <<<PHEL
(ns user
  (:require foo\\bar :as b))

(b/call 1)
PHEL;
        $analysis = $this->buildAnalysis($source);

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_does_not_flag_a_dot_separated_require_used_via_its_implicit_alias(): void
    {
        $rule = new UnusedRequireRule();
        // `(:require foo.bar)` binds the alias `bar`, not `foo.bar`.
        $source = <<<PHEL
(ns user
  (:require foo.bar))

(bar/call 1)
PHEL;
        $analysis = $this->buildAnalysis($source);

        self::assertSame([], $rule->apply($analysis));
    }

    public function test_it_flags_a_dot_separated_require_that_is_never_used(): void
    {
        $rule = new UnusedRequireRule();
        $source = <<<PHEL
(ns user
  (:require foo.bar))

42
PHEL;
        $analysis = $this->buildAnalysis($source);

        $diagnostics = $rule->apply($analysis);

        self::assertCount(1, $diagnostics);
        self::assertStringContainsString('foo.bar', $diagnostics[0]->message);
    }

    public function test_it_does_not_flag_require_used_only_in_a_loaded_file(): void
    {
        $source = <<<PHEL
(ns user
  (:require phel.string :as str)
  (:require phel.json :refer [encode]))

(load "user/helpers")
PHEL;
        $loaded = <<<PHEL
(in-ns user)

(defn shout [s] (encode (str/upper-case s)))
PHEL;

        self::assertSame([], new UnusedRequireRule()->apply($this->buildAnalysisWithLoadedSource($source, $loaded)));
    }

    public function test_it_still_flags_require_unused_in_the_file_and_its_loaded_files(): void
    {
        $source = <<<PHEL
(ns user
  (:require phel.string :as str))

(load "user/helpers")
PHEL;
        $loaded = <<<PHEL
(in-ns user)

(defn shout [s] s)
PHEL;

        $diagnostics = new UnusedRequireRule()->apply($this->buildAnalysisWithLoadedSource($source, $loaded));

        self::assertCount(1, $diagnostics);
        self::assertSame(LintRuleCodes::UNUSED_REQUIRE, $diagnostics[0]->code);
    }

    public function test_it_does_not_flag_when_a_load_cannot_be_followed(): void
    {
        $source = <<<PHEL
(ns user
  (:require phel.string :as str))

(load (str "user/" "helpers"))
PHEL;

        self::assertSame([], new UnusedRequireRule()->apply($this->buildAnalysisWithLoadedSource($source, null)));
    }

    public function test_it_does_not_flag_require_used_inside_a_set_literal(): void
    {
        $source = <<<PHEL
(ns user
  (:require phel.string :as str))

(def words #{(str/upper-case "a")})
PHEL;

        self::assertSame([], new UnusedRequireRule()->apply($this->buildAnalysis($source)));
    }

    #[TestWith(['(:require app.shapes :as s)', '(defn f [^s/Point p] p)'])]
    #[TestWith(['(:require app.shapes :as s)', '(defn f [^?s/Point p] p)'])]
    #[TestWith(['(:require app.shapes :as s)', '(defn f [^{:tag s/Point} p] p)'])]
    #[TestWith(['(:require app.shapes :refer [Point])', '(defn f [^Point p] p)'])]
    #[TestWith(['(:require my-app.shapes) (:use my-app.shapes.Point)', '(Point. 1)'])]
    #[TestWith(['(:require my-app.shapes)', '(instance? my_app.shapes.Point 1)'])]
    #[TestWith(['(:require app.shapes)', '(defn f [^app.shapes.Point p] p)'])]
    public function test_a_type_of_the_namespace_needs_the_require(string $clauses, string $code): void
    {
        self::assertSame([], new UnusedRequireRule()->apply($this->buildAnalysis("(ns user {$clauses})\n{$code}")));
    }

    public function test_a_class_of_another_namespace_does_not(): void
    {
        $analysis = $this->buildAnalysis("(ns user (:require app.shapes) (:use app.shapes-old.Point))\n(Point. 1)");

        self::assertCount(1, new UnusedRequireRule()->apply($analysis));
    }

    public function test_a_type_tag_does_not_count_as_a_require_alias(): void
    {
        $source = <<<PHEL
(ns user
  (:require phel.string))

(defn f [^string s] s)
PHEL;

        self::assertCount(1, new UnusedRequireRule()->apply($this->buildAnalysis($source)));
    }
}
