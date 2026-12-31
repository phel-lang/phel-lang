<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Domain\Test;

use Phel\Run\Domain\Test\TestCommandOptions;
use PHPUnit\Framework\TestCase;

final class TestCommandOptionsTest extends TestCase
{
    public function test_empty_filter(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertSame('{:filter nil :testdox false :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_random_filter(): void
    {
        $options = TestCommandOptions::fromArray(['filter' => 'example']);

        self::assertSame('{:filter "example" :testdox false :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_include_tag_list(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['integration', 'smoke'],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :include [:integration :smoke]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_exclude_tag_list(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::EXCLUDE => ['slow'],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :exclude [:slow]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_ns_pattern_list(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::NS_PATTERNS => ['phel.http.*', 'phel.json.**'],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :ns-patterns ["phel.http.*" "phel.json.**"]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_filters_list(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::FILTERS => ['foo-'],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :filters ["foo-"]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_all_selectors_combined(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['integration'],
            TestCommandOptions::EXCLUDE => ['slow'],
            TestCommandOptions::NS_PATTERNS => ['phel.http.*'],
            TestCommandOptions::FILTERS => ['get-'],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :include [:integration] :exclude [:slow] :ns-patterns ["phel.http.*"] :filters ["get-"]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_selector_empty_strings_are_dropped(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['integration', '', 'smoke'],
            TestCommandOptions::EXCLUDE => [''],
            TestCommandOptions::NS_PATTERNS => ['', 'phel.http.*'],
            TestCommandOptions::FILTERS => [''],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :include [:integration :smoke] :ns-patterns ["phel.http.*"]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_non_array_selector_is_ignored(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => 'not-an-array',
            TestCommandOptions::EXCLUDE => null,
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false}',
            $options->asPhelHashMap(),
        );
    }

    public function test_no_testdox(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertSame('{:filter nil :testdox false :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_false_testdox(): void
    {
        $options = TestCommandOptions::fromArray(['testdox' => false]);

        self::assertSame('{:filter nil :testdox false :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_null_testdox(): void
    {
        $options = TestCommandOptions::fromArray(['testdox' => null]);

        self::assertSame('{:filter nil :testdox false :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_true_testdox(): void
    {
        $options = TestCommandOptions::fromArray(['testdox' => 'true']);

        self::assertSame('{:filter nil :testdox true :fail-fast false :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_fail_fast(): void
    {
        $options = TestCommandOptions::fromArray(['fail-fast' => true]);

        self::assertSame('{:filter nil :testdox false :fail-fast true :stack-trace false}', $options->asPhelHashMap());
    }

    public function test_stack_trace(): void
    {
        $options = TestCommandOptions::fromArray(['stack-trace' => true]);

        self::assertSame('{:filter nil :testdox false :fail-fast false :stack-trace true}', $options->asPhelHashMap());
    }

    public function test_single_reporter(): void
    {
        $options = TestCommandOptions::fromArray(['reporters' => ['dot']]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :reporters [:dot]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_multiple_reporters(): void
    {
        $options = TestCommandOptions::fromArray(['reporters' => ['dot', 'junit-xml']]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :reporters [:dot :junit-xml]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_reporters_filter_out_empty_strings(): void
    {
        $options = TestCommandOptions::fromArray(['reporters' => ['dot', '', 'tap']]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :reporters [:dot :tap]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_junit_output_emitted_when_path_is_set(): void
    {
        $options = TestCommandOptions::fromArray([
            'reporters' => ['junit-xml'],
            'junit-output' => 'build/junit.xml',
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :reporters [:junit-xml] :junit-output "build/junit.xml"}',
            $options->asPhelHashMap(),
        );
    }

    public function test_junit_output_empty_string_is_ignored(): void
    {
        $options = TestCommandOptions::fromArray([
            'reporters' => ['junit-xml'],
            'junit-output' => '',
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :reporters [:junit-xml]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_include_and_exclude_roundtrip_preserves_all_keys(): void
    {
        $input = [
            TestCommandOptions::FILTER => 'add-',
            TestCommandOptions::TESTDOX => true,
            TestCommandOptions::FAIL_FAST => true,
            TestCommandOptions::REPORTERS => ['dot', 'junit-xml'],
            TestCommandOptions::JUNIT_OUTPUT => 'build/junit.xml',
            TestCommandOptions::INCLUDE => ['integration'],
            TestCommandOptions::EXCLUDE => ['slow'],
            TestCommandOptions::NS_PATTERNS => ['phel.http.**'],
            TestCommandOptions::FILTERS => ['get-'],
        ];

        $printed = TestCommandOptions::fromArray($input)->asPhelHashMap();

        self::assertStringContainsString(':filter "add-"', $printed);
        self::assertStringContainsString(':testdox true', $printed);
        self::assertStringContainsString(':fail-fast true', $printed);
        self::assertStringContainsString(':reporters [:dot :junit-xml]', $printed);
        self::assertStringContainsString(':junit-output "build/junit.xml"', $printed);
        self::assertStringContainsString(':include [:integration]', $printed);
        self::assertStringContainsString(':exclude [:slow]', $printed);
        self::assertStringContainsString(':ns-patterns ["phel.http.**"]', $printed);
        self::assertStringContainsString(':filters ["get-"]', $printed);
    }

    public function test_empty_then_populated_produces_stable_shape(): void
    {
        $empty = TestCommandOptions::fromArray([]);
        $populated = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['integration'],
        ]);

        self::assertStringStartsWith('{:filter nil :testdox false :fail-fast false', $empty->asPhelHashMap());
        self::assertStringStartsWith('{:filter nil :testdox false :fail-fast false', $populated->asPhelHashMap());
    }

    public function test_selector_values_survive_exact_string_equality_check(): void
    {
        // Regression-style coverage: every key that arrives from the CLI must
        // appear in the printed hash-map exactly once, in the order the
        // generator produces.
        $printed = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['a', 'b'],
            TestCommandOptions::EXCLUDE => ['c'],
            TestCommandOptions::NS_PATTERNS => ['x.*'],
            TestCommandOptions::FILTERS => ['y'],
        ])->asPhelHashMap();

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :include [:a :b] :exclude [:c] :ns-patterns ["x.*"] :filters ["y"]}',
            $printed,
        );
    }

    public function test_filter_with_quote_character_is_escaped_by_printer(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::FILTER => 'has "quotes"',
        ]);

        // The Printer must render the string with escaped quotes so that the
        // generated Phel expression is syntactically valid.
        self::assertStringContainsString(':filter "has \\"quotes\\""', $options->asPhelHashMap());
    }

    public function test_non_string_entries_in_string_list_are_dropped(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::INCLUDE => ['ok', 42, null, 'smoke', false],
            TestCommandOptions::FILTERS => [12, 'keep', true],
        ]);

        self::assertSame(
            '{:filter nil :testdox false :fail-fast false :stack-trace false :include [:ok :smoke] :filters ["keep"]}',
            $options->asPhelHashMap(),
        );
    }

    public function test_ns_patterns_preserve_order_and_get_printed_as_strings(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::NS_PATTERNS => ['phel.a.*', 'phel.b.**', 'phel.c'],
        ]);

        self::assertStringContainsString(
            ':ns-patterns ["phel.a.*" "phel.b.**" "phel.c"]',
            $options->asPhelHashMap(),
        );
    }

    public function test_filter_roundtrips_a_plain_substring_verbatim(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::FILTER => 'add-',
        ]);

        self::assertSame(
            '{:filter "add-" :testdox false :fail-fast false :stack-trace false}',
            $options->asPhelHashMap(),
        );
    }

    public function test_junit_output_with_spaces_quoted_by_printer(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::REPORTERS => ['junit-xml'],
            TestCommandOptions::JUNIT_OUTPUT => 'build dir/junit.xml',
        ]);

        self::assertStringContainsString(
            ':junit-output "build dir/junit.xml"',
            $options->asPhelHashMap(),
        );
    }

    public function test_junit_output_rejects_non_string_type(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::JUNIT_OUTPUT => 42,
        ]);

        self::assertStringNotContainsString(':junit-output', $options->asPhelHashMap());
    }

    public function test_list_only_flag_emits_keyword(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::LIST_ONLY => true,
        ]);

        self::assertStringContainsString(':list-only true', $options->asPhelHashMap());
    }

    public function test_list_only_default_false_is_omitted(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertStringNotContainsString(':list-only', $options->asPhelHashMap());
    }

    public function test_only_tests_emits_string_vector(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::ONLY_TESTS => ['phel.core/foo', 'phel.core/bar'],
        ]);

        self::assertStringContainsString(
            ':only-tests ["phel.core/foo" "phel.core/bar"]',
            $options->asPhelHashMap(),
        );
    }

    public function test_only_tests_drops_empty_entries(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::ONLY_TESTS => ['', 'phel.core/foo', ''],
        ]);

        self::assertStringContainsString(
            ':only-tests ["phel.core/foo"]',
            $options->asPhelHashMap(),
        );
    }

    public function test_last_failed_file_emits_string(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::LAST_FAILED_FILE => '.phel/last-failed.txt',
        ]);

        self::assertStringContainsString(
            ':last-failed-file ".phel/last-failed.txt"',
            $options->asPhelHashMap(),
        );
    }

    public function test_last_failed_file_empty_string_is_dropped(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::LAST_FAILED_FILE => '',
        ]);

        self::assertStringNotContainsString(':last-failed-file', $options->asPhelHashMap());
    }

    public function test_slowest_emits_int_when_positive(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SLOWEST => 5,
        ]);

        self::assertStringContainsString(':slowest 5', $options->asPhelHashMap());
    }

    public function test_slowest_zero_is_omitted(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SLOWEST => 0,
        ]);

        self::assertStringNotContainsString(':slowest', $options->asPhelHashMap());
    }

    public function test_slowest_negative_is_clamped_to_zero(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SLOWEST => -3,
        ]);

        self::assertStringNotContainsString(':slowest', $options->asPhelHashMap());
    }

    public function test_slowest_string_is_coerced_to_int(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SLOWEST => '7',
        ]);

        self::assertStringContainsString(':slowest 7', $options->asPhelHashMap());
    }

    public function test_repeat_emits_when_greater_than_one(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::REPEAT => 3,
        ]);

        self::assertStringContainsString(':repeat 3', $options->asPhelHashMap());
    }

    public function test_repeat_default_is_omitted(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertStringNotContainsString(':repeat', $options->asPhelHashMap());
    }

    public function test_repeat_zero_or_negative_falls_back_to_one(): void
    {
        $zero = TestCommandOptions::fromArray([TestCommandOptions::REPEAT => 0]);
        $negative = TestCommandOptions::fromArray([TestCommandOptions::REPEAT => -5]);

        self::assertStringNotContainsString(':repeat', $zero->asPhelHashMap());
        self::assertStringNotContainsString(':repeat', $negative->asPhelHashMap());
    }

    public function test_seed_emits_when_set(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SEED => 42,
        ]);

        self::assertStringContainsString(':seed 42', $options->asPhelHashMap());
    }

    public function test_seed_default_is_omitted(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertStringNotContainsString(':seed', $options->asPhelHashMap());
    }

    public function test_seed_non_int_is_dropped(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::SEED => 'not-a-number',
        ]);

        self::assertStringNotContainsString(':seed', $options->asPhelHashMap());
    }

    public function test_random_order_emits_keyword(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::RANDOM_ORDER => true,
        ]);

        self::assertStringContainsString(':random-order true', $options->asPhelHashMap());
    }

    public function test_random_order_default_is_omitted(): void
    {
        $options = TestCommandOptions::fromArray([]);

        self::assertStringNotContainsString(':random-order', $options->asPhelHashMap());
    }

    public function test_repeat_seed_random_order_combined(): void
    {
        $options = TestCommandOptions::fromArray([
            TestCommandOptions::REPEAT => 5,
            TestCommandOptions::SEED => 1234,
            TestCommandOptions::RANDOM_ORDER => true,
        ]);

        $printed = $options->asPhelHashMap();

        self::assertStringContainsString(':repeat 5', $printed);
        self::assertStringContainsString(':seed 1234', $printed);
        self::assertStringContainsString(':random-order true', $printed);
    }

    public function test_selector_order_in_output_is_stable_across_inputs(): void
    {
        // Regardless of input order, the output always emits selector keys
        // in the documented order: include, exclude, ns-patterns, filters.
        $asKeys = static fn(array $keys): array => array_fill_keys($keys, ['a']);

        $first = TestCommandOptions::fromArray(
            $asKeys([
                TestCommandOptions::FILTERS,
                TestCommandOptions::NS_PATTERNS,
                TestCommandOptions::EXCLUDE,
                TestCommandOptions::INCLUDE,
            ]),
        );
        $second = TestCommandOptions::fromArray(
            $asKeys([
                TestCommandOptions::INCLUDE,
                TestCommandOptions::EXCLUDE,
                TestCommandOptions::NS_PATTERNS,
                TestCommandOptions::FILTERS,
            ]),
        );

        self::assertSame($first->asPhelHashMap(), $second->asPhelHashMap());
    }
}
