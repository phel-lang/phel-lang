<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\AgentInstall;

use Phel\Run\Application\Agent\AgentInstaller;
use Phel\Run\Infrastructure\Command\AgentInstallCommand;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class AgentInstallCommandTest extends TestCase
{
    use RemoveDirTrait;

    private string $testDir;

    private string $originalCwd;

    protected function setUp(): void
    {
        $this->originalCwd = (string) getcwd();
        $this->testDir = sys_get_temp_dir() . '/phel-agent-install-test-' . uniqid();
        mkdir($this->testDir, 0o755, true);
        chdir($this->testDir);
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        $this->removeDir($this->testDir);
    }

    public function test_install_all_creates_every_skill_target(): void
    {
        $result = $this->install(['--all' => true]);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileExists($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertFileExists($this->testDir . '/.cursor/rules/phel.mdc');
        self::assertFileExists($this->testDir . '/AGENTS.md');
        self::assertFileExists($this->testDir . '/GEMINI.md');
        self::assertFileExists($this->testDir . '/.github/copilot-instructions.md');
        self::assertFileExists($this->testDir . '/CONVENTIONS.md');
    }

    public function test_install_single_platform_only_creates_that_target(): void
    {
        $this->install(['platform' => 'claude', '--no-docs' => true]);

        self::assertFileExists($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertFileDoesNotExist($this->testDir . '/AGENTS.md');
        self::assertFileDoesNotExist($this->testDir . '/GEMINI.md');
        self::assertFileDoesNotExist($this->testDir . '/CONVENTIONS.md');
    }

    public function test_missing_platform_returns_invalid(): void
    {
        $output = new BufferedOutput();
        $result = new AgentInstallCommand()->run(new ArrayInput([]), $output);

        self::assertSame(Command::INVALID, $result);
        self::assertStringContainsString('Provide a platform or use --all', $output->fetch());
    }

    public function test_unknown_platform_returns_invalid(): void
    {
        $output = new BufferedOutput();
        $result = new AgentInstallCommand()->run(new ArrayInput(['platform' => 'borg']), $output);

        self::assertSame(Command::INVALID, $result);
        $rendered = $output->fetch();
        self::assertStringContainsString('Unknown platform: borg', $rendered);
        self::assertStringContainsString('Available:', $rendered);
    }

    public function test_dry_run_does_not_create_files(): void
    {
        $output = new BufferedOutput();
        $result = $this->install(['--all' => true, '--dry-run' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileDoesNotExist($this->testDir . '/AGENTS.md');
        self::assertFileDoesNotExist($this->testDir . '/CONVENTIONS.md');
        $rendered = $output->fetch();
        self::assertStringContainsString('[dry-run]', $rendered);
        self::assertStringNotContainsString('Done.', $rendered);
    }

    public function test_reinstall_backs_up_existing_skill_file(): void
    {
        $this->install(['platform' => 'codex']);
        file_put_contents($this->testDir . '/AGENTS.md', 'user-edited content');

        $this->install(['platform' => 'codex']);

        self::assertFileExists($this->testDir . '/AGENTS.md.pre-phel.bak');
        self::assertSame('user-edited content', file_get_contents($this->testDir . '/AGENTS.md.pre-phel.bak'));
    }

    public function test_force_skips_backup(): void
    {
        $this->install(['platform' => 'codex']);

        $this->install(['platform' => 'codex', '--force' => true]);

        self::assertFileDoesNotExist($this->testDir . '/AGENTS.md.pre-phel.bak');
    }

    public function test_install_copies_agents_tree_by_default_without_examples(): void
    {
        $this->install(['platform' => 'claude']);

        self::assertDirectoryExists($this->testDir . '/.agents');
        self::assertFileExists($this->testDir . '/.agents/RULES.md');
        self::assertFileExists($this->testDir . '/.agents/index.md');
        self::assertFileExists($this->testDir . '/.agents/quick-syntax.md');
        self::assertDirectoryExists($this->testDir . '/.agents/tasks');
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents/examples');
    }

    public function test_install_with_examples_includes_sample_apps(): void
    {
        $this->install(['platform' => 'claude', '--with-examples' => true]);

        self::assertDirectoryExists($this->testDir . '/.agents/examples');
        self::assertFileExists($this->testDir . '/.agents/examples/README.md');
    }

    public function test_install_default_announces_skipped_examples(): void
    {
        $output = new BufferedOutput();
        $this->install(['platform' => 'claude'], $output);

        self::assertStringContainsString('Skipped examples/', $output->fetch());
    }

    public function test_no_docs_with_examples_emits_conflict_notice(): void
    {
        $output = new BufferedOutput();
        $this->install(['platform' => 'claude', '--no-docs' => true, '--with-examples' => true], $output);

        $rendered = $output->fetch();
        self::assertStringContainsString('--with-examples ignored', $rendered);
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents/examples');
    }

    public function test_no_docs_skips_agents_tree(): void
    {
        $this->install(['platform' => 'claude', '--no-docs' => true]);

        self::assertSame(['.', '..', '.phel-agent-manifest.json'], scandir($this->testDir . '/.agents'));
    }

    public function test_install_fills_in_an_existing_agents_dir_without_touching_what_is_there(): void
    {
        mkdir($this->testDir . '/.agents', 0o755, true);
        file_put_contents($this->testDir . '/.agents/marker.txt', 'keep me');

        $output = new BufferedOutput();
        $this->install(['platform' => 'claude'], $output);

        self::assertFileExists($this->testDir . '/.agents/marker.txt');
        self::assertFileExists($this->testDir . '/.agents/RULES.md');
        self::assertStringContainsString('new,', $output->fetch());
    }

    public function test_reinstall_reports_everything_unchanged_and_rewrites_nothing(): void
    {
        $this->install(['platform' => 'claude']);
        $before = (int) filemtime($this->testDir . '/.agents/RULES.md');

        $output = new BufferedOutput();
        $this->install(['platform' => 'claude'], $output);

        self::assertStringContainsString('0 new, 0 updated,', $output->fetch());
        self::assertSame($before, (int) filemtime($this->testDir . '/.agents/RULES.md'));
    }

    public function test_reinstall_keeps_a_locally_edited_doc_and_says_so(): void
    {
        $this->install(['platform' => 'claude']);
        file_put_contents($this->testDir . '/.agents/RULES.md', 'my own rules');

        $output = new BufferedOutput();
        $this->install(['platform' => 'claude'], $output);

        self::assertSame('my own rules', file_get_contents($this->testDir . '/.agents/RULES.md'));
        self::assertStringContainsString('locally modified', $output->fetch());
    }

    public function test_force_overwrites_a_locally_edited_doc_after_backing_it_up(): void
    {
        $this->install(['platform' => 'claude']);
        file_put_contents($this->testDir . '/.agents/RULES.md', 'my own rules');

        $this->install(['platform' => 'claude', '--force' => true]);

        self::assertSame(
            'my own rules',
            file_get_contents($this->testDir . '/.agents/RULES.md.pre-phel.bak'),
        );
        self::assertStringNotContainsString(
            'my own rules',
            (string) file_get_contents($this->testDir . '/.agents/RULES.md'),
        );
    }

    public function test_uninstall_keeps_files_the_user_added_to_the_agents_tree(): void
    {
        $this->install(['platform' => 'claude']);
        file_put_contents($this->testDir . '/.agents/my-notes.md', 'mine');

        $this->install(['platform' => 'claude', '--uninstall' => true]);

        self::assertFileExists($this->testDir . '/.agents/my-notes.md');
        self::assertFileDoesNotExist($this->testDir . '/.agents/RULES.md');
    }

    public function test_claude_skill_references_quick_syntax(): void
    {
        $this->install(['platform' => 'claude', '--no-docs' => true]);

        $content = (string) file_get_contents($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertStringContainsString('quick-syntax.md', $content);
    }

    public function test_uninstall_removes_skill_file_when_no_backup(): void
    {
        $this->install(['platform' => 'aider', '--force' => true, '--no-docs' => true]);
        self::assertFileExists($this->testDir . '/CONVENTIONS.md');

        $this->install(['platform' => 'aider', '--uninstall' => true, '--no-docs' => true]);

        self::assertFileDoesNotExist($this->testDir . '/CONVENTIONS.md');
    }

    public function test_uninstall_keeps_an_agents_file_no_install_wrote_and_says_so(): void
    {
        file_put_contents($this->testDir . '/AGENTS.md', "# Rules of this project\n");

        foreach ([true, false] as $dryRun) {
            $output = new BufferedOutput();
            $this->install(['platform' => 'codex', '--uninstall' => true, '--dry-run' => $dryRun], $output);

            self::assertStringContainsString('AGENTS.md: it has changed since the install, or Phel did not write it', $output->fetch());
            self::assertFileExists($this->testDir . '/AGENTS.md');
        }
    }

    public function test_uninstall_restores_backup_when_present(): void
    {
        file_put_contents($this->testDir . '/CONVENTIONS.md', 'user-original');
        $this->install(['platform' => 'aider', '--no-docs' => true]);

        $this->install(['platform' => 'aider', '--uninstall' => true, '--no-docs' => true]);

        self::assertSame('user-original', file_get_contents($this->testDir . '/CONVENTIONS.md'));
        self::assertFileDoesNotExist($this->testDir . '/CONVENTIONS.md.pre-phel.bak');
    }

    public function test_uninstall_all_removes_every_installed_file(): void
    {
        $this->install(['--all' => true, '--no-docs' => true]);

        $this->install(['--all' => true, '--uninstall' => true, '--no-docs' => true]);

        foreach (['AGENTS.md', 'GEMINI.md', 'CONVENTIONS.md'] as $f) {
            self::assertFileDoesNotExist($this->testDir . '/' . $f);
        }

        self::assertFileDoesNotExist($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertFileDoesNotExist($this->testDir . '/.cursor/rules/phel.mdc');
        self::assertFileDoesNotExist($this->testDir . '/.github/copilot-instructions.md');
    }

    public function test_uninstall_removes_agents_tree_by_default(): void
    {
        $this->install(['platform' => 'claude']);
        self::assertDirectoryExists($this->testDir . '/.agents');

        $this->install(['platform' => 'claude', '--uninstall' => true]);

        self::assertDirectoryDoesNotExist($this->testDir . '/.agents');
    }

    public function test_uninstall_keeps_an_agents_tree_without_an_install_record_and_says_so(): void
    {
        mkdir($this->testDir . '/.agents/skills/other', 0o755, true);
        file_put_contents($this->testDir . '/.agents/skills/other/SKILL.md', 'from another tool');

        foreach ([true, false] as $dryRun) {
            $output = new BufferedOutput();
            $this->install(['platform' => 'claude', '--uninstall' => true, '--dry-run' => $dryRun], $output);

            self::assertStringContainsString('.agents: it has no record of a Phel install', $output->fetch());
            self::assertFileExists($this->testDir . '/.agents/skills/other/SKILL.md');
        }
    }

    public function test_uninstall_no_docs_keeps_agents_tree(): void
    {
        $this->install(['platform' => 'claude']);
        self::assertDirectoryExists($this->testDir . '/.agents');

        $this->install(['platform' => 'claude', '--uninstall' => true, '--no-docs' => true]);

        self::assertDirectoryExists($this->testDir . '/.agents');
    }

    public function test_auto_installs_only_for_detected_agents(): void
    {
        mkdir($this->testDir . '/.claude', 0o755, true);
        mkdir($this->testDir . '/.cursor', 0o755, true);

        $output = new BufferedOutput();
        $result = $this->install(['--auto' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileExists($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertFileExists($this->testDir . '/.cursor/rules/phel.mdc');
        self::assertFileDoesNotExist($this->testDir . '/AGENTS.md');
        self::assertFileDoesNotExist($this->testDir . '/GEMINI.md');
        self::assertStringContainsString('Detected:', $output->fetch());
    }

    public function test_auto_with_no_detection_returns_invalid(): void
    {
        $output = new BufferedOutput();
        $result = $this->install(['--auto' => true], $output);

        self::assertSame(Command::INVALID, $result);
        self::assertStringContainsString('No agent traces detected', $output->fetch());
    }

    public function test_no_args_suggests_auto_when_agents_detected(): void
    {
        mkdir($this->testDir . '/.claude', 0o755, true);

        $output = new BufferedOutput();
        $result = $this->install([], $output);

        self::assertSame(Command::INVALID, $result);
        $rendered = $output->fetch();
        self::assertStringContainsString('Detected installed agents', $rendered);
        self::assertStringContainsString('agent-install --auto', $rendered);
    }

    public function test_dry_run_uninstall_previews_backup_restore_without_changing_files(): void
    {
        file_put_contents($this->testDir . '/CONVENTIONS.md', 'user-original');
        $this->install(['platform' => 'aider', '--no-docs' => true]);

        $output = new BufferedOutput();
        $this->install(['platform' => 'aider', '--uninstall' => true, '--no-docs' => true, '--dry-run' => true], $output);

        $rendered = $output->fetch();
        self::assertStringContainsString('[dry-run] Removed aider skill and restored your backup', $rendered);
        // Nothing actually changed: skill + backup both still present.
        self::assertFileExists($this->testDir . '/CONVENTIONS.md');
        self::assertFileExists($this->testDir . '/CONVENTIONS.md.pre-phel.bak');
    }

    public function test_check_fails_when_no_docs_are_installed(): void
    {
        $output = new BufferedOutput();
        $result = $this->install(['--check' => true], $output);

        self::assertSame(Command::FAILURE, $result);
        self::assertStringContainsString('No .agents/ docs installed', $output->fetch());
    }

    public function test_check_passes_right_after_an_install(): void
    {
        $this->install(['platform' => 'claude']);

        $output = new BufferedOutput();
        $result = $this->install(['--check' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        $rendered = $output->fetch();
        self::assertStringContainsString('Docs are up to date', $rendered);
        self::assertStringContainsString('claude', $rendered);
    }

    public function test_check_writes_nothing(): void
    {
        $this->install(['--check' => true]);

        self::assertDirectoryDoesNotExist($this->testDir . '/.agents');
        self::assertFileDoesNotExist($this->testDir . '/AGENTS.md');
    }

    public function test_uninstall_on_not_installed_platform_is_noop(): void
    {
        $output = new BufferedOutput();
        $result = $this->install(['platform' => 'aider', '--uninstall' => true, '--no-docs' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertStringContainsString('aider    not installed; skip', $output->fetch());
    }

    public function test_docs_tree_ships_the_tools_doc_but_not_the_agnostic_ai_pack(): void
    {
        $this->install(['platform' => 'claude']);

        self::assertFileExists($this->testDir . '/.agents/mcp-tools.md');
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents/agent-pack');
        self::assertStringContainsString('.agents/mcp-tools.md', (string) file_get_contents($this->testDir . '/.claude/skills/phel-lang/SKILL.md'));
    }

    public function test_install_without_mcp_writes_no_tool_config(): void
    {
        $this->givenComposerInstall();

        $this->install(['--all' => true]);

        self::assertFileDoesNotExist($this->testDir . '/.mcp.json');
        self::assertFileDoesNotExist($this->testDir . '/.cursor/mcp.json');
        self::assertFileDoesNotExist($this->testDir . '/.codex/config.toml');
        self::assertArrayNotHasKey('mcp', $this->manifest());
    }

    public function test_mcp_registers_the_server_in_mcp_json(): void
    {
        $this->givenComposerInstall();
        $output = new BufferedOutput();

        $result = $this->install(['platform' => 'claude', '--mcp' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertSame(
            ['mcpServers' => ['phel' => ['command' => 'php', 'args' => ['vendor/bin/phel', 'mcp']]]],
            json_decode((string) file_get_contents($this->testDir . '/.mcp.json'), true),
        );
        $rendered = $output->fetch();
        self::assertStringContainsString('Created .mcp.json with the phel MCP server: php vendor/bin/phel mcp', $rendered);
        self::assertStringContainsString('approve phel', $rendered);
    }

    public function test_mcp_keeps_another_server_and_uninstall_restores_the_file_byte_for_byte(): void
    {
        $this->givenComposerInstall();
        $original = "{\n    \"mcpServers\": {\n        \"github\": {\n            \"command\": \"npx\",\n            \"args\": [\"-y\", \"@modelcontextprotocol/server-github\"]\n        }\n    }\n}\n";
        file_put_contents($this->testDir . '/.mcp.json', $original);

        $this->install(['platform' => 'claude', '--mcp' => true]);
        $servers = json_decode((string) file_get_contents($this->testDir . '/.mcp.json'), true)['mcpServers'];
        self::assertSame(['github', 'phel'], array_keys($servers));

        $this->install(['platform' => 'claude', '--uninstall' => true]);

        self::assertSame($original, file_get_contents($this->testDir . '/.mcp.json'));
    }

    public function test_uninstall_deletes_a_tool_config_only_the_install_created(): void
    {
        $this->givenComposerInstall();
        $this->install(['platform' => 'cursor', '--mcp' => true]);
        self::assertSame(
            ['type' => 'stdio', 'command' => 'php', 'args' => ['${workspaceFolder}/vendor/bin/phel', 'mcp', '--project-dir', '${workspaceFolder}']],
            json_decode((string) file_get_contents($this->testDir . '/.cursor/mcp.json'), true)['mcpServers']['phel'],
        );

        $this->install(['platform' => 'cursor', '--uninstall' => true]);

        self::assertFileDoesNotExist($this->testDir . '/.cursor/mcp.json');
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents');
    }

    public function test_mcp_keeps_other_codex_tables_and_a_second_run_changes_nothing(): void
    {
        $this->givenComposerInstall();
        mkdir($this->testDir . '/.codex');
        $original = "model = \"gpt-5\"\n\n[mcp_servers.context7]\ncommand = \"npx\"\nargs = [\"-y\", \"@upstash/context7-mcp\"]\n";
        file_put_contents($this->testDir . '/.codex/config.toml', $original);

        $output = new BufferedOutput();
        $this->install(['platform' => 'codex', '--mcp' => true], $output);
        $first = (string) file_get_contents($this->testDir . '/.codex/config.toml');
        $this->install(['platform' => 'codex', '--mcp' => true]);

        self::assertStringStartsWith($original, $first);
        self::assertStringEndsWith("[mcp_servers.phel]\ncommand = \"php\"\nargs = [\"vendor/bin/phel\", \"mcp\"]\n", $first);
        self::assertSame($first, file_get_contents($this->testDir . '/.codex/config.toml'));
        self::assertStringContainsString('trusted project', $output->fetch());
    }

    public function test_mcp_dry_run_writes_nothing(): void
    {
        $this->givenComposerInstall();
        $output = new BufferedOutput();

        $this->install(['platform' => 'claude', '--mcp' => true, '--dry-run' => true], $output);

        self::assertFileDoesNotExist($this->testDir . '/.mcp.json');
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents');
        self::assertStringContainsString('[dry-run] Created .mcp.json with the phel MCP server: php vendor/bin/phel mcp', $output->fetch());
    }

    public function test_mcp_names_the_manual_step_for_a_platform_without_project_config(): void
    {
        $this->givenComposerInstall();
        $output = new BufferedOutput();

        $result = $this->install(['platform' => 'gemini', '--mcp' => true, '--no-docs' => true], $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertStringContainsString('register `php vendor/bin/phel mcp` in its settings', $output->fetch());
    }

    public function test_mcp_refuses_a_file_it_cannot_edit_and_exits_2(): void
    {
        $this->givenComposerInstall();
        file_put_contents($this->testDir . '/.mcp.json', "{\n  // a comment\n}\n");
        $output = new BufferedOutput();

        $result = $this->install(['--all' => true, '--mcp' => true], $output);

        self::assertSame(Command::INVALID, $result);
        self::assertSame("{\n  // a comment\n}\n", file_get_contents($this->testDir . '/.mcp.json'));
        self::assertFileDoesNotExist($this->testDir . '/.claude/skills/phel-lang/SKILL.md', 'a refusal writes nothing at all');
        self::assertFileDoesNotExist($this->testDir . '/.codex/config.toml');
        self::assertDirectoryDoesNotExist($this->testDir . '/.agents');
        $rendered = $output->fetch();
        self::assertStringContainsString('Cannot edit .mcp.json: it is not valid JSON', $rendered);
        self::assertStringContainsString('by hand', $rendered);
        self::assertStringContainsString('Nothing was changed.', $rendered);
    }

    public function test_mcp_refuses_a_dangling_symlink_and_writes_nothing(): void
    {
        $this->givenComposerInstall();
        symlink($this->testDir . '/missing.json', $this->testDir . '/.mcp.json');
        $output = new BufferedOutput();

        $result = $this->install(['platform' => 'claude', '--mcp' => true], $output);

        self::assertSame(Command::INVALID, $result);
        self::assertTrue(is_link($this->testDir . '/.mcp.json'));
        self::assertFileDoesNotExist($this->testDir . '/missing.json');
        self::assertFileDoesNotExist($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertStringContainsString('Cannot edit .mcp.json: it is a symlink to a missing file', $output->fetch());
    }

    public function test_without_bundled_skills_mcp_still_writes_the_entry(): void
    {
        touch($this->testDir . '/phel.phar');
        $pharLike = new AgentInstallCommand(new AgentInstaller(searchFrom: $this->testDir . '/a/b'));
        $output = new BufferedOutput();

        $result = $pharLike->run(new ArrayInput(['platform' => 'claude', '--mcp' => true, '--no-docs' => true]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertSame(
            ['command' => 'php', 'args' => ['phel.phar', 'mcp']],
            json_decode((string) file_get_contents($this->testDir . '/.mcp.json'), true)['mcpServers']['phel'],
        );
        self::assertFileDoesNotExist($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertStringContainsString('only the MCP entries are written', $output->fetch());

        $check = new BufferedOutput();
        self::assertSame(Command::SUCCESS, $pharLike->run(new ArrayInput(['--check' => true]), $check));
        self::assertStringContainsString('claude   mcp ok', $check->fetch());

        $this->expectExceptionMessage('Cannot locate bundled resources/agents/');
        $pharLike->run(new ArrayInput(['platform' => 'claude']), new BufferedOutput());
    }

    public function test_check_says_to_fix_a_recorded_file_that_no_longer_parses(): void
    {
        $this->givenComposerInstall();
        $this->install(['platform' => 'claude', '--mcp' => true, '--no-docs' => true]);
        file_put_contents($this->testDir . '/.mcp.json', '{"mcpServers": {');
        $output = new BufferedOutput();

        self::assertSame(Command::FAILURE, $this->install(['--check' => true], $output));
        $text = $output->fetch();
        self::assertStringContainsString('claude   mcp broken .mcp.json', $text);
        self::assertStringContainsString('Fix .mcp.json by hand: ', $text);
        self::assertStringNotContainsString('agent-install claude --mcp', $text);
    }

    public function test_aider_is_not_told_to_register_a_server(): void
    {
        $this->givenComposerInstall();
        $output = new BufferedOutput();

        $this->install(['platform' => 'aider', '--mcp' => true, '--no-docs' => true], $output);

        self::assertStringContainsString('aider gets no MCP server', $output->fetch());
    }

    public function test_mcp_refuses_a_directory_in_place_of_the_config(): void
    {
        $this->givenComposerInstall();
        mkdir($this->testDir . '/.mcp.json');
        $output = new BufferedOutput();

        $result = $this->install(['platform' => 'claude', '--mcp' => true], $output);

        self::assertSame(Command::INVALID, $result);
        self::assertDirectoryExists($this->testDir . '/.mcp.json');
        self::assertFileDoesNotExist($this->testDir . '/.claude/skills/phel-lang/SKILL.md');
        self::assertStringContainsString('Cannot edit .mcp.json: it is not a regular file', $output->fetch());
    }

    public function test_uninstall_keeps_a_phel_entry_the_user_had_before_unless_mcp_is_passed(): void
    {
        $this->givenComposerInstall();
        $original = "{\"mcpServers\": {\"phel\": {\"command\": \"php\", \"args\": [\"bin/phel\", \"mcp\"], \"env\": {\"X\": \"1\"}}}}\n";
        file_put_contents($this->testDir . '/.mcp.json', $original);

        $this->install(['platform' => 'claude', '--mcp' => true, '--no-docs' => true]);
        $installed = (string) file_get_contents($this->testDir . '/.mcp.json');
        $output = new BufferedOutput();
        $this->install(['platform' => 'claude', '--uninstall' => true, '--no-docs' => true], $output);

        self::assertSame($installed, file_get_contents($this->testDir . '/.mcp.json'));
        self::assertStringContainsString('Kept the phel MCP server in .mcp.json', $output->fetch());

        $this->install(['platform' => 'claude', '--uninstall' => true, '--no-docs' => true, '--mcp' => true]);
        self::assertSame("{\"mcpServers\": {}}\n", file_get_contents($this->testDir . '/.mcp.json'));
    }

    public function test_check_reports_a_recorded_entry_that_went_missing(): void
    {
        $this->givenComposerInstall();
        $this->install(['platform' => 'claude', '--mcp' => true]);

        $output = new BufferedOutput();
        self::assertSame(Command::SUCCESS, $this->install(['--check' => true], $output));
        self::assertMatchesRegularExpression('/claude\s+mcp ok\s+\.mcp\.json/', $output->fetch());

        file_put_contents($this->testDir . '/.mcp.json', '{"mcpServers": {}}');
        $output = new BufferedOutput();

        self::assertSame(Command::FAILURE, $this->install(['--check' => true], $output));
        self::assertStringContainsString('phel agent-install claude --mcp', $output->fetch());
    }

    public function test_check_ignores_a_phel_entry_it_did_not_install(): void
    {
        $this->givenComposerInstall();
        $this->install(['platform' => 'claude']);
        file_put_contents($this->testDir . '/.mcp.json', '{"mcpServers": {"phel": {"command": "elsewhere"}}}');

        $output = new BufferedOutput();

        self::assertSame(Command::SUCCESS, $this->install(['--check' => true], $output));
        self::assertStringNotContainsString('mcp', $output->fetch());
    }

    public function test_uninstall_of_one_platform_keeps_the_record_of_another(): void
    {
        $this->givenComposerInstall();
        $this->install(['--all' => true, '--mcp' => true]);

        $this->install(['platform' => 'claude', '--uninstall' => true]);
        self::assertFileDoesNotExist($this->testDir . '/.mcp.json');
        self::assertFileExists($this->testDir . '/.codex/config.toml');

        $this->install(['platform' => 'codex', '--uninstall' => true]);
        self::assertFileDoesNotExist($this->testDir . '/.codex/config.toml');
    }

    /**
     * @param array<string, mixed> $args
     */
    private function install(array $args, ?BufferedOutput $output = null): int
    {
        return new AgentInstallCommand()->run(new ArrayInput($args), $output ?? new BufferedOutput());
    }

    private function givenComposerInstall(): void
    {
        mkdir($this->testDir . '/vendor/bin', 0o755, true);
        touch($this->testDir . '/vendor/bin/phel');
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return json_decode((string) file_get_contents($this->testDir . '/.agents/.phel-agent-manifest.json'), true);
    }
}
