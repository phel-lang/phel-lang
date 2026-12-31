<?php

declare(strict_types=1);

namespace Phel\Lint\Application\Cache;

use JsonException;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\ScalarCoercion;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_dir;
use function json_decode;
use function json_encode;

use function md5_file;
use function mkdir;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;

/**
 * Incremental lint cache: keyed by file and dependency hashes plus a {@see LintCacheFingerprint}
 * (Phel release, rule set, settings) so stale entries self-invalidate. Stores
 * per-file diagnostic payloads under `.phel/lint-cache/`. v1 uses a single
 * JSON index file.
 *
 * The cache is opt-in: callers pass an absolute base directory (usually
 * the project root + `.phel/lint-cache/`). When the directory cannot be
 * created we degrade silently — lint still works, just without caching.
 *
 * @phpstan-type IndexEntry array{hash: string, fingerprint: string, dependencies?: string, diagnostics: list<array<string, mixed>>}
 *
 * @internal
 */
final class LintCache
{
    private const string INDEX_FILE = 'index.json';

    /** @var array<string, IndexEntry>|null */
    private ?array $index = null;

    public function __construct(
        private readonly string $cacheDir,
        private readonly string $fingerprint,
    ) {}

    /**
     * @return ?list<Diagnostic>
     */
    public function get(string $filePath, string $dependencies = ''): ?array
    {
        $this->ensureLoaded();
        if (!isset($this->index[$filePath])) {
            return null;
        }

        $entry = $this->index[$filePath];
        if ($entry['fingerprint'] !== $this->fingerprint || ($entry['dependencies'] ?? '') !== $dependencies) {
            return null;
        }

        $currentHash = $this->hashOf($filePath);
        if ($currentHash === null || $currentHash !== $entry['hash']) {
            return null;
        }

        $diagnostics = [];
        foreach ($entry['diagnostics'] as $data) {
            $diagnostics[] = new Diagnostic(
                code: ScalarCoercion::toString($data['code'] ?? null),
                severity: ScalarCoercion::toString($data['severity'] ?? null, Diagnostic::SEVERITY_WARNING),
                message: ScalarCoercion::toString($data['message'] ?? null),
                uri: ScalarCoercion::toString($data['uri'] ?? null, $filePath),
                startLine: ScalarCoercion::toInt($data['startLine'] ?? null, 1),
                startCol: ScalarCoercion::toInt($data['startCol'] ?? null, 1),
                endLine: ScalarCoercion::toInt($data['endLine'] ?? null, 1),
                endCol: ScalarCoercion::toInt($data['endCol'] ?? null, 1),
                errorCode: isset($data['errorCode']) ? ScalarCoercion::toString($data['errorCode']) : null,
                suggestions: ScalarCoercion::toStringList($data['suggestions'] ?? null),
                fix: isset($data['fix']) ? ScalarCoercion::toString($data['fix']) : null,
            );
        }

        return $diagnostics;
    }

    /**
     * @param list<Diagnostic> $diagnostics
     */
    public function put(string $filePath, array $diagnostics, string $dependencies = ''): void
    {
        $this->ensureLoaded();
        $hash = $this->hashOf($filePath);
        if ($hash === null) {
            return;
        }

        $payload = [];
        foreach ($diagnostics as $diagnostic) {
            $payload[] = $diagnostic->toArray();
        }

        $this->index[$filePath] = [
            'hash' => $hash,
            'fingerprint' => $this->fingerprint,
            'dependencies' => $dependencies,
            'diagnostics' => $payload,
        ];
    }

    public function flush(): void
    {
        if ($this->index === null) {
            return;
        }

        if (!$this->ensureCacheDir()) {
            return;
        }

        $indexPath = $this->indexPath();
        @file_put_contents(
            $indexPath,
            json_encode($this->index, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    private function ensureLoaded(): void
    {
        if ($this->index !== null) {
            return;
        }

        $this->index = [];
        $indexPath = $this->indexPath();
        if (!file_exists($indexPath)) {
            return;
        }

        $raw = @file_get_contents($indexPath);
        if ($raw === false) {
            return;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        if (!is_array($decoded)) {
            return;
        }

        /** @var array<string, IndexEntry> $decoded */
        $this->index = $decoded;
    }

    private function hashOf(string $filePath): ?string
    {
        $hash = @md5_file($filePath);

        return $hash === false ? null : $hash;
    }

    private function ensureCacheDir(): bool
    {
        if (is_dir($this->cacheDir)) {
            return true;
        }

        return @mkdir($this->cacheDir, 0o755, true) || is_dir($this->cacheDir);
    }

    private function indexPath(): string
    {
        return rtrim($this->cacheDir, '/') . '/' . self::INDEX_FILE;
    }
}
