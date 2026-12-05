<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Agent;

use function array_keys;

/**
 * @internal
 */
final class AgentPlatformRegistry
{
    /** @var array<string, AgentPlatform> */
    private array $platforms;

    public function __construct()
    {
        $this->platforms = [
            'claude' => new AgentPlatform('claude', 'skills/claude/phel-lang/SKILL.md', '.claude/skills/phel-lang/SKILL.md', ['.claude'], new McpConfigTarget(
                '.mcp.json',
                new JsonMcpConfigEditor(),
                'Claude Code asks once before it starts a server from .mcp.json: run `claude` here and approve phel.',
            )),
            // Cursor's MCP docs list `type` as required for stdio (agnostic-ai
            // writes it too) and resolve ${workspaceFolder} in args, the one way
            // they document to name a project path (a command must be on PATH or
            // absolute), so the entry is `php ${workspaceFolder}/...`.
            'cursor' => new AgentPlatform('cursor', 'skills/cursor/phel.mdc', '.cursor/rules/phel.mdc', ['.cursor'], new McpConfigTarget(
                '.cursor/mcp.json',
                new JsonMcpConfigEditor('stdio'),
                'Enable phel under MCP in Cursor settings if it asks.',
                '${workspaceFolder}',
            )),
            'codex' => new AgentPlatform('codex', 'skills/codex/AGENTS.md', 'AGENTS.md', ['AGENTS.md', '.codex'], new McpConfigTarget(
                '.codex/config.toml',
                new TomlMcpConfigEditor(),
                'Codex reads .codex/config.toml only in a trusted project, and starts the server in the folder Codex runs in: trust this folder and start Codex here.',
            )),
            'gemini' => new AgentPlatform('gemini', 'skills/gemini/GEMINI.md', 'GEMINI.md', ['GEMINI.md', '.gemini']),
            'copilot' => new AgentPlatform('copilot', 'skills/copilot/copilot-instructions.md', '.github/copilot-instructions.md', ['.github/copilot-instructions.md']),
            'aider' => new AgentPlatform('aider', 'skills/aider/CONVENTIONS.md', 'CONVENTIONS.md', ['CONVENTIONS.md', '.aider.conf.yml']),
        ];
    }

    public function has(string $key): bool
    {
        return isset($this->platforms[$key]);
    }

    public function get(string $key): AgentPlatform
    {
        return $this->platforms[$key];
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->platforms);
    }

    /**
     * @return array<string, AgentPlatform>
     */
    public function all(): array
    {
        return $this->platforms;
    }
}
