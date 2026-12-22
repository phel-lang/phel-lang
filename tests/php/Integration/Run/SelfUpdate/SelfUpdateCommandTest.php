<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\SelfUpdate;

use Phel\Run\Infrastructure\Command\SelfUpdateCommand;
use Phel\Shared\CurrentUser;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function array_diff;
use function array_values;
use function bin2hex;
use function chmod;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function flock;
use function fopen;
use function is_link;
use function mkdir;
use function random_bytes;
use function realpath;
use function scandir;
use function sprintf;
use function symlink;
use function sys_get_temp_dir;
use function touch;
use function umask;

use const LOCK_EX;
use const PHP_OS_FAMILY;

final class SelfUpdateCommandTest extends TestCase
{
    use RemoveDirTrait;

    private string $dir;

    private string $phar;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/phel-self-update-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->phar = $this->dir . '/phel.phar';
        file_put_contents($this->phar, FakeReleaseSource::archive('v1.0.0'));
        chmod($this->phar, 0o754);
    }

    protected function tearDown(): void
    {
        chmod($this->dir, 0o755);
        $this->removeDir($this->dir);
    }

    public function test_it_installs_the_newest_release_of_the_same_major_version(): void
    {
        $tester = $this->selfUpdate($this->source('v1.0.0', 'v1.2.0', 'v1.10.0', 'v2.0.0'));

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v1.10.0'), file_get_contents($this->phar));
        self::assertStringContainsString('Updated Phel from v1.0.0 to v1.10.0.', $tester->getDisplay());
        self::assertStringContainsString('self-update --rollback', $tester->getDisplay());
        self::assertStringContainsString('Phel v2.0.0 is a new major version.', $tester->getDisplay());
        self::assertSame(['phel.phar', 'phel.phar.old'], $this->files());
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o754, fileperms($this->phar) & 0o777);
        }
    }

    public function test_a_new_major_version_needs_its_option(): void
    {
        $source = $this->source('v1.0.0', 'v2.0.0');

        $tester = $this->selfUpdate($source);
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Phel v1.0.0 is up to date.', $tester->getDisplay());
        self::assertStringContainsString('self-update --major', $tester->getDisplay());
        self::assertSame(0, $source->downloads);

        $this->selfUpdate($source, ['--major' => true]);
        self::assertSame(FakeReleaseSource::archive('v2.0.0'), file_get_contents($this->phar));
    }

    public function test_check_reports_and_changes_nothing(): void
    {
        $source = $this->source('v1.0.0', 'v1.1.0');

        $outdated = $this->selfUpdate($source, ['--check' => true]);
        self::assertSame(1, $outdated->getStatusCode());
        self::assertStringContainsString('Phel v1.1.0 is available, this is v1.0.0.', $outdated->getDisplay());

        $current = $this->selfUpdate($source, ['--check' => true], 'v1.1.0');
        self::assertSame(0, $current->getStatusCode());
        self::assertStringContainsString('Phel v1.1.0 is up to date.', $current->getDisplay());

        self::assertSame(0, $source->downloads);
        self::assertSame(['phel.phar'], $this->files());
    }

    public function test_rollback_restores_the_file_the_update_replaced(): void
    {
        $source = $this->source('v1.1.0');
        $this->selfUpdate($source);

        $tester = $this->selfUpdate($source, ['--rollback' => true], 'v1.1.0');

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertStringContainsString('Went back from Phel v1.1.0 to v1.0.0.', $tester->getDisplay());
        self::assertSame(FakeReleaseSource::archive('v1.0.0'), file_get_contents($this->phar));
        self::assertSame(['phel.phar'], $this->files());

        $again = $this->selfUpdate($source, ['--rollback' => true]);
        self::assertSame(1, $again->getStatusCode());
        self::assertStringContainsString('There is no earlier version to go back to', $again->getErrorOutput());
    }

    public function test_a_read_only_archive_updates_more_than_once(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows does not replace a read-only file.');
        }

        chmod($this->phar, 0o555);

        $this->selfUpdate($this->source('v1.1.0'));
        $tester = $this->selfUpdate($this->source('v1.2.0'), version: 'v1.1.0');

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v1.2.0'), file_get_contents($this->phar));
        self::assertSame(FakeReleaseSource::archive('v1.1.0'), file_get_contents($this->phar . '.old'));
        self::assertSame(0o555, fileperms($this->phar) & 0o777);
        self::assertSame(['phel.phar', 'phel.phar.old'], $this->files());
    }

    public function test_an_earlier_version_that_does_not_start_is_not_restored(): void
    {
        $broken = '<?php echo "PharException: internal corruption\n"; exit(255);';
        file_put_contents($this->phar . '.old', $broken);

        $tester = $this->selfUpdate($this->source('v1.1.0'), ['--rollback' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('phel.phar.old does not start, so nothing was changed. PharException: internal corruption', $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v1.0.0'), file_get_contents($this->phar));
        self::assertSame($broken, file_get_contents($this->phar . '.old'));
    }

    public function test_a_notice_before_the_version_is_not_taken_for_it(): void
    {
        file_put_contents($this->phar . '.old', '<?php echo "Deprecated: x in /tools/v2/prepend.php on line 3\nPhel v0.9.0\n";');

        $tester = $this->selfUpdate($this->source('v1.1.0'), ['--rollback' => true]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertSame("Went back from Phel v1.0.0 to v0.9.0.\n", $tester->getDisplay(true));
    }

    public function test_an_archive_that_cannot_be_kept_is_not_replaced(): void
    {
        mkdir($this->phar . '.old');

        $tester = $this->selfUpdate($this->source('v1.1.0'));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Cannot write ' . $this->phar . '.old', $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v1.0.0'), file_get_contents($this->phar));
        self::assertSame(['phel.phar', 'phel.phar.old'], $this->files());
    }

    public function test_an_archive_that_cannot_be_replaced_names_the_other_one(): void
    {
        $this->skipWhereDirectoryPermissionsDoNotBind();
        file_put_contents($this->phar . '.old', FakeReleaseSource::archive('v0.9.0'));
        chmod($this->dir, 0o555);

        $tester = $this->selfUpdate($this->source('v1.1.0'), ['--rollback' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            sprintf('Cannot replace %s. Phel v0.9.0 is in %s.old: move it there yourself.', $this->phar, $this->phar),
            $tester->getErrorOutput(),
        );
        self::assertSame(FakeReleaseSource::archive('v1.0.0'), file_get_contents($this->phar));
    }

    public function test_what_a_stopped_run_left_is_removed(): void
    {
        $source = $this->source('v1.1.0');
        $source->onDownload = function () use (&$whileItRuns): void {
            $whileItRuns = $this->files();
        };
        $this->selfUpdate($source);
        self::assertCount(2, (array) $whileItRuns);
        touch($this->dir . '/' . $whileItRuns[1]);
        touch($this->phar . '.new-backup');

        $this->selfUpdate($this->source('v1.2.0'), version: 'v1.1.0');

        self::assertSame(['phel.phar', 'phel.phar.new-backup', 'phel.phar.old'], $this->files());
    }

    public function test_nobody_else_can_open_the_new_file_while_it_is_written(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no such mode.');
        }

        $source = $this->source('v1.1.0');
        $source->onDownload = function () use (&$mode): void {
            $mode = (int) fileperms($this->dir . '/' . $this->files()[1]) & 0o777;
        };

        $umask = umask(0);
        try {
            $this->selfUpdate($source);
        } finally {
            umask($umask);
        }

        self::assertSame(0o600, $mode);
        self::assertSame(0o754, fileperms($this->phar) & 0o777);
    }

    public function test_an_archive_replaced_meanwhile_is_not_kept_as_the_earlier_one(): void
    {
        file_put_contents($this->phar, FakeReleaseSource::archive('v1.0.0-rc1'));
        file_put_contents($this->phar . '.old', FakeReleaseSource::archive('v0.9.0'));

        $tester = $this->selfUpdate($this->source('v1.1.0'));

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString($this->phar . ' is not Phel v1.0.0 any more, so nothing was changed.', $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v0.9.0'), file_get_contents($this->phar . '.old'));
        self::assertSame(['phel.phar', 'phel.phar.old'], $this->files());
    }

    public function test_two_updates_do_not_run_at_once(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('There is no lock on Windows.');
        }

        $other = fopen($this->phar, 'r');
        self::assertIsResource($other);
        flock($other, LOCK_EX);

        $source = $this->source('v1.1.0');
        $update = $this->selfUpdate($source);
        $rollback = $this->selfUpdate($source, ['--rollback' => true]);
        $check = $this->selfUpdate($source, ['--check' => true]);
        fclose($other);

        $this->assertRefused($update, 1, 'Another self-update of ' . $this->phar . ' is running.');
        $this->assertRefused($rollback, 1, 'Another self-update of ' . $this->phar . ' is running.');
        self::assertStringContainsString('Phel v1.1.0 is available', $check->getDisplay());
        self::assertSame(1, $source->requests, 'only --check asks GitHub while another update runs');
    }

    public function test_an_answer_without_a_usable_release_is_no_answer(): void
    {
        $this->assertRefused($this->selfUpdate($this->source()), 2, 'GitHub lists no release with a phel.phar and its sha256.');
        $this->assertRefused($this->selfUpdate($this->source(), ['--check' => true]), 2, 'GitHub lists no release');
    }

    public function test_a_download_that_does_not_match_its_digest_is_dropped(): void
    {
        $tester = $this->selfUpdate(new FakeReleaseSource(['v1.1.0' => FakeReleaseSource::archive('v1.1.0')], damagesDownloads: true));

        $this->assertRefused($tester, 1, 'does not match the sha256');
    }

    public function test_a_release_that_does_not_start_here_is_dropped(): void
    {
        $needsMore = '<?php fwrite(STDERR, "Phel needs PHP 9.0 or later. This is PHP 8.6.\n"); exit(2);';

        $tester = $this->selfUpdate(new FakeReleaseSource(['v1.1.0' => $needsMore]));

        $this->assertRefused($tester, 1, 'Phel v1.1.0 does not start here, so nothing was changed. Phel needs PHP 9.0 or later.');
    }

    public function test_an_unreachable_github_is_not_an_answer(): void
    {
        $tester = $this->selfUpdate(new FakeReleaseSource([], reachable: false), ['--check' => true]);

        $this->assertRefused($tester, 2, 'Cannot reach GitHub');
    }

    public function test_a_directory_it_cannot_write_to_stops_before_the_download(): void
    {
        $this->skipWhereDirectoryPermissionsDoNotBind();
        chmod($this->dir, 0o555);
        $source = $this->source('v1.1.0');

        $tester = $this->selfUpdate($source);

        $this->assertRefused($tester, 1, 'Cannot write to ' . $this->dir);
        self::assertSame(0, $source->downloads);
    }

    public function test_a_link_stays_a_link(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Links need a privilege on Windows.');
        }

        mkdir($this->dir . '/bin');
        symlink($this->phar, $this->dir . '/bin/phel');

        $tester = $this->execute(new SelfUpdateCommand($this->source('v1.1.0'), $this->dir . '/bin/phel', 'v1.0.0'), []);

        self::assertSame(0, $tester->getStatusCode(), $tester->getErrorOutput());
        self::assertTrue(is_link($this->dir . '/bin/phel'));
        self::assertSame(FakeReleaseSource::archive('v1.1.0'), file_get_contents($this->phar));
    }

    public function test_only_a_released_phar_updates_itself(): void
    {
        $source = $this->source('v1.1.0');

        $development = $this->selfUpdate($source, version: 'v1.0.0-beta#2ca49c7');
        $this->assertRefused($development, 2, 'is a development build');

        $composer = $this->execute(new SelfUpdateCommand($source, '', 'v1.0.0'), []);
        self::assertSame(2, $composer->getStatusCode());
        self::assertStringContainsString('self-update replaces phel.phar only.', $composer->getErrorOutput());
    }

    public function test_rollback_does_not_combine_with_the_other_options(): void
    {
        $tester = $this->selfUpdate($this->source('v1.1.0'), ['--rollback' => true, '--check' => true]);

        $this->assertRefused($tester, 2, '--rollback cannot be combined');
    }

    private function assertRefused(CommandTester $tester, int $exitCode, string $message): void
    {
        self::assertSame($exitCode, $tester->getStatusCode(), $tester->getDisplay());
        self::assertSame('', $tester->getDisplay());
        self::assertStringContainsString($message, $tester->getErrorOutput());
        self::assertSame(FakeReleaseSource::archive('v1.0.0'), file_get_contents($this->phar));
        self::assertSame(['phel.phar'], $this->files());
    }

    private function skipWhereDirectoryPermissionsDoNotBind(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || CurrentUser::id() === 0) {
            self::markTestSkipped('The permission does not bind this user.');
        }
    }

    private function source(string ...$versions): FakeReleaseSource
    {
        $archives = [];
        foreach ($versions as $version) {
            $archives[$version] = FakeReleaseSource::archive($version);
        }

        return new FakeReleaseSource($archives);
    }

    /**
     * @param array<string, bool> $options
     */
    private function selfUpdate(FakeReleaseSource $source, array $options = [], string $version = 'v1.0.0'): CommandTester
    {
        return $this->execute(new SelfUpdateCommand($source, $this->phar, $version), $options);
    }

    /**
     * @param array<string, bool> $options
     */
    private function execute(SelfUpdateCommand $command, array $options): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($options, ['capture_stderr_separately' => true]);

        return $tester;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(array_diff((array) scandir($this->dir), ['.', '..', 'bin']));
    }
}
