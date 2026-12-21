<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared\Performance;

use Phel\Shared\CurrentUser;
use Phel\Shared\Performance\UserStateDirectory;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function chmod;
use function clearstatcache;
use function dirname;
use function filemtime;
use function fileperms;
use function getenv;
use function hash;
use function md5;
use function mkdir;
use function putenv;
use function random_bytes;
use function realpath;
use function symlink;
use function sys_get_temp_dir;
use function time;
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

        $dir = $this->resolve('eval', '(+ 1 2)');

        self::assertNotNull($dir);
        self::assertSame($expected, dirname($dir));
        self::assertDirectoryExists($dir);
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o700, fileperms($expected) & 0o777);
            self::assertSame(0o700, fileperms($dir) & 0o777);
        }
    }

    public function test_a_directory_keeps_its_state_directory_and_shares_it_with_no_other(): void
    {
        mkdir($this->root . '/other');

        $dir = $this->resolve('eval', '1');

        self::assertSame($dir, $this->resolve(__FILE__));
        self::assertSame($dir, $this->resolve('doc', 'map'));
        self::assertSame($dir, $this->resolve('cache:clear'));
        self::assertNotSame($dir, UserStateDirectory::forInvocation(['phel', 'eval', '1'], $this->root . '/other'));
    }

    public function test_clearing_what_was_never_kept_creates_nothing(): void
    {
        self::assertNull($this->resolve('cache:clear'));
        self::assertDirectoryDoesNotExist(dirname((string) $this->resolve('eval', '1')) . '/' . hash('xxh128', $this->root));
    }

    public function test_a_new_directory_removes_the_ones_nobody_used_for_a_month(): void
    {
        putenv('XDG_CACHE_HOME=' . $this->root . '/xdg');
        $base = $this->root . '/xdg/phel';
        $old = $base . '/' . md5('old');
        $recent = $base . '/' . md5('recent');
        $foreign = $base . '/not-ours';
        foreach ([$old, $recent, $foreign] as $dir) {
            mkdir($dir . '/cache/compiled', 0o755, true);
            touch($dir . '/cache/compiled/tool.php');
        }

        touch($old, time() - 31 * 86_400);
        touch($recent, time() - 29 * 86_400);
        touch($foreign, time() - 31 * 86_400);

        $this->resolve('eval', '1');

        self::assertDirectoryDoesNotExist($old);
        self::assertFileExists($recent . '/cache/compiled/tool.php');
        self::assertFileExists($foreign . '/cache/compiled/tool.php');
    }

    public function test_removing_never_follows_a_link(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Links need a privilege on Windows.');
        }

        putenv('XDG_CACHE_HOME=' . $this->root . '/xdg');
        $target = $this->root . '/documents';
        mkdir($target);
        touch($target . '/letter.txt');
        touch($target, time() - 31 * 86_400);
        mkdir($this->root . '/xdg/phel', 0o700, true);
        symlink($target, $this->root . '/xdg/phel/' . md5('link'));

        $this->resolve('eval', '1');

        self::assertFileExists($target . '/letter.txt');
    }

    public function test_using_a_state_directory_keeps_it(): void
    {
        $dir = $this->resolve('eval', '1');
        self::assertNotNull($dir);
        touch($dir, time() - 31 * 86_400);

        $this->resolve('eval', '1');
        clearstatcache();

        self::assertGreaterThan(time() - 86_400, filemtime($dir));
    }

    public function test_a_cache_directory_of_somebody_else_is_not_used(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || CurrentUser::id() === 0) {
            self::markTestSkipped('Every directory belongs to this user.');
        }

        // Everybody can write to /tmp, so only the check of the owner stops this.
        $cacheHome = '/tmp/phel-not-ours-' . bin2hex(random_bytes(6));
        putenv('XDG_CACHE_HOME=' . $cacheHome);

        self::assertNull($this->resolve('eval', '1'));
        self::assertDirectoryDoesNotExist($cacheHome);
    }

    public function test_a_cache_directory_others_can_write_to_is_not_used(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no such mode.');
        }

        putenv('XDG_CACHE_HOME=' . $this->root . '/xdg');
        mkdir($this->root . '/xdg/phel', 0o700, true);
        chmod($this->root . '/xdg/phel', 0o777);

        self::assertNull($this->resolve('eval', '1'));
    }

    public function test_the_xdg_variable_names_the_cache_directory(): void
    {
        putenv('XDG_CACHE_HOME=' . $this->root . '/xdg/');

        self::assertSame($this->root . '/xdg/phel', dirname((string) $this->resolve('--no-ansi', 'e', '1')));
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
