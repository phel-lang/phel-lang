<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Application\Agent;

use Phel\Run\Application\Agent\McpServerLauncher;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function implode;
use function sprintf;

/**
 * `resources/agents/agent-pack/` is the agnostic-ai pack for the tools
 * `agent-install --mcp` does not write. Both must register the same server.
 */
final class AgentPackTest extends TestCase
{
    private const string PACK = '/resources/agents/agent-pack';

    public function test_the_pack_server_has_the_command_candidates_the_native_writers_use(): void
    {
        $lines = ['command-candidates:'];
        foreach (McpServerLauncher::CANDIDATES as $candidate) {
            $lines[] = sprintf('  - command: %s', $candidate['command']);
            $lines[] = sprintf('    args: [%s]', implode(', ', $candidate['args']));
            $lines[] = sprintf('    when-exists: %s', $candidate['when-exists']);
        }

        $spec = (string) file_get_contents($this->root() . self::PACK . '/mcps/phel.yaml');

        self::assertStringContainsString("name: phel\n", $spec);
        self::assertStringContainsString("type: stdio\n", $spec);
        self::assertStringEndsWith(implode("\n", $lines) . "\n", $spec);
    }

    /**
     * One skill text whichever way it is installed. It reads `.agents/` and
     * falls back to `vendor/`, so it also works where only the pack ran.
     */
    public function test_the_pack_skill_is_the_claude_skill_byte_for_byte(): void
    {
        self::assertFileEquals(
            $this->root() . '/resources/agents/skills/claude/phel-lang/SKILL.md',
            $this->root() . self::PACK . '/skills/phel-lang/SKILL.md',
        );
    }

    private function root(): string
    {
        return dirname(__DIR__, 6);
    }
}
