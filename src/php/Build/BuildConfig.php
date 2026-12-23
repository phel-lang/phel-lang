<?php

declare(strict_types=1);

namespace Phel\Build;

use Gacela\Framework\AbstractConfig;
use Phel;
use Phel\Config\PhelBuildConfig;
use Phel\Config\PhelConfig;
use Phel\Shared\CompileOptions;
use Phel\Shared\OptimizationLevel;
use Phel\Shared\PhelProjectDirectory;
use Phel\Shared\ScalarCoercion;

use function is_array;
use function is_string;

/**
 * @internal
 */
final class BuildConfig extends AbstractConfig implements BuildConfigInterface
{
    /**
     * @return list<string>
     */
    public function getPathsToIgnore(): array
    {
        return ScalarCoercion::toStringList($this->get(PhelConfig::IGNORE_WHEN_BUILDING, []));
    }

    /**
     * @return list<string>
     */
    public function getPathsToAvoidCache(): array
    {
        return ScalarCoercion::toStringList($this->get(PhelConfig::NO_CACHE_WHEN_BUILDING, []));
    }

    public function shouldCreateEntryPointPhpFile(): bool
    {
        return $this->getPhelBuildConfig()->shouldCreateEntryPointPhpFile();
    }

    public function getMainNamespace(): string
    {
        return $this->getPhelBuildConfig()->getMainPhelNamespace();
    }

    public function getPhelBuildConfig(): PhelBuildConfig
    {
        /** @var array<string, mixed> $out */
        $out = (array) $this->get('out', []);
        $config = PhelBuildConfig::fromArray($out);

        if ($config->getMainPhelNamespace() === '') {
            $detected = $this->autoDetectMainNamespace();
            if ($detected !== '') {
                $config = $config->withMainPhelNamespace($detected);
            }
        }

        return $config;
    }

    public function getOptimizationLevel(): int
    {
        return OptimizationLevel::resolve($this->get(PhelConfig::OPTIMIZATION_LEVEL, CompileOptions::DEFAULT_OPTIMIZATION_LEVEL));
    }

    public function shouldStripSymbolMeta(): bool
    {
        return (bool) $this->get(PhelConfig::STRIP_SYMBOL_META, false);
    }

    /**
     * @return list<string>
     */
    public function getCacheEnvVars(): array
    {
        return ScalarCoercion::toStringList($this->get(PhelConfig::CACHE_ENV_VARS, []));
    }

    public function areAssertsEnabled(): bool
    {
        return (bool) $this->get(PhelConfig::ASSERTS_ENABLED, true);
    }

    public function isNamespaceCacheEnabled(): bool
    {
        return (bool) $this->get(PhelConfig::ENABLE_NAMESPACE_CACHE, true);
    }

    public function isCompiledCodeCacheEnabled(): bool
    {
        return (bool) $this->get(PhelConfig::ENABLE_COMPILED_CODE_CACHE, true);
    }

    public function getTempDir(): string
    {
        $default = PhelConfig::defaultTempDir();

        return ScalarCoercion::toString($this->get(PhelConfig::TEMP_DIR, $default), $default);
    }

    public function getVendorDir(): string
    {
        return ScalarCoercion::toString($this->get(PhelConfig::VENDOR_DIR, 'vendor'), 'vendor');
    }

    public function getCacheDir(): string
    {
        return PhelProjectDirectory::resolveCacheDir(
            $this->getAppRootDir(),
            ScalarCoercion::toString($this->get(PhelConfig::CACHE_DIR, '.phel/cache')),
            ScalarCoercion::toString($this->get(PhelConfig::PHEL_DIR, '')),
        );
    }

    public function getOpcacheDir(): string
    {
        return PhelProjectDirectory::opcachePath($this->getAppRootDir());
    }

    /**
     * Whether the source directories follow from the names in the project root,
     * because it has no config.
     */
    public function hasGuessedDirectories(): bool
    {
        return Phel::getAutoDetectedConfig() instanceof PhelConfig;
    }

    public function getNamespaceCacheFile(): string
    {
        return $this->getCacheDir() . '/namespace-cache.php';
    }

    public function getScanIndexCacheFile(): string
    {
        return $this->getCacheDir() . '/scan-index.php';
    }

    public function getLockedPhelVersion(): ?string
    {
        $package = $this->getLockedPhelPackage();
        $version = $package['version'] ?? null;

        return is_string($version) ? $version : null;
    }

    public function getLockedPhelReference(): ?string
    {
        $package = $this->getLockedPhelPackage();
        foreach (['source', 'dist'] as $kind) {
            $metadata = $package[$kind] ?? null;
            $reference = is_array($metadata) ? ($metadata['reference'] ?? null) : null;
            if (is_string($reference) && preg_match('/^[0-9a-f]{7,64}$/i', $reference) === 1) {
                return strtolower($reference);
            }
        }

        return null;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function getLockedPhelPackage(): ?array
    {
        $path = $this->getAppRootDir() . '/composer.lock';
        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        $lock = $contents === false ? null : json_decode($contents, true);
        if (!is_array($lock)) {
            return null;
        }

        foreach (['packages', 'packages-dev'] as $section) {
            $packages = $lock[$section] ?? null;
            if (!is_array($packages)) {
                continue;
            }

            foreach ($packages as $package) {
                if (is_array($package) && ($package['name'] ?? null) === 'phel-lang/phel-lang') {
                    return $package;
                }
            }
        }

        return null;
    }

    /**
     * Auto-detect the main namespace from conventional entry point files.
     * Looks for core.phel or main.phel in source directories.
     */
    private function autoDetectMainNamespace(): string
    {
        /** @var list<string> $srcDirs */
        $srcDirs = (array) $this->get(PhelConfig::SRC_DIRS, PhelConfig::DEFAULT_SRC_DIRS);
        $appRoot = $this->getAppRootDir();

        foreach ($srcDirs as $srcDir) {
            foreach (['core.phel', 'main.phel'] as $entryFile) {
                $path = $appRoot . '/' . $srcDir . '/' . $entryFile;
                if (file_exists($path)) {
                    $namespace = $this->parseNamespaceFromFile($path);
                    if ($namespace !== '') {
                        return $namespace;
                    }
                }
            }
        }

        return '';
    }

    /**
     * Parse the namespace from a Phel file's (ns ...) declaration.
     */
    private function parseNamespaceFromFile(string $path): string
    {
        $content = file_get_contents($path);
        if ($content === false) {
            return '';
        }

        if (preg_match('/^\s*\(ns\s+([^\s\)]+)/', $content, $matches)) {
            return $matches[1];
        }

        return '';
    }
}
