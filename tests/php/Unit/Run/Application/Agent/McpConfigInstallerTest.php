<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Agent;

use Phel\Run\Application\Agent\McpConfigInstaller;
use Phel\Run\Domain\Agent\AgentPlatformRegistry;
use Phel\Run\Domain\Agent\McpConfigChange;
use Phel\Run\Domain\Agent\McpConfigStatus;
use Phel\Run\Domain\Agent\McpConfigTarget;
use Phel\Run\Domain\Agent\UnsupportedMcpConfigException;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function dirname;
use function function_exists;

use const PHP_OS_FAMILY;

final class McpConfigInstallerTest extends TestCase
{
    use RemoveDirTrait;

    private string $projectRoot;

    private McpConfigInstaller $installer;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/phel-mcp-installer-' . uniqid();
        mkdir($this->projectRoot . '/vendor/bin', 0o755, true);
        touch($this->projectRoot . '/vendor/bin/phel');
        $this->installer = new McpConfigInstaller();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectRoot);
    }

    public function test_install_creates_the_file_and_uninstall_deletes_it_with_its_directory(): void
    {
        $codex = $this->target('codex');

        self::assertSame(McpConfigChange::Created, $this->installer->install($this->projectRoot, $codex, false));
        self::assertSame(
            "[mcp_servers.phel]\ncommand = \"php\"\nargs = [\"vendor/bin/phel\", \"mcp\"]\n",
            file_get_contents($this->projectRoot . '/.codex/config.toml'),
        );

        self::assertSame(McpConfigChange::Deleted, $this->installer->uninstall($this->projectRoot, $codex, false));
        self::assertDirectoryDoesNotExist($this->projectRoot . '/.codex');
        self::assertDirectoryDoesNotExist($this->projectRoot . '/.agents', 'an empty manifest leaves no .agents/ behind');
    }

    public function test_uninstall_keeps_a_created_file_once_the_user_added_to_it(): void
    {
        $claude = $this->target('claude');
        $this->installer->install($this->projectRoot, $claude, false);
        $path = $this->projectRoot . '/.mcp.json';
        file_put_contents($path, str_replace('"mcpServers": {', "\"mcpServers\": {\n    \"mine\": {\"command\": \"x\"},", (string) file_get_contents($path)));

        self::assertSame(McpConfigChange::Removed, $this->installer->uninstall($this->projectRoot, $claude, false));
        self::assertSame(['mine'], array_keys(json_decode((string) file_get_contents($path), true)['mcpServers']));
    }

    public function test_install_into_an_existing_file_and_uninstall_restore_its_bytes(): void
    {
        $claude = $this->target('claude');
        $original = "{\n  \"mcpServers\": {\n    \"other\": {\"command\": \"other\"}\n  }\n}\n";
        file_put_contents($this->projectRoot . '/.mcp.json', $original);

        self::assertSame(McpConfigChange::Added, $this->installer->install($this->projectRoot, $claude, false));
        self::assertSame(McpConfigChange::Unchanged, $this->installer->install($this->projectRoot, $claude, false));
        self::assertSame(McpConfigChange::Removed, $this->installer->uninstall($this->projectRoot, $claude, false));

        self::assertSame($original, file_get_contents($this->projectRoot . '/.mcp.json'));
    }

    public function test_an_edit_keeps_the_file_mode_a_symlink_and_leaves_no_temp_file(): void
    {
        $real = $this->projectRoot . '/shared.json';
        file_put_contents($real, '{"mcpServers": {}}');
        chmod($real, 0o600);
        symlink($real, $this->projectRoot . '/.mcp.json');

        $this->installer->install($this->projectRoot, $this->target('claude'), false);

        self::assertTrue(is_link($this->projectRoot . '/.mcp.json'));
        self::assertStringContainsString('"phel"', (string) file_get_contents($real));
        // chmod on Windows only toggles read-only, so fileperms reports 0666 there.
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0o600, fileperms($real) & 0o777);
        }

        self::assertSame([], glob($this->projectRoot . '/.shared.json.*') ?: []);
    }

    public function test_the_plain_cursor_entry_is_kept_only_when_the_pack_recorded_it(): void
    {
        mkdir($this->projectRoot . '/.cursor');
        $pack = '{"mcpServers": {"phel":{"args":["vendor/bin/phel","mcp"],"command":"php","type":"stdio"}}}';
        file_put_contents($this->projectRoot . '/.cursor/mcp.json', $pack);
        $cursor = $this->target('cursor');

        self::assertSame(McpConfigChange::Updated, $this->installer->install($this->projectRoot, $cursor, true), 'no record: outdated');
        self::assertFalse($this->installer->hasPackEntry($this->projectRoot, $cursor));

        $this->givenPackRecord('agent-pack.json');

        self::assertTrue($this->installer->hasPackEntry($this->projectRoot, $cursor));
        self::assertSame(McpConfigChange::PackEntry, $this->installer->install($this->projectRoot, $cursor, false));
        self::assertSame($pack, file_get_contents($this->projectRoot . '/.cursor/mcp.json'));
        self::assertSame(McpConfigStatus::PackEntry, $this->installer->status($this->projectRoot, $cursor));

        self::assertSame(McpConfigChange::Updated, $this->installer->install($this->projectRoot, $cursor, false, force: true));
        self::assertSame(McpConfigStatus::Current, $this->installer->status($this->projectRoot, $cursor));
    }

    public function test_a_pack_record_is_found_under_a_path_with_glob_characters(): void
    {
        $this->projectRoot .= '/r-br[a]ck';
        mkdir($this->projectRoot . '/vendor/bin', 0o755, true);
        touch($this->projectRoot . '/vendor/bin/phel');
        mkdir($this->projectRoot . '/.cursor');
        file_put_contents($this->projectRoot . '/.cursor/mcp.json', '{"mcpServers": {"phel":{"args":["vendor/bin/phel","mcp"],"command":"php","type":"stdio"}}}');
        $this->givenPackRecord('agent-pack.json');

        self::assertTrue($this->installer->hasPackEntry($this->projectRoot, $this->target('cursor')));
        $this->projectRoot = dirname($this->projectRoot);
    }

    public function test_a_folder_named_like_a_pack_record_is_skipped_quietly(): void
    {
        mkdir($this->projectRoot . '/.cursor');
        file_put_contents($this->projectRoot . '/.cursor/mcp.json', '{"mcpServers": {"phel":{"args":["vendor/bin/phel","mcp"],"command":"php","type":"stdio"}}}');
        mkdir($this->projectRoot . '/.agnostic-ai/applied/d.json', 0o755, true);
        $this->givenPackRecord('z-pack.json');
        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            self::assertTrue($this->installer->hasPackEntry($this->projectRoot, $this->target('cursor')));
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $errors);
    }

    public function test_a_pack_record_does_not_cover_an_entry_changed_since(): void
    {
        mkdir($this->projectRoot . '/.cursor');
        file_put_contents(
            $this->projectRoot . '/.cursor/mcp.json',
            '{"mcpServers": {"phel":{"args":["vendor/bin/phel","mcp"],"command":"php","type":"stdio","cwd":"/nowhere","env":{"A":"b"}}}}',
        );
        $this->givenPackRecord('agent-pack.json');

        self::assertFalse($this->installer->hasPackEntry($this->projectRoot, $this->target('cursor')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAFileInPlaceOfAFolderCases(): iterable
    {
        yield 'the config folder' => ['.codex', 'Cannot edit .codex/config.toml: .codex is a file, not a folder.'];
        yield 'the manifest folder' => ['.agents', 'Cannot record the install in .agents/.phel-agent-manifest.json: .agents is a file, not a folder.'];
    }

    #[DataProvider('provideAFileInPlaceOfAFolderCases')]
    public function test_a_file_in_place_of_a_folder_is_refused(string $file, string $message): void
    {
        touch($this->projectRoot . '/' . $file);

        $this->expectExceptionMessage($message);
        $this->installer->install($this->projectRoot, $this->target('codex'), true);
    }

    public function test_a_config_the_user_cannot_read_is_refused(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('chmod 0200 does not make a file unreadable on Windows');
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read a write-only file');
        }

        file_put_contents($this->projectRoot . '/.mcp.json', '{"mcpServers": {}}');
        chmod($this->projectRoot . '/.mcp.json', 0o200);

        try {
            $this->expectExceptionMessage('Cannot edit .mcp.json: it is not readable.');
            $this->installer->install($this->projectRoot, $this->target('claude'), true);
        } finally {
            chmod($this->projectRoot . '/.mcp.json', 0o644);
        }
    }

    public function test_a_new_file_gets_the_usual_mode(): void
    {
        $this->installer->install($this->projectRoot, $this->target('claude'), false);

        self::assertSame(0o666 & ~umask(), fileperms($this->projectRoot . '/.mcp.json') & 0o777);
    }

    public function test_a_dangling_symlink_is_refused_and_left_alone(): void
    {
        touch($this->projectRoot . '/missing.json');
        symlink($this->projectRoot . '/missing.json', $this->projectRoot . '/.mcp.json');
        unlink($this->projectRoot . '/missing.json');

        try {
            $this->installer->install($this->projectRoot, $this->target('claude'), true);
            self::fail('expected a refusal');
        } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
            self::assertStringContainsString('symlink to a missing file', $unsupportedMcpConfigException->getMessage());
        }

        self::assertTrue(is_link($this->projectRoot . '/.mcp.json'));
        self::assertFileDoesNotExist($this->projectRoot . '/missing.json');
    }

    public function test_a_config_the_user_cannot_write_is_refused(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can write a read-only file');
        }

        file_put_contents($this->projectRoot . '/.mcp.json', '{"mcpServers": {}}');
        chmod($this->projectRoot . '/.mcp.json', 0o444);

        try {
            $this->expectException(UnsupportedMcpConfigException::class);
            $this->expectExceptionMessage('Cannot edit .mcp.json: it is not writable.');
            $this->installer->install($this->projectRoot, $this->target('claude'), true);
        } finally {
            chmod($this->projectRoot . '/.mcp.json', 0o644);
            self::assertSame('{"mcpServers": {}}', file_get_contents($this->projectRoot . '/.mcp.json'));
        }
    }

    public function test_an_empty_file_comes_back_byte_for_byte(): void
    {
        foreach (['.mcp.json' => "{ }\n", '.codex/config.toml' => "\n\n"] as $file => $original) {
            $target = $file === '.mcp.json' ? $this->target('claude') : $this->target('codex');
            @mkdir(dirname($this->projectRoot . '/' . $file));
            file_put_contents($this->projectRoot . '/' . $file, $original);

            $this->installer->install($this->projectRoot, $target, false);
            self::assertSame(McpConfigChange::Removed, $this->installer->uninstall($this->projectRoot, $target, false));

            self::assertSame($original, file_get_contents($this->projectRoot . '/' . $file), $file);
        }
    }

    public function test_only_an_empty_original_is_written_back(): void
    {
        $claude = $this->target('claude');
        file_put_contents($this->projectRoot . '/.mcp.json', "{ }\n");
        $this->installer->install($this->projectRoot, $claude, false);
        $manifest = $this->projectRoot . '/.agents/.phel-agent-manifest.json';
        file_put_contents($manifest, str_replace('"{ }\n"', '"{\"mcpServers\": {\"other\": {\"command\": \"other\"}}}"', (string) file_get_contents($manifest), $count));
        self::assertSame(1, $count);

        $this->installer->uninstall($this->projectRoot, $claude, false);

        self::assertStringNotContainsString('other', (string) file_get_contents($this->projectRoot . '/.mcp.json'));
    }

    public function test_an_entry_the_user_had_is_kept_unless_asked(): void
    {
        $claude = $this->target('claude');
        file_put_contents($this->projectRoot . '/.mcp.json', '{"mcpServers": {"phel": {"command": "phel", "args": ["mcp"]}}}');

        self::assertSame(McpConfigChange::Updated, $this->installer->install($this->projectRoot, $claude, false));
        self::assertSame(McpConfigChange::Kept, $this->installer->uninstall($this->projectRoot, $claude, true));
        self::assertSame(McpConfigChange::Removed, $this->installer->uninstall($this->projectRoot, $claude, false, true));
    }

    public function test_adding_the_entry_again_replaces_a_stale_record(): void
    {
        $claude = $this->target('claude');
        file_put_contents($this->projectRoot . '/.mcp.json', '{"mcpServers": {}}');
        $this->installer->install($this->projectRoot, $claude, false);
        unlink($this->projectRoot . '/.mcp.json');

        self::assertSame(McpConfigChange::Created, $this->installer->install($this->projectRoot, $claude, false));
        self::assertSame(McpConfigChange::Deleted, $this->installer->uninstall($this->projectRoot, $claude, false));
        self::assertFileDoesNotExist($this->projectRoot . '/.mcp.json');
    }

    public function test_dry_run_reports_the_change_and_writes_nothing(): void
    {
        self::assertSame(McpConfigChange::Created, $this->installer->install($this->projectRoot, $this->target('cursor'), true));

        self::assertDirectoryDoesNotExist($this->projectRoot . '/.cursor');
        self::assertDirectoryDoesNotExist($this->projectRoot . '/.agents');
    }

    public function test_status_is_reported_only_for_a_recorded_entry(): void
    {
        $claude = $this->target('claude');
        file_put_contents($this->projectRoot . '/.mcp.json', '{"mcpServers": {"phel": {"command": "phel", "args": ["mcp"]}}}');
        self::assertNull($this->installer->status($this->projectRoot, $claude));

        $this->installer->install($this->projectRoot, $claude, false);
        self::assertSame(McpConfigStatus::Current, $this->installer->status($this->projectRoot, $claude));

        unlink($this->projectRoot . '/vendor/bin/phel');
        touch($this->projectRoot . '/phel.phar');
        self::assertSame(McpConfigStatus::Outdated, $this->installer->status($this->projectRoot, $claude));

        unlink($this->projectRoot . '/.mcp.json');
        self::assertSame(McpConfigStatus::Missing, $this->installer->status($this->projectRoot, $claude));
    }

    public function test_an_unrecognized_entry_is_refused_with_the_file_named_and_left_alone(): void
    {
        $original = "[mcp_servers]\nphel = { command = \"phel\" }\n";
        mkdir($this->projectRoot . '/.codex');
        file_put_contents($this->projectRoot . '/.codex/config.toml', $original);

        try {
            $this->installer->install($this->projectRoot, $this->target('codex'), false);
            self::fail('expected a refusal');
        } catch (UnsupportedMcpConfigException $unsupportedMcpConfigException) {
            self::assertStringContainsString('.codex/config.toml', $unsupportedMcpConfigException->getMessage());
        }

        self::assertSame($original, file_get_contents($this->projectRoot . '/.codex/config.toml'));
    }

    public function test_the_manifest_records_the_entry_next_to_the_docs(): void
    {
        $this->installer->install($this->projectRoot, $this->target('claude'), false);

        $manifest = json_decode((string) file_get_contents($this->projectRoot . '/.agents/.phel-agent-manifest.json'), true);

        self::assertSame(
            ['createdFile' => true, 'createdContainer' => true, 'createdDirectory' => false, 'createdEntry' => true],
            $manifest['mcp']['.mcp.json'],
        );
    }

    /**
     * What agnostic-ai 0.102.0 `packs apply` records for the plain Cursor entry.
     */
    private function givenPackRecord(string $file): void
    {
        @mkdir($this->projectRoot . '/.agnostic-ai/applied', 0o755, true);
        file_put_contents($this->projectRoot . '/.agnostic-ai/applied/' . $file, json_encode(['version' => 1, 'mcps' => [[
            'target' => 'cursor',
            'path' => '.cursor/mcp.json',
            'container' => 'mcpServers',
            'name' => 'phel',
            'hash' => 'c3bc8ebe2062e36850fe8eb8cf09f027a4560b3d9784fe8708f97ca1413439bc',
        ]]]));
    }

    private function target(string $platform): McpConfigTarget
    {
        $target = new AgentPlatformRegistry()->get($platform)->mcp;
        self::assertInstanceOf(McpConfigTarget::class, $target);

        return $target;
    }
}
