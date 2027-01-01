<?php

declare(strict_types=1);

namespace Phel\Build\Infrastructure\Cache;

use Gacela\Framework\Cache\FileCache;
use ParseError;
use Phel\Build\Domain\Cache\CompiledCodeCacheInterface;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\SourceMap\SupersededSourceMaps;

use function fclose;
use function fgets;
use function fopen;
use function function_exists;
use function is_array;
use function is_file;
use function json_decode;
use function json_encode;
use function str_starts_with;
use function strlen;
use function substr;
use function token_get_all;

use const JSON_HEX_TAG;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const TOKEN_PARSE;

/**
 * Keeps the compiled PHP of each source file in a file of its own, together with
 * its {@see CompiledEntry}. There is nothing else to keep in step with it: a
 * file is written at once, and it has the code for the key in its first line.
 *
 * The files of a namespace that is split with `(load ...)` each have their own,
 * named after the path of the source.
 *
 * @phpstan-import-type SerializedNamespaceEnvironment from CompilerFacadeInterface
 * @phpstan-import-type DeprecationRecord from CompilerFacadeInterface
 *
 * @internal
 */
final readonly class CompiledCodeCache implements CompiledCodeCacheInterface
{
    /**
     * Change it when the compiler writes other PHP for the same source, or when
     * the first line changes. It is part of every key.
     */
    public const string FORMAT_VERSION = '2.5';

    private const string OPENING = '<?php // ';

    private CacheDirectory $directory;

    private CachePathResolver $pathResolver;

    private AtomicFileWriter $fileWriter;

    public function __construct(
        string $cacheDir,
        ?CachePathResolver $pathResolver = null,
        ?AtomicFileWriter $fileWriter = null,
        ?CacheDirectory $directory = null,
    ) {
        $this->directory = $directory ?? new CacheDirectory($cacheDir);
        $this->pathResolver = $pathResolver ?? new CachePathResolver($cacheDir);
        $this->fileWriter = $fileWriter ?? new AtomicFileWriter();
    }

    public function find(string $sourcePath, string $namespace, string $key): ?CompiledEntry
    {
        $path = $this->getCompiledPath($sourcePath, $namespace);
        $opening = self::OPENING . $key . ' ';
        $line = $this->firstLine($path);
        // PHP already runs other code from this path when the source map was
        // superseded; requiring the new code there too would leave one path
        // with two source maps.
        if (!str_starts_with($line, $opening) || SupersededSourceMaps::has($path)) {
            return null;
        }

        // `put()` writes the line, never a user.
        /** @var array{before: array<string, string>, loads: array<string, string>, uses: array<string, string>, environment: SerializedNamespaceEnvironment, deprecations: list<DeprecationRecord>, types: array<string, list<string>>}|null $data */
        $data = json_decode(substr($line, strlen($opening)), true);
        if (!is_array($data)) {
            return null;
        }

        return new CompiledEntry($key, $data['before'], $data['loads'], $data['uses'], $data['environment'], $data['deprecations'], $data['types']);
    }

    public function put(string $sourcePath, string $namespace, CompiledEntry $entry, string $phpCode): void
    {
        // On one line, because the source map of the code starts on the second.
        // The flag for tags keeps a closing PHP tag out of it.
        $data = json_encode([
            'before' => $entry->loadedBefore,
            'loads' => $entry->loads,
            'uses' => $entry->uses,
            'environment' => $entry->environment,
            'deprecations' => $entry->deprecations,
            'types' => $entry->types,
        ], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($data === false) {
            return;
        }

        $fullPhpCode = self::OPENING . $entry->key . ' ' . $data . "\n" . $phpCode;
        if (!$this->isValidPhp($fullPhpCode)) {
            return;
        }

        $this->directory->ensure();
        $path = $this->getCompiledPath($sourcePath, $namespace);
        SupersededSourceMaps::keepBeforeOverwrite($path, $fullPhpCode);
        if (!$this->fileWriter->write($path, $fullPhpCode)) {
            return;
        }

        if (function_exists('opcache_compile_file')) {
            @opcache_compile_file($path);
        }
    }

    public function remove(string $sourcePath, string $namespace): void
    {
        $path = $this->getCompiledPath($sourcePath, $namespace);
        SupersededSourceMaps::keepBeforeOverwrite($path, '');
        FileCache::delete($path);
    }

    public function getCompiledPath(string $sourcePath, string $namespace): string
    {
        return $this->pathResolver->compiledPath($namespace, SourceFilePath::normalize($sourcePath));
    }

    private function firstLine(string $path): string
    {
        $handle = is_file($path) ? @fopen($path, 'r') : false;
        if ($handle === false) {
            return '';
        }

        $line = fgets($handle);
        fclose($handle);

        return $line === false ? '' : $line;
    }

    private function isValidPhp(string $phpCode): bool
    {
        try {
            // @phpstan-ignore function.resultUnused (we only care if it throws)
            token_get_all($phpCode, TOKEN_PARSE);
            return true;
        } catch (ParseError) {
            return false;
        }
    }
}
