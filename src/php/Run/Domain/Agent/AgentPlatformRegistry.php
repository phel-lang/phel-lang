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
            // https://code.claude.com/docs/en/mcp expands `${VAR:-default}` in
            // command and args, but CLAUDE_PROJECT_DIR "is set in the server's
            // environment, not in Claude Code's own environment", so in a
            // project .mcp.json `${CLAUDE_PROJECT_DIR:-.}` expands to `.`. The
            // script path therefore resolves from the folder Claude Code was
            // started in, before the server runs: the entry stays relative and
            // the docs say to start Claude Code from the project root.
            'claude' => new AgentPlatform('claude', 'skills/claude/phel-lang/SKILL.md', '.claude/skills/phel-lang/SKILL.md', ['.claude'], new McpConfigTarget(
                '.mcp.json',
                new JsonMcpConfigEditor(),
                'Claude Code asks once before it starts a server from .mcp.json: run `claude` here and approve phel.',
            )),
            // https://cursor.com/docs/context/mcp (stdio table): `type` is
            // required ("stdio"); `command` "Must be available on your system
            // path or contain its full path"; variables are resolved "in these
            // fields: command, args, env, url, and headers", with
            // ${workspaceFolder} the "project root (the folder that contains
            // .cursor/mcp.json)". No working directory is documented, so the
            // entry roots the script there and passes it on:
            // `php ${workspaceFolder}/vendor/bin/phel mcp --project-dir ${workspaceFolder}`.
            'cursor' => new AgentPlatform('cursor', 'skills/cursor/phel.mdc', '.cursor/rules/phel.mdc', ['.cursor'], new McpConfigTarget(
                '.cursor/mcp.json',
                new JsonMcpConfigEditor('stdio'),
                'Enable phel under MCP in Cursor settings if it asks.',
                '${workspaceFolder}',
            )),
            // https://developers.openai.com/codex/mcp: project `.codex/config.toml`
            // is read in trusted projects only, and `cwd` is optional with no
            // default stated. Without it, Codex starts the server in its runtime
            // working directory: "`fallback_cwd` is used when the MCP server
            // config omits `cwd`, so relative commands resolve from the caller's
            // runtime working directory"
            // (https://github.com/openai/codex/blob/582e5f8ff3e086b733c1cc86db690fb0cd30bae9/codex-rs/rmcp-client/src/stdio_server_launcher.rs#L327-L328,
            // fed `local_process_cwd()` in codex-rs/codex-mcp/src/rmcp_client.rs#L1672).
            // `cwd` is a plain path string (`LegacyAppPathString` in
            // codex-rs/config/src/mcp_types.rs#L407) and the docs name no
            // project-root variable, so a relative `cwd` adds nothing and an
            // absolute one would tie the committed file to one machine.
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
