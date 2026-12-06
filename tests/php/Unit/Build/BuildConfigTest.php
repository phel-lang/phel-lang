<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build;

use Gacela\Framework\Bootstrap\GacelaConfig;
use Gacela\Framework\Gacela;
use Phel\Build\BuildConfig;
use Phel\Config\PhelConfig;
use PhelTest\Support\Paths;
use PHPUnit\Framework\TestCase;

final class BuildConfigTest extends TestCase
{
    public function test_posix_absolute_cache_dir_returned_as_is(): void
    {
        $this->bootstrapWithCacheDir('/var/cache/phel');

        $config = new BuildConfig();

        self::assertSame('/var/cache/phel', $config->getCacheDir());
    }

    public function test_phar_absolute_cache_dir_returned_as_is(): void
    {
        $this->bootstrapWithCacheDir('phar:///app.phar/cache');

        $config = new BuildConfig();

        self::assertSame('phar:///app.phar/cache', $config->getCacheDir());
    }

    public function test_windows_drive_letter_cache_dir_returned_as_is(): void
    {
        $this->bootstrapWithCacheDir('C:\\Users\\user\\AppData\\Local\\Temp\\phel\\cache');

        $config = new BuildConfig();

        self::assertSame(
            'C:\\Users\\user\\AppData\\Local\\Temp\\phel\\cache',
            $config->getCacheDir(),
        );
    }

    public function test_windows_drive_letter_with_forward_slashes_cache_dir_returned_as_is(): void
    {
        $this->bootstrapWithCacheDir('C:/Users/user/AppData/Local/Temp/phel/cache');

        $config = new BuildConfig();

        self::assertSame(
            'C:/Users/user/AppData/Local/Temp/phel/cache',
            $config->getCacheDir(),
        );
    }

    public function test_windows_unc_cache_dir_returned_as_is(): void
    {
        $this->bootstrapWithCacheDir('\\\\server\\share\\phel\\cache');

        $config = new BuildConfig();

        self::assertSame('\\\\server\\share\\phel\\cache', $config->getCacheDir());
    }

    public function test_relative_cache_dir_prefixed_with_app_root(): void
    {
        $this->bootstrapWithCacheDir('cache');

        $config = new BuildConfig();

        self::assertStringEndsWith(Paths::native('/cache'), $config->getCacheDir());
        self::assertNotSame('cache', $config->getCacheDir());
    }

    public function test_phel_cache_dir_env_overrides_configured_value(): void
    {
        $this->bootstrapWithCacheDir('/configured/cache');
        putenv('PHEL_CACHE_DIR=/env/override/cache');

        try {
            $config = new BuildConfig();

            self::assertSame('/env/override/cache', $config->getCacheDir());
        } finally {
            putenv('PHEL_CACHE_DIR');
        }
    }

    public function test_phel_cache_dir_env_ignored_when_empty(): void
    {
        $this->bootstrapWithCacheDir('/configured/cache');
        putenv('PHEL_CACHE_DIR=');

        try {
            $config = new BuildConfig();

            self::assertSame('/configured/cache', $config->getCacheDir());
        } finally {
            putenv('PHEL_CACHE_DIR');
        }
    }

    public function test_optimization_level_defaults_to_zero(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {});

        self::assertSame(0, new BuildConfig()->getOptimizationLevel());
    }

    public function test_optimization_level_read_from_config(): void
    {
        $this->bootstrapWithOptimizationLevel(2);

        self::assertSame(2, new BuildConfig()->getOptimizationLevel());
    }

    public function test_negative_optimization_level_clamped_to_zero(): void
    {
        $this->bootstrapWithOptimizationLevel(-3);

        self::assertSame(0, new BuildConfig()->getOptimizationLevel());
    }

    public function test_temp_dir_defaults_to_where_the_filesystem_module_writes(): void
    {
        // `cache:clear` must empty the dir the compiler writes to, also for an
        // array config without a `temp-dir` key.
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {});

        self::assertSame(PhelConfig::defaultTempDir(), new BuildConfig()->getTempDir());
    }

    public function test_cache_env_vars_default_to_none(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {});

        self::assertSame([], new BuildConfig()->getCacheEnvVars());
    }

    public function test_cache_env_vars_read_from_config(): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->addAppConfigKeyValue(PhelConfig::CACHE_ENV_VARS, ['MY_MODE', 'BUILD_TARGET']);
        });

        self::assertSame(['MY_MODE', 'BUILD_TARGET'], new BuildConfig()->getCacheEnvVars());
    }

    public function test_a_non_list_cache_env_vars_value_reads_as_none(): void
    {
        // A bare string where a list belongs must not reach the fingerprint as
        // one variable named after the whole value.
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config): void {
            $config->addAppConfigKeyValue(PhelConfig::CACHE_ENV_VARS, 'MY_MODE');
        });

        self::assertSame([], new BuildConfig()->getCacheEnvVars());
    }

    private function bootstrapWithOptimizationLevel(int $level): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($level): void {
            $config->addAppConfigKeyValue(PhelConfig::OPTIMIZATION_LEVEL, $level);
        });
    }

    private function bootstrapWithCacheDir(string $cacheDir): void
    {
        Gacela::bootstrap(__DIR__, static function (GacelaConfig $config) use ($cacheDir): void {
            $config->addAppConfigKeyValue(PhelConfig::CACHE_DIR, $cacheDir);
        });
    }
}
