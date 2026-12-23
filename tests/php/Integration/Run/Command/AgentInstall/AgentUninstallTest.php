<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\AgentInstall;

use Phel\Run\Infrastructure\Command\AgentInstallCommand;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function dirname;

/**
 * An uninstall takes away what an install wrote and nothing else, whatever the
 * project held before, whatever its owner changed since, and whatever a record
 * or a link that came with the repository says.
 */
final class AgentUninstallTest extends TestCase
{
    use RemoveDirTrait;

    private const string MANIFEST = '.agents/.phel-agent-manifest.json';

    private string $root;

    private string $project;

    private string $originalCwd;

    protected function setUp(): void
    {
        $this->originalCwd = (string) getcwd();
        $this->root = realpath(sys_get_temp_dir()) . '/phel-agent-uninstall-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/project', 0o755, true);
        chdir($this->root . '/project');
        $this->project = (string) getcwd();
    }

    protected function tearDown(): void
    {
        chdir($this->originalCwd);
        $this->removeDir($this->root);
    }

    public function test_a_project_is_as_before_after_install_and_uninstall(): void
    {
        $this->write('AGENTS.md', "# Rules of this project\n");
        $this->write('src/main.phel', '(ns app.main)');
        $before = $this->files();

        $this->agentInstall('--all', '--mcp');
        self::assertNotSame($before, $this->files());
        $this->agentInstall('--all', '--uninstall');

        self::assertSame($before, $this->files());
    }

    public function test_a_second_install_keeps_the_backup_of_the_first(): void
    {
        $this->write('AGENTS.md', "# Rules of this project\n");
        $before = $this->files();

        $this->agentInstall('codex');
        $this->agentInstall('codex');
        $this->agentInstall('codex', '--uninstall');

        self::assertSame($before, $this->files());
    }

    /**
     * 1.0.0 and older put their own file aside whenever they ran again.
     */
    public function test_a_backup_of_phels_own_file_is_not_brought_back(): void
    {
        $skill = (string) file_get_contents(__DIR__ . '/Fixtures/codex-skill-of-1.0.0.txt');
        $this->write('AGENTS.md', $skill);
        $this->write('AGENTS.md.pre-phel.bak', $skill);

        $this->agentInstall('codex');
        $this->agentInstall('codex', '--uninstall');

        self::assertSame([], $this->files());
    }

    public function test_every_backup_that_stays_is_named(): void
    {
        $this->write('AGENTS.md', "# Rules of this project\n");
        $this->agentInstall('codex');
        $this->write('AGENTS.md', 'edited');
        $this->agentInstall('codex');
        $note = 'An earlier version stays in ' . $this->project . '/AGENTS.md.pre-phel.bak.1';

        self::assertStringContainsString($note, $this->agentInstall('codex', '--uninstall'));
        self::assertSame(['AGENTS.md' => "# Rules of this project\n", 'AGENTS.md.pre-phel.bak.1' => 'edited'], $this->files());

        unlink('AGENTS.md');
        self::assertStringContainsString($note, $this->agentInstall('codex', '--uninstall'));
    }

    public function test_docs_the_install_left_alone_stay_and_are_counted(): void
    {
        $this->write('.agents/RULES.md', 'my own rules');
        $this->write('.agents/skills/other/SKILL.md', 'from another tool');
        $before = $this->files();

        $this->agentInstall('claude');
        $output = $this->agentInstall('claude', '--uninstall');

        self::assertSame($before, $this->files());
        self::assertStringContainsString('Kept 2 other file(s) in ' . $this->project . '/.agents: no install recorded them.', $output);
    }

    public function test_the_docs_stay_while_another_platform_needs_them(): void
    {
        $this->agentInstall('codex');
        $this->agentInstall('cursor');

        $output = $this->agentInstall('codex', '--uninstall');
        self::assertFileDoesNotExist('AGENTS.md');
        self::assertFileExists('.agents/RULES.md');
        self::assertStringContainsString('Kept the docs in .agents/ for the other skill files: cursor.', $output);

        $this->agentInstall('cursor', '--uninstall');
        self::assertSame([], $this->files());
    }

    public function test_what_the_user_changed_since_stays_and_is_named(): void
    {
        $this->agentInstall('codex');
        $this->write('.agents/RULES.md', 'edited');
        $this->write('AGENTS.md', $this->read('AGENTS.md') . "\n## Rules of the team\n");
        $edited = $this->read('AGENTS.md');

        $output = $this->agentInstall('codex', '--uninstall');

        self::assertSame(['.agents/RULES.md' => 'edited', 'AGENTS.md' => $edited], $this->files());
        self::assertStringContainsString('changed since the install: RULES.md', $output);
        self::assertStringContainsString('AGENTS.md: it has changed since the install, or Phel did not write it', $output);
    }

    public function test_a_kept_file_names_the_one_from_before_the_install(): void
    {
        $this->write('AGENTS.md', "# Rules of this project\n");
        $this->agentInstall('codex');
        $this->write('AGENTS.md', 'edited');

        $output = $this->agentInstall('codex', '--uninstall');

        self::assertSame(['AGENTS.md' => 'edited', 'AGENTS.md.pre-phel.bak' => "# Rules of this project\n"], $this->files());
        self::assertStringContainsString('An earlier version stays in ' . $this->project . '/AGENTS.md.pre-phel.bak', $output);
    }

    /**
     * Both skills start with `---`, as every file with front matter does.
     */
    #[DataProvider('provideSkillFilesWithFrontMatter')]
    public function test_a_skill_file_the_project_wrote_stays(string $platform, string $file): void
    {
        $this->write($file, "---\nname: our-own\n---\nOur own rules\n");
        $before = $this->files();

        $this->agentInstall($platform, '--uninstall');

        self::assertSame($before, $this->files());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSkillFilesWithFrontMatter(): iterable
    {
        yield 'claude' => ['claude', '.claude/skills/phel-lang/SKILL.md'];
        yield 'cursor' => ['cursor', '.cursor/rules/phel.mdc'];
    }

    public function test_the_skill_of_a_release_that_kept_no_record_goes(): void
    {
        $this->write('AGENTS.md', (string) file_get_contents(__DIR__ . '/Fixtures/codex-skill-of-1.0.0.txt'));

        $this->agentInstall('codex');
        self::assertFileDoesNotExist('AGENTS.md.pre-phel.bak');
        $this->agentInstall('codex', '--uninstall');

        self::assertSame([], $this->files());
    }

    public function test_the_skill_of_a_later_release_goes_by_its_record(): void
    {
        $this->agentInstall('codex');
        $this->write('AGENTS.md', 'text of a later release');
        $manifest = json_decode($this->read(self::MANIFEST), true);
        $manifest['skills']['AGENTS.md'] = hash('xxh128', $this->read('AGENTS.md'));
        $this->write(self::MANIFEST, (string) json_encode($manifest));

        $this->agentInstall('codex', '--uninstall');

        self::assertSame([], $this->files());
    }

    /**
     * An install must not write through the link, and an uninstall brings it back.
     */
    #[DataProvider('provideLinkTargets')]
    public function test_a_linked_skill_file_is_put_aside(string $target): void
    {
        file_put_contents($this->root . '/outside.txt', 'mine');
        $this->write('CLAUDE.md', "# Rules of this project\n");
        $this->link($target, 'AGENTS.md');
        $link = readlink('AGENTS.md');
        $before = $this->files();

        $this->agentInstall('codex');
        self::assertStringContainsString('Phel', $this->read('AGENTS.md'));
        self::assertSame("# Rules of this project\n", $this->read('CLAUDE.md'));
        self::assertSame('mine', file_get_contents($this->root . '/outside.txt'));
        self::assertFileDoesNotExist($this->root . '/missing.txt');

        $this->agentInstall('codex', '--uninstall');
        self::assertSame($link, readlink('AGENTS.md'));
        self::assertSame($before, $this->files());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLinkTargets(): iterable
    {
        yield 'another file of the project' => ['CLAUDE.md'];
        yield 'a file outside' => ['../outside.txt'];
        yield 'a missing file' => ['../missing.txt'];
    }

    public function test_only_folders_the_uninstall_emptied_go(): void
    {
        $this->agentInstall('claude');
        mkdir('.agents/empty/deep', 0o755, true);

        $this->agentInstall('claude', '--uninstall');

        self::assertDirectoryExists('.agents/empty/deep');
        self::assertDirectoryDoesNotExist('.agents/tasks');
    }

    #[DataProvider('provideCraftedPaths')]
    public function test_a_crafted_record_removes_nothing_outside(string $path): void
    {
        file_put_contents($this->root . '/outside.txt', 'mine');
        $this->record([$path => hash('xxh128', 'mine')]);

        self::assertStringNotContainsString('Exception', $this->agentInstall('claude', '--uninstall'));

        self::assertSame('mine', file_get_contents($this->root . '/outside.txt'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCraftedPaths(): iterable
    {
        yield 'parent folder' => ['../../outside.txt'];
        yield 'parent folder behind another one' => ['tasks/../../../outside.txt'];
        yield 'null byte' => ["../../outside.txt\0"];
    }

    /**
     * Even `{}` as the record made it remove every empty folder, some of git's
     * among them.
     */
    public function test_a_link_to_the_project_itself_removes_nothing(): void
    {
        $this->write('.env', 'secret');
        mkdir('.git/refs/tags', 0o755, true);
        $this->link('.', '.agents');
        $this->write('.phel-agent-manifest.json', (string) json_encode(['version' => '1.0.0', 'files' => ['.env' => hash('xxh128', 'secret')]]));

        $this->agentInstall('claude', '--uninstall');

        self::assertFileExists('.env');
        self::assertDirectoryExists('.git/refs/tags');
    }

    #[DataProvider('provideForce')]
    public function test_an_install_writes_through_no_link(string ...$force): void
    {
        file_put_contents($this->root . '/outside.txt', 'mine');
        $this->write('AGENTS.md', 'text of the repository');
        $this->link('../outside.txt', 'AGENTS.md.pre-phel.bak');
        mkdir('.agents');
        $this->link('../../outside.txt', self::MANIFEST);
        $this->link('../../missing.txt', '.agents/RULES.md');
        $this->link('../..', '.agents/tasks');

        $this->agentInstall('codex', ...$force);

        self::assertSame('mine', file_get_contents($this->root . '/outside.txt'));
        self::assertSame(['.', '..', 'outside.txt', 'project'], scandir($this->root));
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function provideForce(): iterable
    {
        yield 'plain' => [];
        yield 'forced' => ['--force'];
    }

    public function test_an_install_that_cannot_keep_its_record_changes_nothing(): void
    {
        $this->write('.agents', 'a file, not a folder');
        $this->write('AGENTS.md', 'mine');
        $before = $this->files();
        $message = '';

        try {
            $this->agentInstall('codex', '--no-docs');
        } catch (RuntimeException $runtimeException) {
            $message = $runtimeException->getMessage();
        }

        self::assertSame('Cannot create directory: ' . $this->project . '/.agents', $message);
        self::assertSame($before, $this->files());
    }

    public function test_a_dry_run_of_an_install_names_the_backup(): void
    {
        $this->write('AGENTS.md', 'mine');

        $output = $this->agentInstall('codex', '--dry-run');

        self::assertStringContainsString('[dry-run] Backed up existing -> ' . $this->project . '/AGENTS.md.pre-phel.bak', $output);
        self::assertSame(['AGENTS.md' => 'mine'], $this->files());
    }

    #[DataProvider('provideToolConfigs')]
    public function test_a_plain_uninstall_leaves_a_tool_config_outside_the_project_alone(string $config): void
    {
        file_put_contents($this->root . '/shared.json', $config);
        $this->link('../shared.json', '.mcp.json');
        $this->record([], ['.mcp.json' => ['createdFile' => true, 'createdContainer' => true, 'createdDirectory' => false, 'createdEntry' => true]]);

        $output = $this->agentInstall('claude', '--uninstall');

        self::assertSame($config, file_get_contents($this->root . '/shared.json'));
        self::assertStringContainsString('Kept .mcp.json as it is: a link puts it outside this project.', $output);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideToolConfigs(): iterable
    {
        yield 'with a phel server' => ['{"mcpServers": {"phel": {"command": "php", "args": ["vendor/bin/phel", "mcp"]}}}'];
        yield 'that nobody can read' => ['{"mcpServers": '];
    }

    public function test_a_record_that_names_a_file_twice_is_no_reason_to_stop(): void
    {
        $this->write('.agents/a.md', 'text');
        $this->record(['a.md' => hash('xxh128', 'text'), './a.md' => hash('xxh128', 'text')]);

        $this->agentInstall('claude', '--uninstall');

        self::assertSame([], $this->files());
    }

    public function test_a_broken_original_in_the_record_does_not_stop_the_uninstall(): void
    {
        $this->agentInstall('claude', '--mcp');
        $manifest = json_decode($this->read(self::MANIFEST), true);
        $manifest['mcp']['.mcp.json']['emptyOriginal'] = 'not json';
        $this->write(self::MANIFEST, (string) json_encode($manifest));

        $this->agentInstall('claude', '--uninstall');

        self::assertSame([], $this->files());
    }

    public function test_a_linked_agents_folder_is_no_reason_to_stop(): void
    {
        mkdir($this->root . '/shared');
        $this->link('../shared', '.agents');

        $this->agentInstall('claude', '--mcp', '--no-docs');
        $this->agentInstall('claude', '--uninstall');

        self::assertSame(['.', '..'], scandir($this->root . '/shared'));
        self::assertTrue(is_link('.agents'));
    }

    /**
     * @param list<string> $install
     */
    #[DataProvider('provideInstalls')]
    public function test_a_dry_run_says_what_the_uninstall_does(array $install, string $uninstall = '--all'): void
    {
        $this->write('.agents/skills/other/SKILL.md', 'from another tool');
        $this->write('GEMINI.md', "# Rules of this project\n");
        $this->agentInstall(...$install);
        $this->write('.agents/notes.md', 'mine');
        $before = $this->files();

        $dryRun = $this->agentInstall($uninstall, '--uninstall', '--dry-run');
        self::assertSame($before, $this->files());

        self::assertSame($this->agentInstall($uninstall, '--uninstall'), str_replace('[dry-run] ', '', $dryRun));
    }

    /**
     * @return iterable<string, array{0: list<string>, 1?: string}>
     */
    public static function provideInstalls(): iterable
    {
        yield 'everything' => [['--all', '--mcp']];
        yield 'without docs' => [['claude', '--mcp', '--no-docs']];
        yield 'one platform' => [['codex']];
        yield 'one of several platforms' => [['--all'], 'claude'];
    }

    private function agentInstall(string ...$arguments): string
    {
        $input = [];
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--')) {
                $input[$argument] = true;
            } else {
                $input['platform'] = $argument;
            }
        }

        $output = new BufferedOutput();
        self::assertSame(Command::SUCCESS, new AgentInstallCommand()->run(new ArrayInput($input), $output));

        return $output->fetch();
    }

    /**
     * @param array<string, string>              $files
     * @param array<string, array<string, bool>> $mcp
     */
    private function record(array $files, array $mcp = []): void
    {
        $this->write(self::MANIFEST, (string) json_encode(['version' => '1.0.0', 'files' => $files, 'mcp' => $mcp]));
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('This system does not let the test create a link');
        }
    }

    private function write(string $path, string $contents): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, $contents);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($path);
    }

    /**
     * @return array<string, string> contents by path, sorted; a link counts as what it points to
     */
    private function files(string $directory = '.'): array
    {
        $files = [];
        foreach (array_diff((array) scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $files += $this->files($path);
            } elseif (is_file($path)) {
                $files[substr($path, 2)] = $this->read($path);
            }
        }

        ksort($files);

        return $files;
    }
}
