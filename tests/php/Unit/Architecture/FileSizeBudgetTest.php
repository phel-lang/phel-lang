<?php

declare(strict_types=1);

namespace PhelTest\Unit\Architecture;

use Phel\Shared\Process\ExternalProgram;
use PHPUnit\Framework\TestCase;

use function array_key_exists;
use function count;
use function dirname;
use function file_get_contents;
use function implode;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function substr_count;

/**
 * A file that keeps growing ends up holding several responsibilities, and
 * every edit to it has to load all of them. This holds a line budget per
 * tracked PHP file.
 *
 * The files over the budget when it was introduced are listed with their size
 * then. A listed file may shrink but not grow, its listed size follows it down,
 * and no other file may pass the budget. Lines are a proxy: when a file hits the limit, split it by
 * responsibility, never by moving code to satisfy the number. An entry whose
 * split would hurt stays listed, with that reason.
 */
final class FileSizeBudgetTest extends TestCase
{
    private const int SOURCE_BUDGET = 600;

    private const int TEST_BUDGET = 1000;

    /**
     * Path => [lines when listed, why it is over the budget]. Lower the number
     * when a file shrinks, and drop the entry once it fits.
     *
     * @var array<string, array{int, string}>
     */
    private const array OVER_BUDGET = [
        'src/php/Lang/Collections/LazySeq/LazySeq.php' => [1111, 'hot path: the release fast path stays inline (Lang module rule) and so do the generator thunks (measured, see the comment in fromGenerator); #4160 shares the release queue and stops there'],
        'src/php/Api/Application/PhpInteropReflector.php' => [941, 'predates the budget; split tracked in #4161'],
        'src/php/Config/PhelConfig.php' => [777, 'kept: one frozen public value object, where each of 23 options costs a constant, a getter, a documented wither and a wire key; a split only adds public traits'],
        'src/php/Compiler/Domain/Analyzer/Environment/GlobalEnvironment.php' => [774, 'predates the budget; split tracked in #4162'],
        'src/php/Compiler/Domain/Analyzer/TypeAnalyzer/SpecialForm/BindingTypeInferrer.php' => [766, 'predates the budget; split tracked in #4163'],
        'src/php/Compiler/Domain/Analyzer/TypeAnalyzer/Simplification/CallInliner.php' => [728, 'predates the budget (#4153)'],
        'src/php/Run/Infrastructure/Command/TestCommand.php' => [718, 'predates the budget; split tracked in #4164'],
        'src/php/Compiler/Domain/Analyzer/TypeAnalyzer/SpecialForm/NsSymbol.php' => [700, 'predates the budget (#4153)'],
        'src/php/Run/Domain/Agent/TomlMcpConfigEditor.php' => [663, 'predates the budget (#4153)'],
        'src/php/Compiler/Domain/Analyzer/TypeAnalyzer/SpecialForm/InvokeSymbol.php' => [631, 'predates the budget (#4153)'],
        'src/php/Lang/NumericOperations.php' => [609, 'predates the budget (#4153)'],
        'tests/php/Unit/Compiler/Analyzer/SpecialForm/NsSymbolTest.php' => [1747, 'predates the budget; split tracked in #4165'],
        'tests/php/Integration/Compiler/Reader/ReaderTest.php' => [1630, 'predates the budget; split tracked in #4166'],
        'tests/php/Unit/Compiler/Parser/ExpressionParser/AtomParserTest.php' => [1274, 'predates the budget; split tracked in #4167'],
        'tests/php/Benchmark/Phel/CoreSeqBench.php' => [1143, 'predates the budget (#4153)'],
        'tests/php/Unit/Compiler/Lexer/LexerTest.php' => [1051, 'predates the budget; split tracked in #4168'],
        'tests/php/Integration/Nrepl/NreplServerTest.php' => [1039, 'predates the budget (#4153)'],
        'tests/php/Unit/Lang/Collections/LazySeq/LazySeqReleaseTest.php' => [1037, 'predates the budget (#4153)'],
        'tests/php/Unit/Build/Application/FileEvaluatorTest.php' => [1019, 'predates the budget (#4153)'],
    ];

    public function test_no_file_passes_its_budget_unlisted(): void
    {
        $over = [];
        foreach ($this->trackedPhpFiles() as $path => $lines) {
            if ($lines > $this->budgetFor($path) && !array_key_exists($path, self::OVER_BUDGET)) {
                $over[] = sprintf('%s: %d lines, budget %d', $path, $lines, $this->budgetFor($path));
            }
        }

        self::assertSame(
            [],
            $over,
            sprintf(
                "%d file(s) passed the line budget (%d for src/php, %d for tests/php).\n"
                . "Split the file by responsibility. Do not add it to OVER_BUDGET in %s\n"
                . "unless a split would hurt, and then say why there:\n  %s",
                count($over),
                self::SOURCE_BUDGET,
                self::TEST_BUDGET,
                self::class,
                implode("\n  ", $over),
            ),
        );
    }

    /**
     * Exact, in both directions: a size left too high after a file shrank
     * would let it grow back unnoticed.
     */
    public function test_a_listed_file_keeps_its_listed_size(): void
    {
        $files = $this->trackedPhpFiles();
        $grown = [];
        $shrunk = [];
        foreach (self::OVER_BUDGET as $path => [$listed]) {
            $lines = $files[$path] ?? $listed;
            if ($lines > $listed) {
                $grown[] = sprintf('%s: %d lines, listed at %d', $path, $lines, $listed);
            } elseif ($lines < $listed && $lines > self::budgetFor($path)) {
                $shrunk[] = sprintf('%s: lower the entry from %d to %d', $path, $listed, $lines);
            }
        }

        self::assertSame(
            [],
            $grown,
            "A file over the line budget grew. Move the new code to its own class, or\n"
            . "shrink the file elsewhere in the same change:\n  " . implode("\n  ", $grown),
        );
        self::assertSame(
            [],
            $shrunk,
            "A file over the line budget shrank. Record it in OVER_BUDGET so it cannot grow back:\n  " . implode("\n  ", $shrunk),
        );
    }

    /**
     * A list that is never tightened stops meaning anything: an entry for a
     * file that now fits, or that is gone, would let it grow back unnoticed.
     */
    public function test_the_list_holds_only_files_still_over_the_budget(): void
    {
        $files = $this->trackedPhpFiles();
        $stale = [];
        foreach (self::OVER_BUDGET as $path => [$listed, $reason]) {
            self::assertNotSame('', $reason, $path . ' needs a reason');
            self::assertGreaterThan($this->budgetFor($path), $listed, $path . ' is listed at a size within the budget');

            if (!array_key_exists($path, $files)) {
                $stale[] = $path . ': no longer exists';
            } elseif ($files[$path] <= $this->budgetFor($path)) {
                $stale[] = sprintf('%s: now %d lines, within the budget of %d', $path, $files[$path], $this->budgetFor($path));
            }
        }

        self::assertSame([], $stale, "Remove these entries from OVER_BUDGET:\n  " . implode("\n  ", $stale));
    }

    private function budgetFor(string $path): int
    {
        return str_starts_with($path, 'src/') ? self::SOURCE_BUDGET : self::TEST_BUDGET;
    }

    /**
     * Tracked files only: a checkout also holds compiled caches and generated
     * PHP under ignored paths, which are nobody's to split. A new file counts
     * once it is staged.
     *
     * @return array<string, int> repository-relative path => line count
     */
    private function trackedPhpFiles(): array
    {
        $root = dirname(__DIR__, 4);
        $result = ExternalProgram::run(['git', '-C', $root, 'ls-files', '--', 'src/php', 'tests/php']);
        if ($result === null || $result[0] !== 0 || $result[1] === []) {
            self::markTestSkipped('The file size budget needs a git checkout to tell tracked files from generated ones.');
        }

        $files = [];
        foreach ($result[1] as $path) {
            if (!str_ends_with($path, '.php')) {
                continue;
            }

            $contents = @file_get_contents($root . '/' . $path);
            if ($contents !== false) {
                $files[$path] = substr_count($contents, "\n");
            }
        }

        return $files;
    }
}
