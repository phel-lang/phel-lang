<?php

declare(strict_types=1);

namespace Phel\Shared\Process;

use InvalidArgumentException;
use Phel\Shared\EnvVar;

use function file_exists;
use function file_get_contents;
use function getenv;
use function is_string;
use function max;
use function min;
use function preg_match_all;
use function trim;

/**
 * Cross-platform detector for "how many worker subprocesses should we spawn?",
 * used by `phel test --parallel` and `phel mutate --parallel`.
 *
 * Fallback chain:
 *   1. Env var PHEL_TEST_WORKERS (a positive integer; anything else throws)
 *   2. Env var NUMBER_OF_PROCESSORS (Windows only, which has no probe below)
 *   3. `nproc` on PATH
 *   4. `sysctl -n hw.ncpu` (macOS/BSD)
 *   5. /proc/cpuinfo line count (Linux without nproc)
 *   6. Hardcoded fallback of 4
 *
 * `detect()` clamps to {@see DEFAULT_CAP} so default `--parallel=auto`
 * runs stay friendly to laptops and shared CI runners. `detectMax()`
 * skips the cap for `--parallel=max` (power-user opt-in: use every
 * core the kernel reports).
 *
 * An explicit `PHEL_TEST_WORKERS` env var always overrides both paths
 * and ignores the cap.
 */
final class CpuCountDetector
{
    public const int DEFAULT_CAP = 8;

    private const string WORKERS_ENV = 'PHEL_TEST_WORKERS';

    /**
     * @internal
     *
     * @throws InvalidArgumentException when the variable is not a whole number of at least 1
     */
    public static function fromEnv(): ?int
    {
        return EnvVar::integer(self::WORKERS_ENV, 1);
    }

    public function detect(): int
    {
        return self::fromEnv()
            ?? max(1, min($this->detectFromSystem(), self::DEFAULT_CAP));
    }

    public function detectMax(): int
    {
        return self::fromEnv() ?? max(1, $this->detectFromSystem());
    }

    private function detectFromSystem(): int
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $processors = $this->parseInt(getenv('NUMBER_OF_PROCESSORS'));

            return $processors !== null && $processors > 0 ? $processors : 4;
        }

        $nproc = $this->parseInt($this->firstLineOf(['nproc']));
        if ($nproc !== null && $nproc > 0) {
            return $nproc;
        }

        $sysctl = $this->parseInt($this->firstLineOf(['sysctl', '-n', 'hw.ncpu']));
        if ($sysctl !== null && $sysctl > 0) {
            return $sysctl;
        }

        $cpuinfo = $this->readCpuinfo();
        if ($cpuinfo > 0) {
            return $cpuinfo;
        }

        return 4;
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function firstLineOf(array $command): ?string
    {
        $result = ExternalProgram::run($command);

        return $result[1][0] ?? null;
    }

    private function readCpuinfo(): int
    {
        if (!file_exists('/proc/cpuinfo')) {
            return 0;
        }

        $contents = @file_get_contents('/proc/cpuinfo');
        if (!is_string($contents)) {
            return 0;
        }

        $count = preg_match_all('/^processor\s*:/m', $contents);

        return $count === false ? 0 : $count;
    }

    private function parseInt(string|false|null $raw): ?int
    {
        if (!is_string($raw)) {
            return null;
        }

        $raw = trim($raw);
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        return (int) $raw;
    }
}
