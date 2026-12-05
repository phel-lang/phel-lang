<?php

declare(strict_types=1);

namespace Phel\Run\Application\Agent;

use Phel\Run\Domain\Agent\McpServerEntry;
use Phel\Shared\Process\PhelBinaryLocator;

use function getcwd;
use function is_file;
use function ltrim;
use function realpath;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * How this project starts `phel mcp`, as written into a tool's config.
 *
 * The candidates are the ones `resources/agents/agent-pack/mcps/phel.yaml`
 * gives agnostic-ai, in the same order, so `agent-install --mcp` and
 * `agnostic-ai packs apply` write the same entry (a test pins this). When
 * neither file exists, the `phel` this process runs from is used: relative to
 * the project when it lives inside it, absolute otherwise.
 *
 * Every entry runs `php <script> mcp`. Composer's `vendor/bin/phel` is a PHP
 * proxy that Windows cannot start by itself (it uses `phel.bat`), and a PHAR
 * need not be executable; `php` starts both on every OS.
 *
 * @internal
 */
final readonly class McpServerLauncher
{
    /** @var list<array{command: string, args: list<string>, when-exists: string}> */
    public const array CANDIDATES = [
        ['command' => 'php', 'args' => ['vendor/bin/phel', 'mcp'], 'when-exists' => 'vendor/bin/phel'],
        ['command' => 'php', 'args' => ['phel.phar', 'mcp'], 'when-exists' => 'phel.phar'],
    ];

    public function __construct(
        private ?string $runningBinary = null,
    ) {}

    public function resolve(string $projectRoot): McpServerEntry
    {
        foreach (self::CANDIDATES as $candidate) {
            if (is_file($projectRoot . '/' . $candidate['when-exists'])) {
                return new McpServerEntry($candidate['command'], $candidate['args']);
            }
        }

        return new McpServerEntry('php', [$this->runningBinaryFrom($projectRoot), 'mcp']);
    }

    private function runningBinaryFrom(string $projectRoot): string
    {
        $binary = $this->runningBinary ?? PhelBinaryLocator::locate();
        if (!str_starts_with($binary, '/') && !str_starts_with(substr($binary, 1), ':')) {
            $cwd = getcwd();
            $binary = ($cwd === false ? '.' : $cwd) . '/' . $binary;
        }

        $binary = str_replace('\\', '/', realpath($binary) ?: $binary);
        $root = rtrim(str_replace('\\', '/', realpath($projectRoot) ?: $projectRoot), '/') . '/';

        return str_starts_with($binary, $root)
            ? ltrim(substr($binary, strlen($root)), '/')
            : $binary;
    }
}
