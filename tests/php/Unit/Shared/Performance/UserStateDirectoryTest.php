<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Performance;

use Phel\Shared\Performance\UserStateDirectory;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function fileperms;
use function getenv;
use function mkdir;
use function putenv;
use function random_bytes;
use function realpath;
use function sys_get_temp_dir;
use function touch;

use const PHP_OS_FAMILY;

final class UserStateDirectoryTest extends TestCase
{
    use RemoveDirTrait;

    private const array VARIABLES = ['PHEL_DIR', 'XDG_CACHE_HOME', 'HOME', 'LOCALAPPDATA'];

    /** @var array<string, false|string> */
    private array $environment = [];

    private string $root;

    private string $work;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/phel-user-state-' . bin2hex(random_bytes(6));
        $this->work = $this->root . '/work';
        mkdir($this->work, 0755, true);
        foreach (self::VARIABLES as $variable) {
            $this->environment[$variable] = getenv($variable);
            putenv($variable);
        }

        putenv('HOME=' . $this->root . '/home');
        putenv('LOCALAPPDATA=' . $this->root . '/home');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $variable => $value) {
            putenv($value === false ? $variable : $variable . '=' . $value);
        }

        $this->removeDir($this->root);
    }

    public function test_eval_outside_a_project_uses_the_cache_directory_of_the_user(): void
    {
        $expected = $this->root . '/home' . match (PHP_OS_FAMILY) {
            'Windows' => '',
            'Darwin' => '/Library/Caches',
            default => '/.cache',
        } . '/phel';

        self::assertSame($expected, $this->resolve('eval', '(+ 1 2)'));
        self::assertDirectoryExists($expected);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o700, fileperms($expected) & 0o777);
        }
    }

    public function test_the_xdg_variable_names_the_cache_directory(): void
    {
        putenv('XDG_CACHE_HOME=' . $this->root . '/xdg/');

        self::assertSame($this->root . '/xdg/phel', $this->resolve('--no-ansi', 'e', '1'));
    }

    public function test_a_script_started_by_its_path_counts(): void
    {
        self::assertNotNull($this->resolve(__FILE__, 'eval'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function otherCommands(): iterable
    {
        yield 'run' => [['run', __FILE__]];
        yield 'test' => [['test']];
        yield 'an argument named eval' => [['run', 'eval']];
        yield 'no command' => [[]];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('otherCommands')]
    public function test_other_commands_keep_the_project_directory(array $arguments): void
    {
        self::assertNull($this->resolve(...$arguments));
    }

    public function test_a_project_keeps_its_own_directory(): void
    {
        touch($this->work . '/phel-config.php');

        self::assertNull($this->resolve('eval', '1'));
    }

    public function test_an_existing_state_directory_stays_in_use(): void
    {
        mkdir($this->work . '/.phel');

        self::assertNull($this->resolve('eval', '1'));
    }

    public function test_phel_dir_wins(): void
    {
        putenv('PHEL_DIR=' . $this->root . '/chosen');

        self::assertNull($this->resolve('eval', '1'));
    }

    public function test_without_a_usable_home_the_working_directory_is_used(): void
    {
        putenv('HOME');
        putenv('LOCALAPPDATA');
        self::assertNull($this->resolve('eval', '1'));

        touch($this->root . '/file');
        putenv('XDG_CACHE_HOME=' . $this->root . '/file');
        self::assertNull($this->resolve('eval', '1'));
    }

    private function resolve(string ...$arguments): ?string
    {
        return UserStateDirectory::forInvocation(['phel', ...$arguments], $this->work);
    }
}
