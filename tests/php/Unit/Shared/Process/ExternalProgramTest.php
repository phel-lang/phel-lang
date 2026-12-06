<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Process;

use Phel\Shared\Process\ExternalProgram;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function chmod;
use function file_put_contents;
use function getenv;
use function mkdir;
use function putenv;
use function realpath;
use function sys_get_temp_dir;
use function uniqid;

final class ExternalProgramTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    private string|false $originalPath;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phel-external-program-' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->originalPath = getenv('PATH');
    }

    protected function tearDown(): void
    {
        putenv($this->originalPath === false ? 'PATH' : 'PATH=' . $this->originalPath);
        $this->removeDir($this->dir);
    }

    public function test_run_returns_the_exit_status_and_stdout_lines(): void
    {
        $result = ExternalProgram::run([PHP_BINARY, '-r', 'echo "first  \n\nsecond\n"; exit(3);']);

        self::assertSame([3, ['first', '', 'second']], $result);
    }

    public function test_run_discards_stderr(): void
    {
        $result = ExternalProgram::run([PHP_BINARY, '-r', 'fwrite(STDERR, "noise"); echo "out";']);

        self::assertSame([0, ['out']], $result);
    }

    public function test_run_passes_arguments_without_a_shell(): void
    {
        $argument = 'a b "c" $HOME %PATH% & | > 2>/dev/null';

        $result = ExternalProgram::run([PHP_BINARY, '-r', 'echo $argv[1];', $argument]);

        self::assertSame([0, [$argument]], $result);
    }

    public function test_run_starts_in_the_given_directory(): void
    {
        $result = ExternalProgram::run([PHP_BINARY, '-r', 'echo getcwd();'], $this->dir);

        self::assertNotNull($result);
        self::assertSame(realpath($this->dir), realpath($result[1][0]));
    }

    public function test_run_returns_null_for_a_missing_program(): void
    {
        self::assertNull(ExternalProgram::run(['definitely-not-a-real-binary-xyz']));
    }

    public function test_is_on_path_finds_an_executable_in_a_path_directory(): void
    {
        $this->usePathWithStub('phel-probe-stub');

        self::assertTrue(ExternalProgram::isOnPath('phel-probe-stub'));
    }

    public function test_is_on_path_is_false_for_a_missing_binary(): void
    {
        $this->usePathWithStub('phel-probe-stub');

        self::assertFalse(ExternalProgram::isOnPath('definitely-not-a-real-binary-xyz'));
        self::assertFalse(ExternalProgram::isOnPath(''));
    }

    public function test_is_on_path_is_false_without_path(): void
    {
        putenv('PATH=');

        self::assertFalse(ExternalProgram::isOnPath('phel-probe-stub'));
    }

    public function test_is_on_path_checks_a_path_with_a_directory_directly(): void
    {
        $stub = $this->usePathWithStub('phel-probe-stub');

        self::assertTrue(ExternalProgram::isOnPath($stub));
        self::assertFalse(ExternalProgram::isOnPath($this->dir . '/missing'));
    }

    public function test_is_on_path_skips_a_file_that_is_not_executable(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows decides executability from the file extension, not a mode bit');
        }

        file_put_contents($this->dir . '/plain-file', '');
        chmod($this->dir . '/plain-file', 0644);
        putenv('PATH=' . $this->dir);

        self::assertFalse(ExternalProgram::isOnPath('plain-file'));
    }

    /**
     * @return string the stub's full path
     */
    private function usePathWithStub(string $name): string
    {
        $windows = PHP_OS_FAMILY === 'Windows';
        $stub = $this->dir . '/' . $name . ($windows ? '.bat' : '');
        file_put_contents($stub, $windows ? "@exit /b 0\r\n" : "#!/bin/sh\nexit 0\n");
        chmod($stub, 0755);
        putenv('PATH=' . $this->dir);

        return $stub;
    }
}
