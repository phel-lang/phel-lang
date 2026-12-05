<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Agent;

use Phel\Run\Application\Agent\McpServerLauncher;
use Phel\Run\Domain\Agent\McpServerEntry;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

final class McpServerLauncherTest extends TestCase
{
    use RemoveDirTrait;

    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/phel-mcp-launcher-' . uniqid();
        mkdir($this->projectRoot, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->projectRoot);
    }

    public function test_a_composer_install_runs_the_vendor_binary(): void
    {
        mkdir($this->projectRoot . '/vendor/bin', 0o755, true);
        touch($this->projectRoot . '/vendor/bin/phel');
        touch($this->projectRoot . '/phel.phar');

        self::assertEquals(new McpServerEntry('php', ['vendor/bin/phel', 'mcp']), new McpServerLauncher('/elsewhere/phel')->resolve($this->projectRoot));
    }

    public function test_a_phar_in_the_project_runs_through_php(): void
    {
        touch($this->projectRoot . '/phel.phar');

        self::assertEquals(new McpServerEntry('php', ['phel.phar', 'mcp']), new McpServerLauncher('/elsewhere/phel')->resolve($this->projectRoot));
    }

    public function test_otherwise_the_running_binary_relative_to_the_project_when_inside_it(): void
    {
        mkdir($this->projectRoot . '/bin');
        touch($this->projectRoot . '/bin/phel');

        self::assertEquals(
            new McpServerEntry('php', ['bin/phel', 'mcp']),
            new McpServerLauncher($this->projectRoot . '/bin/phel')->resolve($this->projectRoot),
        );
        $elsewhere = new McpServerLauncher('/elsewhere/phel')->resolve($this->projectRoot);
        self::assertEquals(new McpServerEntry('php', ['/elsewhere/phel', 'mcp']), $elsewhere);
        self::assertTrue($elsewhere->isMachineSpecific());
    }

    public function test_a_running_phar_in_a_subfolder_stays_relative(): void
    {
        mkdir($this->projectRoot . '/tools');
        touch($this->projectRoot . '/tools/phel.phar');

        $entry = new McpServerLauncher($this->projectRoot . '/tools/phel.phar')->resolve($this->projectRoot);

        self::assertEquals(new McpServerEntry('php', ['tools/phel.phar', 'mcp']), $entry);
        self::assertFalse($entry->isMachineSpecific());
    }

    public function test_rooting_prefixes_only_a_relative_script_path(): void
    {
        self::assertEquals(
            new McpServerEntry('php', ['${workspaceFolder}/vendor/bin/phel', 'mcp', '--project-dir', '${workspaceFolder}']),
            new McpServerEntry('php', ['vendor/bin/phel', 'mcp'])->rootedAt('${workspaceFolder}'),
        );
        self::assertEquals(
            new McpServerEntry('php', ['/opt/phel', 'mcp', '--project-dir', '${workspaceFolder}']),
            new McpServerEntry('php', ['/opt/phel', 'mcp'])->rootedAt('${workspaceFolder}'),
        );
    }
}
