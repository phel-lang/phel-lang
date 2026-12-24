<?php

declare(strict_types=1);

namespace Phel\Run\Application\Test;

use Phel\Shared\ScalarCoercion;

use function htmlspecialchars;
use function is_array;
use function is_string;
use function mb_scrub;
use function preg_replace;
use function sprintf;
use function str_replace;
use function trim;

use const ENT_QUOTES;
use const ENT_XML1;

/**
 * Decoded worker-to-parent result frame. Plain value object so the
 * orchestrator's dispatch loop can hand around a typed record instead
 * of raw `array<string, mixed>` dictionaries.
 *
 * @internal
 */
final readonly class WorkerResult
{
    /**
     * @param list<string> $failedTests
     */
    public function __construct(
        public int $index,
        public string $ns,
        public bool $ok,
        public string $output,
        public array $failedTests,
        public Counts $counts,
        public WorkerOutcome $outcome = WorkerOutcome::Verdict,
        public bool $focused = false,
        public string $junitXml = '',
        public float $seconds = 0.0,
        public SlowestTests $slowestTests = new SlowestTests(),
    ) {}

    /**
     * @param array<string, mixed> $frame
     */
    public static function fromFrame(array $frame): self
    {
        $rawCounts = $frame[FrameKey::COUNTS] ?? [];
        if (!is_array($rawCounts)) {
            $rawCounts = [];
        }

        $ns = ScalarCoercion::toString($frame[FrameKey::NS] ?? null);
        $outcome = WorkerOutcome::fromFrameValue($frame[FrameKey::OUTCOME] ?? null);
        $junitXml = ScalarCoercion::toString($frame[FrameKey::JUNIT_XML] ?? null);
        if ($junitXml === '' && ($outcome === WorkerOutcome::CompileError || $outcome === WorkerOutcome::WorkerError)) {
            $message = trim(str_replace(['<error>', '</error>'], '', ScalarCoercion::toString($frame[FrameKey::OUTPUT] ?? null)));
            $junitXml = self::errorJunitXml($ns, '', 0, $message, $outcome === WorkerOutcome::CompileError ? 'CompileError' : 'WorkerError', ScalarCoercion::toString($frame[FrameKey::FILE] ?? null));
        }

        /** @var array<string, mixed> $rawCounts */
        return new self(
            ScalarCoercion::toInt($frame[FrameKey::INDEX] ?? null, -1),
            $ns,
            (bool) ($frame[FrameKey::OK] ?? false),
            ScalarCoercion::toString($frame[FrameKey::OUTPUT] ?? null),
            self::extractStringList($frame[FrameKey::FAILED_TESTS] ?? null),
            Counts::fromArray($rawCounts),
            $outcome,
            (bool) ($frame[FrameKey::FOCUSED] ?? false),
            $junitXml,
            ScalarCoercion::toFloat($frame[FrameKey::SECONDS] ?? null),
            SlowestTests::fromFrameValue($frame[FrameKey::SLOWEST_TESTS] ?? null),
        );
    }

    /**
     * Synthetic result for a worker that died before responding. Output
     * carries how it ended and what it left on its pipes.
     */
    public static function fromCrash(int $index, string $ns, string $report, string $exitStatus = ''): self
    {
        return new self(
            $index,
            $ns,
            false,
            sprintf("Worker died while running %s%s.\n%s", $ns, $exitStatus === '' ? '' : ' (' . $exitStatus . ')', $report),
            [],
            new Counts(error: 1, total: 1),
            WorkerOutcome::WorkerDied,
            junitXml: self::errorJunitXml($ns, '', 0, 'The worker died' . ($exitStatus === '' ? '' : ' (' . $exitStatus . ')'), 'WorkerDied'),
        );
    }

    /**
     * Synthetic result for a namespace the parent stopped at `--timeout`.
     * Carries its own JUnit document, since the worker never wrote one.
     */
    public static function fromTimeout(int $index, string $ns, int $seconds, string $lastTest): self
    {
        $message = sprintf(
            'Timed out after %ds running %s%s.',
            $seconds,
            $ns,
            $lastTest === '' ? '' : sprintf(' (last test started: %s)', $lastTest),
        );

        return new self(
            $index,
            $ns,
            false,
            '<error>' . $message . "</error>\n",
            $lastTest === '' ? [] : [$ns . '/' . $lastTest],
            new Counts(error: 1, total: 1),
            WorkerOutcome::TimedOut,
            junitXml: self::errorJunitXml($ns, $lastTest, $seconds, $message, 'Timeout'),
            seconds: (float) $seconds,
        );
    }

    /**
     * Whether re-running this namespace on a fresh worker can change the
     * answer. Only a worker-level fault qualifies; a compile error and a
     * failing test are verdicts about the source.
     */
    public function isRetryable(): bool
    {
        return $this->outcome->isRetryable();
    }

    private static function errorJunitXml(string $ns, string $lastTest, int $seconds, string $message, string $type, string $file = ''): string
    {
        // XML has no form for most control characters, such as the ESC of coloured text.
        $attr = static fn(string $value): string => htmlspecialchars(
            (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", mb_scrub($value, 'UTF-8')),
            ENT_QUOTES | ENT_XML1,
        );
        $time = (string) $seconds;

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<testsuites tests="1" failures="0" errors="1" skipped="0" time="' . $time . '">'
            . '<testsuite name="' . $attr($ns) . '" tests="1" failures="0" errors="1" skipped="0" time="' . $time . '">'
            . '<testcase name="' . $attr($lastTest === '' ? $ns : $lastTest) . '" classname="' . $attr($ns) . '" file="' . $attr($file) . '" line="' . ($file === '' ? '0' : '1') . '">'
            . '<error message="' . $attr($message) . '" type="' . $type . '"></error>'
            . '</testcase></testsuite></testsuites>';
    }

    /**
     * @return list<string>
     */
    private static function extractStringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }
}
