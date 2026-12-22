<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\Command\Init;

use Iterator;
use Phel\Run\Domain\Init\PhelLauncher;
use Phel\Run\Infrastructure\Command\InitCommand;
use Phel\Shared\VersionFinder;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function json_decode;
use function ltrim;
use function strstr;

use const JSON_THROW_ON_ERROR;

final class InitCommandTest extends TestCase
{
    use RemoveDirTrait;

    private string $testDir;

    protected function setUp(): void
    {
        $this->testDir = sys_get_temp_dir() . '/phel-init-test-' . uniqid();
        mkdir($this->testDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->testDir);
    }

    public function test_creates_flat_layout_structure_by_default(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertDirectoryExists($this->testDir . '/src');
        self::assertDirectoryExists($this->testDir . '/tests');
        self::assertDirectoryExists($this->testDir . '/out');
        self::assertDirectoryDoesNotExist($this->testDir . '/src/phel');
        self::assertFileExists($this->testDir . '/phel-config.php');
        self::assertFileExists($this->testDir . '/src/main.phel');
        self::assertFileExists($this->testDir . '/tests/main_test.phel');
        self::assertFileExists($this->testDir . '/.gitignore');
    }

    public function test_writes_a_composer_json_requiring_the_running_version(): void
    {
        chdir($this->testDir);
        $result = new InitCommand()->run(new ArrayInput(['project-name' => 'my-app']), new BufferedOutput());

        self::assertSame(Command::SUCCESS, $result);
        $composer = json_decode((string) file_get_contents($this->testDir . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(
            ['phel-lang/phel-lang' => '^' . ltrim(VersionFinder::LATEST_VERSION, 'v')],
            $composer['require'] ?? null,
        );
    }

    public function test_from_a_phar_writes_no_composer_json(): void
    {
        chdir($this->testDir);
        $output = new BufferedOutput();

        $result = $this->pharInitCommand()->run(new ArrayInput(['project-name' => 'my-app']), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileDoesNotExist($this->testDir . '/composer.json');
        self::assertStringNotContainsString('composer.json', $output->fetch());
    }

    public function test_from_a_phar_next_steps_run_the_phar(): void
    {
        chdir($this->testDir);
        $output = new BufferedOutput();

        $this->pharInitCommand()->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $text = $output->fetch();
        self::assertStringContainsString('php phel.phar run src/main.phel', $text);
        self::assertStringContainsString('php phel.phar test', $text);
        self::assertStringContainsString('php phel.phar repl', $text);
        self::assertStringContainsString('php phel.phar build', $text);
        self::assertStringContainsString('composer require', $text);
        self::assertStringNotContainsString('composer install', $text);
        self::assertStringNotContainsString('vendor/bin/phel', $text);
        self::assertStringNotContainsString('phel completion', $text);
    }

    public function test_from_a_phar_on_the_path_next_steps_use_its_name_and_offer_completion(): void
    {
        chdir($this->testDir);
        $bin = $this->testDir . '/bin';
        mkdir($bin);
        touch($bin . '/phel');
        chmod($bin . '/phel', 0755);
        $output = new BufferedOutput();

        new InitCommand(launcher: PhelLauncher::fromPharPath($bin . '/phel', $bin))->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $text = $output->fetch();
        self::assertStringContainsString('phel run src/main.phel', $text);
        self::assertStringContainsString('php out/index.php', $text);
        self::assertStringNotContainsString('php ', str_replace('php out/index.php', '', $text));
        self::assertStringContainsString('phel completion', $text);
    }

    public function test_from_a_phar_dry_run_lists_no_composer_json(): void
    {
        chdir($this->testDir);
        $output = new BufferedOutput();

        $this->pharInitCommand()->run(new ArrayInput(['project-name' => 'my-app', '--dry-run' => true]), $output);

        self::assertStringNotContainsString('composer.json', $output->fetch());
    }

    public function test_composer_next_steps_are_unchanged(): void
    {
        chdir($this->testDir);
        $output = new BufferedOutput();

        new InitCommand()->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $text = $output->fetch();
        self::assertStringContainsString('composer install', $text);
        self::assertStringContainsString('./vendor/bin/phel run src/main.phel', $text);
        self::assertStringNotContainsString('phel.phar', $text);
    }

    public function test_keeps_an_existing_composer_json_even_with_force(): void
    {
        chdir($this->testDir);
        file_put_contents($this->testDir . '/composer.json', '{"name": "me/app"}');
        $output = new BufferedOutput();

        new InitCommand()->run(new ArrayInput(['project-name' => 'my-app', '--force' => true]), $output);

        self::assertSame('{"name": "me/app"}', file_get_contents($this->testDir . '/composer.json'));
        self::assertStringContainsString('composer.json already exists, keeping it', $output->fetch());
    }

    public function test_creates_nested_layout_structure(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--nested' => true,
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertDirectoryExists($this->testDir . '/src/phel');
        self::assertDirectoryExists($this->testDir . '/tests/phel');
        self::assertFileExists($this->testDir . '/src/phel/main.phel');
        self::assertFileExists($this->testDir . '/tests/phel/main_test.phel');
    }

    public function test_creates_minimal_root_layout_structure(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'sandbox',
            '--minimal' => true,
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertDirectoryDoesNotExist($this->testDir . '/src');
        self::assertDirectoryDoesNotExist($this->testDir . '/tests');
        self::assertDirectoryDoesNotExist($this->testDir . '/out');
        self::assertFileExists($this->testDir . '/phel-config.php');
        self::assertFileExists($this->testDir . '/main.phel');
        self::assertFileExists($this->testDir . '/main_test.phel');
        self::assertFileExists($this->testDir . '/.gitignore');
    }

    public function test_minimal_config_uses_root_layout(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'sandbox',
            '--minimal' => true,
        ]), $output);

        $configContent = (string) file_get_contents($this->testDir . '/phel-config.php');

        self::assertStringContainsString('PhelConfig::forProject(ProjectLayout::Root)', $configContent);
        self::assertStringContainsString("->withMainPhelNamespace('sandbox.main')", $configContent);
    }

    public function test_minimal_main_file_uses_main_namespace(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'sandbox',
            '--minimal' => true,
        ]), $output);

        $mainContent = (string) file_get_contents($this->testDir . '/main.phel');

        self::assertStringContainsString('(ns sandbox.main)', $mainContent);
        self::assertStringContainsString('(defn greet [who]', $mainContent);
    }

    public function test_minimal_test_file_references_main_namespace(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'sandbox',
            '--minimal' => true,
        ]), $output);

        $testContent = (string) file_get_contents($this->testDir . '/main_test.phel');

        self::assertStringContainsString('(ns sandbox.main-test', $testContent);
        self::assertStringContainsString('sandbox.main :refer [greet]', $testContent);
        self::assertStringContainsString('deftest test-greet', $testContent);
    }

    public function test_minimal_gitignore_omits_phel_generated(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'sandbox',
            '--minimal' => true,
        ]), $output);

        $gitignoreContent = (string) file_get_contents($this->testDir . '/.gitignore');

        self::assertStringNotContainsString('/src/PhelGenerated/', $gitignoreContent);
        self::assertStringContainsString('/vendor/', $gitignoreContent);
    }

    public function test_no_tests_option_skips_test_file(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--no-tests' => true,
        ]), $output);

        self::assertFileDoesNotExist($this->testDir . '/tests/main_test.phel');
        self::assertFileExists($this->testDir . '/src/main.phel');
    }

    public function test_no_tests_output_omits_test_step(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--no-tests' => true,
        ]), $output);

        $outputContent = $output->fetch();

        self::assertStringNotContainsString('phel test', $outputContent);
        self::assertStringContainsString('phel run', $outputContent);
    }

    public function test_generated_config_is_minimal(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $configContent = (string) file_get_contents($this->testDir . '/phel-config.php');

        self::assertStringContainsString('use Phel\\Config\\PhelConfig;', $configContent);
        self::assertStringContainsString('use Phel\\Config\\ProjectLayout;', $configContent);
        self::assertStringContainsString('PhelConfig::forProject(ProjectLayout::Flat)', $configContent);
        self::assertStringContainsString("->withMainPhelNamespace('myapp.main')", $configContent);
        // New projects ship -O2 as an active chained call, not the commented hint (#2631).
        self::assertStringContainsString("->withMainPhelNamespace('myapp.main')\n    ->withOptimizationLevel(2);", $configContent);
    }

    public function test_generated_config_uses_nested_layout(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'test-project',
            '--nested' => true,
        ]), $output);

        $configContent = (string) file_get_contents($this->testDir . '/phel-config.php');

        self::assertStringContainsString('PhelConfig::forProject(ProjectLayout::Nested)', $configContent);
        self::assertStringContainsString("->withMainPhelNamespace('testproject.main')", $configContent);
    }

    public function test_generated_main_file_contains_namespace(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $mainContent = file_get_contents($this->testDir . '/src/main.phel');

        self::assertStringContainsString('(ns myapp.main)', (string) $mainContent);
        self::assertStringContainsString('(defn main []', (string) $mainContent);
        self::assertStringContainsString('greet', (string) $mainContent);
    }

    public function test_skips_existing_config_file(): void
    {
        $existingConfig = '<?php return [];';
        file_put_contents($this->testDir . '/phel-config.php', $existingConfig);

        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $configContent = file_get_contents($this->testDir . '/phel-config.php');

        self::assertSame($existingConfig, $configContent);
        self::assertStringContainsString('already exists', $output->fetch());
    }

    public function test_skips_existing_main_file(): void
    {
        mkdir($this->testDir . '/src', 0755, true);
        $existingMain = '(ns existing)';
        file_put_contents($this->testDir . '/src/main.phel', $existingMain);

        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $mainContent = file_get_contents($this->testDir . '/src/main.phel');

        self::assertSame($existingMain, $mainContent);
    }

    public function test_default_project_name_is_app(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([]), $output);

        $configContent = (string) file_get_contents($this->testDir . '/phel-config.php');
        self::assertStringContainsString('PhelConfig::forProject(ProjectLayout::Flat)', $configContent);
        self::assertStringContainsString("->withMainPhelNamespace('app.main')", $configContent);

        $mainContent = file_get_contents($this->testDir . '/src/main.phel');
        self::assertStringContainsString('(ns app.main)', (string) $mainContent);
    }

    public function test_namespace_conversion_removes_hyphens(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-cool-app']), $output);

        $mainContent = file_get_contents($this->testDir . '/src/main.phel');

        self::assertStringContainsString('(ns mycoolapp.main)', (string) $mainContent);
    }

    public function test_gitignore_contains_standard_entries(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $gitignoreContent = file_get_contents($this->testDir . '/.gitignore');

        self::assertStringContainsString('/vendor/', (string) $gitignoreContent);
        self::assertStringContainsString('/out/', (string) $gitignoreContent);
        self::assertStringContainsString('/src/PhelGenerated/', (string) $gitignoreContent);
        self::assertStringContainsString('phel-config-local.php', (string) $gitignoreContent);
    }

    public function test_output_shows_next_steps(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $outputContent = $output->fetch();

        self::assertStringContainsString('Phel project initialized successfully', $outputContent);
        self::assertStringContainsString('phel run', $outputContent);
        self::assertStringContainsString('phel test', $outputContent);
        self::assertStringContainsString('phel repl', $outputContent);
        self::assertStringContainsString('phel build', $outputContent);
        self::assertStringContainsString('phel completion', $outputContent);
    }

    public function test_does_not_show_message_for_existing_gitignore(): void
    {
        file_put_contents($this->testDir . '/.gitignore', '*.log');

        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        $outputContent = $output->fetch();

        // Should not mention .gitignore since skipExistsMessage is true
        self::assertStringNotContainsString('.gitignore already exists', $outputContent);
    }

    public function test_dry_run_does_not_create_files(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--dry-run' => true,
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileDoesNotExist($this->testDir . '/phel-config.php');
        self::assertDirectoryDoesNotExist($this->testDir . '/src');

        $outputContent = $output->fetch();

        self::assertStringContainsString('Dry run mode', $outputContent);
        self::assertStringContainsString('[DRY-RUN] Would create', $outputContent);
    }

    public function test_force_overwrites_existing_files(): void
    {
        $existingConfig = '<?php return [];';
        mkdir($this->testDir . '/src', 0755, true);
        file_put_contents($this->testDir . '/phel-config.php', $existingConfig);

        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--force' => true,
        ]), $output);

        $configContent = file_get_contents($this->testDir . '/phel-config.php');

        self::assertNotSame($existingConfig, $configContent);
        self::assertStringContainsString('PhelConfig::forProject', (string) $configContent);
        self::assertStringContainsString('Overwrote', $output->fetch());
    }

    public function test_skipping_message_mentions_force_option(): void
    {
        file_put_contents($this->testDir . '/phel-config.php', '<?php return [];');

        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput(['project-name' => 'my-app']), $output);

        self::assertStringContainsString('use --force to overwrite', $output->fetch());
    }

    public function test_no_gitignore_option_skips_gitignore(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $command->run(new ArrayInput([
            'project-name' => 'my-app',
            '--no-gitignore' => true,
        ]), $output);

        self::assertFileDoesNotExist($this->testDir . '/.gitignore');
        self::assertFileExists($this->testDir . '/phel-config.php');
    }

    public function test_lists_templates(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput(['--list-templates' => true]), $output);

        self::assertSame(Command::SUCCESS, $result);
        $text = $output->fetch();
        self::assertStringContainsString('http-json-api', $text);
        self::assertStringContainsString('todo-app', $text);
        self::assertStringContainsString('cli-wordcount', $text);
        self::assertDirectoryDoesNotExist($this->testDir . '/src');
    }

    public function test_scaffolds_template_with_renamed_namespaces(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'http-json-api',
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileExists($this->testDir . '/src/entry.phel');
        self::assertFileExists($this->testDir . '/public/index.php');
        self::assertFileExists($this->testDir . '/composer.json');

        $entry = (string) file_get_contents($this->testDir . '/src/entry.phel');
        self::assertStringContainsString('(ns my-api.entry', $entry);
        self::assertStringNotContainsString('http-json-api', $entry);

        $composer = (string) file_get_contents($this->testDir . '/composer.json');
        self::assertStringContainsString('my-api', $composer);

        $index = (string) file_get_contents($this->testDir . '/public/index.php');
        self::assertStringContainsString("'my-api.entry'", $index);
    }

    public function test_a_template_from_the_phar_prints_commands_that_run_with_it(): void
    {
        $output = new BufferedOutput();

        chdir($this->testDir);
        $this->pharInitCommand()->run(new ArrayInput(['project-name' => 'my-api', '--template' => 'http-json-api']), $output);

        $text = (string) strstr($output->fetch(), 'Next steps:');
        self::assertStringContainsString('php phel.phar test', $text);
        self::assertStringContainsString('php phel.phar build', $text);
        self::assertStringContainsString('composer install', $text);
        self::assertStringNotContainsString('vendor/bin/phel', $text);
    }

    /**
     * @return Iterator<int<0, max>, array{string, string}>
     */
    public static function templateProvider(): Iterator
    {
        yield ['http-json-api', 'src/entry.phel'];
        yield ['todo-app', 'src/store.phel'];
        yield ['cli-wordcount', 'src/counts.phel'];
    }

    #[DataProvider('templateProvider')]
    public function test_scaffolds_each_template(string $template, string $markerFile): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'proj',
            '--template' => $template,
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileExists($this->testDir . '/' . $markerFile);
        self::assertFileExists($this->testDir . '/composer.json');
    }

    public function test_unknown_template_exits_2_and_lists_options(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'does-not-exist',
        ]), $output);

        self::assertSame(Command::INVALID, $result);
        $text = $output->fetch();
        self::assertStringContainsString('Unknown template', $text);
        self::assertStringContainsString('http-json-api', $text);
        self::assertFileDoesNotExist($this->testDir . '/composer.json');
    }

    public function test_dry_run_template_creates_no_files(): void
    {
        $command = new InitCommand();
        $output = new BufferedOutput();

        chdir($this->testDir);
        $result = $command->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'cli-wordcount',
            '--dry-run' => true,
        ]), $output);

        self::assertSame(Command::SUCCESS, $result);
        self::assertFileDoesNotExist($this->testDir . '/composer.json');
        self::assertFileDoesNotExist($this->testDir . '/src/counts.phel');
        self::assertStringContainsString('[DRY-RUN]', $output->fetch());
    }

    public function test_force_overwrites_scaffolded_template_files(): void
    {
        chdir($this->testDir);

        $first = new InitCommand();
        $first->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'cli-wordcount',
        ]), new BufferedOutput());

        file_put_contents($this->testDir . '/composer.json', 'tampered');

        $skipOutput = new BufferedOutput();
        new InitCommand()->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'cli-wordcount',
        ]), $skipOutput);
        self::assertSame('tampered', file_get_contents($this->testDir . '/composer.json'));
        self::assertStringContainsString('already exists', $skipOutput->fetch());

        new InitCommand()->run(new ArrayInput([
            'project-name' => 'my-api',
            '--template' => 'cli-wordcount',
            '--force' => true,
        ]), new BufferedOutput());
        self::assertStringContainsString('phel-examples/my-api', (string) file_get_contents($this->testDir . '/composer.json'));
    }

    private function pharInitCommand(): InitCommand
    {
        return new InitCommand(launcher: PhelLauncher::fromPharPath($this->testDir . '/phel.phar'));
    }
}
