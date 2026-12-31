<?php

declare(strict_types=1);

namespace PhelTest\Integration\Balance;

use Phel;
use Phel\Balance\Infrastructure\Command\BalanceCommand;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Lang\Symbol;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function chmod;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_readable;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class BalanceCommandTest extends TestCase
{
    private string $workDir = '';

    protected function tearDown(): void
    {
        if ($this->workDir === '') {
            return;
        }

        foreach (glob($this->workDir . '/*.{phel,cljc}', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->workDir . '/locked')) {
            chmod($this->workDir . '/locked', 0o755);
            rmdir($this->workDir . '/locked');
        }

        @rmdir($this->workDir);
        $this->workDir = '';
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_exits_zero_on_a_balanced_file(): void
    {
        $this->bootstrap();
        $path = $this->writeFile('ok.phel', "(defn f [x] (str x))\n");

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path]]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('all balanced', $tester->getDisplay());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_reports_an_imbalance_without_writing_when_fix_is_absent(): void
    {
        $this->bootstrap();
        $source = "(defn f [x]\n  (str x\n";
        $path = $this->writeFile('broken.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path]]);

        self::assertSame(1, $exit);
        self::assertStringContainsString("broken.phel:1:1: unclosed '(', needs ')'", $tester->getDisplay());
        self::assertStringContainsString("broken.phel:2:3: unclosed '(', needs ')'", $tester->getDisplay());
        self::assertStringContainsString('--fix', $tester->getDisplay());
        self::assertSame($source, file_get_contents($path), 'detection must not rewrite the file');
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_repairs_and_exits_zero_with_fix(): void
    {
        $this->bootstrap();
        $path = $this->writeFile('fixme.phel', "(defn f [x]\n  (str x\n");

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(0, $exit, 'a run that repaired everything must not fail an agent hook');
        self::assertSame("(defn f [x]\n  (str x))\n", file_get_contents($path));
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_refuses_to_repair_metadata_without_a_target(): void
    {
        $this->bootstrap();
        $source = '(list ^:foo';
        $path = $this->writeFile('dangling-meta.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(1, $exit);
        self::assertSame($source, file_get_contents($path));
    }

    /**
     * The lexer reads the `)` the author meant as string content as a real
     * closer, so the imbalance is a phantom and appending to it writes a
     * differently broken file.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_refuses_to_repair_an_unterminated_string(): void
    {
        $this->bootstrap();
        $source = "(println \"hi) (there\n";
        $path = $this->writeFile('unterminated.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('unterminated string literal', $tester->getDisplay());
        self::assertSame($source, file_get_contents($path));
    }

    /**
     * Appending at the end of this file compiles, with `g` becoming a closure
     * inside `f` instead of a top-level definition. Reporting that as a repair
     * would hand back a program that means something else.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_refuses_to_repair_when_a_new_top_level_form_follows_the_unclosed_level(): void
    {
        $this->bootstrap();
        $source = "(ns midfile)\n\n(defn f [x]\n  (+ x 1)\n\n(defn g [y]\n  (+ y 2))\n\n(println (g 10))\n";
        $path = $this->writeFile('midfile.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('belongs before line 6', $tester->getDisplay());
        self::assertSame($source, file_get_contents($path));
    }

    /**
     * `#_` reads the form after it, so an appended `)` becomes that form and the
     * file stops parsing even though the delimiters count out.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_refuses_to_repair_a_file_ending_in_a_reader_prefix(): void
    {
        $this->bootstrap();
        $source = "(defn f [x]\n  (+ x 1)\n#_";
        $path = $this->writeFile('prefix.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('still reads a following form', $tester->getDisplay());
        self::assertSame($source, file_get_contents($path));
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_refuses_to_repair_a_mismatched_closer(): void
    {
        $this->bootstrap();
        $source = "(defn bad [x]\n  (foo]\n";
        $path = $this->writeFile('mismatch.phel', $source);

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path], '--fix' => true]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Cannot repair automatically', $tester->getDisplay());
        self::assertSame($source, file_get_contents($path));
    }

    /**
     * The delimiters here only look unbalanced to a byte counter: `\(` is a
     * character literal, and the other two live inside a string and a comment.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_does_not_count_delimiters_in_char_literals_strings_or_comments(): void
    {
        $this->bootstrap();
        $path = $this->writeFile('literals.phel', "(str \\( \\) \"a ( b\") ; ( trailing\n");

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$path]]);

        self::assertSame(0, $exit, $tester->getDisplay());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_reads_the_cljc_files_of_a_directory(): void
    {
        $this->bootstrap();
        $this->writeFile('broken.cljc', "(ns app.broken\n");

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [$this->workDir]]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('broken.cljc:1:1', $tester->getDisplay());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_a_directory_below_that_cannot_be_read_is_an_invocation_error(): void
    {
        $this->bootstrap();
        $this->writeFile('ok.phel', "(def x 1)\n");
        mkdir($this->workDir . '/locked');
        chmod($this->workDir . '/locked', 0o000);
        if (is_readable($this->workDir . '/locked')) {
            self::markTestSkipped('This user can read every directory.');
        }

        $exit = new CommandTester(new BalanceCommand())->execute(['paths' => [$this->workDir]]);

        self::assertSame(2, $exit);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function test_it_fails_with_invocation_error_when_no_readable_paths(): void
    {
        $this->bootstrap();

        $tester = new CommandTester(new BalanceCommand());
        $exit = $tester->execute(['paths' => [sys_get_temp_dir() . '/phel-balance-does-not-exist']]);

        self::assertSame(BalanceCommand::INVALID, $exit);
    }

    private function writeFile(string $name, string $contents): string
    {
        if ($this->workDir === '') {
            $this->workDir = sys_get_temp_dir() . '/phel-balance-' . uniqid();
            if (!is_dir($this->workDir)) {
                mkdir($this->workDir, 0o777, true);
            }
        }

        $path = $this->workDir . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function bootstrap(): void
    {
        Phel::bootstrap(__DIR__);
        Phel::clear();
        Symbol::resetGen();
        GlobalEnvironmentSingleton::initializeNew();
    }
}
