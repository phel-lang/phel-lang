<?php

declare(strict_types=1);

namespace Phel\Mcp\Application\Tool;

use function array_slice;
use function count;
use function html_entity_decode;
use function max;
use function preg_match;
use function preg_match_all;

use const ENT_QUOTES;
use const ENT_XML1;
use const PREG_SET_ORDER;

/**
 * Reads the JUnit XML document `phel.test`'s `junit-xml` reporter writes.
 * It parses the reporter's own fixed output with patterns, so no XML
 * extension becomes a requirement.
 *
 * @internal
 */
final class JunitSummary
{
    private const string ROOT_PATTERN = '/<testsuites\b([^>]*)>/';

    private const string SUITE_PATTERN = '/<testsuite\b([^>]*?)(?:\/>|>(.*?)<\/testsuite>)/s';

    private const string CASE_PATTERN = '/<testcase\b([^>]*?)(?:\/>|>(.*?)<\/testcase>)/s';

    private const string PROBLEM_PATTERN = '/<(failure|error)\b([^>]*?)(?:\/>|>(.*?)<\/\1>)/s';

    private const string ATTRIBUTE_PATTERN = '/([\w:-]+)="([^"]*)"/';

    /** Failures listed in full; the rest only count in `failedOmitted`. */
    private const int MAX_FAILED = 50;

    private const int DETAILS_BYTES = 4_096;

    /**
     * @return array{counts: array{tests: int, failures: int, errors: int, skipped: int}, failed: list<array<string, int|string|null>>, failedOmitted: int}|null
     *                                                                                                                                                           null when the document is not a JUnit report
     */
    public function summarize(string $xml): ?array
    {
        if (preg_match(self::ROOT_PATTERN, $xml, $root) !== 1) {
            return null;
        }

        $totals = $this->attributes($root[1]);
        $failed = [];
        preg_match_all(self::SUITE_PATTERN, $xml, $suites, PREG_SET_ORDER);
        foreach ($suites as $suite) {
            $namespace = $this->attributes($suite[1])['name'] ?? '';
            preg_match_all(self::CASE_PATTERN, $suite[2] ?? '', $cases, PREG_SET_ORDER);
            foreach ($cases as $case) {
                $failed = [...$failed, ...$this->problems($namespace, $this->attributes($case[1]), $case[2] ?? '')];
            }
        }

        return [
            'counts' => [
                'tests' => (int) ($totals['tests'] ?? 0),
                'failures' => (int) ($totals['failures'] ?? 0),
                'errors' => (int) ($totals['errors'] ?? 0),
                'skipped' => (int) ($totals['skipped'] ?? 0),
            ],
            'failed' => array_slice($failed, 0, self::MAX_FAILED),
            'failedOmitted' => max(0, count($failed) - self::MAX_FAILED),
        ];
    }

    /**
     * @param array<string, string> $case
     *
     * @return list<array<string, int|string|null>>
     */
    private function problems(string $namespace, array $case, string $body): array
    {
        preg_match_all(self::PROBLEM_PATTERN, $body, $matches, PREG_SET_ORDER);
        $problems = [];
        foreach ($matches as $match) {
            $attributes = $this->attributes($match[2]);
            $problems[] = [
                'namespace' => $namespace,
                'test' => $case['name'] ?? '',
                'file' => $case['file'] ?? null,
                'line' => isset($case['line']) ? (int) $case['line'] : null,
                'kind' => $match[1],
                'type' => $attributes['type'] ?? '',
                'message' => $attributes['message'] ?? '',
                'details' => TextLimit::tail($this->decode($match[3] ?? ''), self::DETAILS_BYTES),
            ];
        }

        return $problems;
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $source): array
    {
        preg_match_all(self::ATTRIBUTE_PATTERN, $source, $matches, PREG_SET_ORDER);
        $attributes = [];
        foreach ($matches as $match) {
            $attributes[$match[1]] = $this->decode($match[2]);
        }

        return $attributes;
    }

    private function decode(string $text): string
    {
        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
