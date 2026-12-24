<?php

declare(strict_types=1);

namespace PhelTest\Support;

use Gacela\Framework\Config\MergedConfigCache;

use function getenv;
use function glob;
use function is_dir;
use function is_file;
use function mkdir;
use function putenv;
use function unlink;

/**
 * Shared state for {@see PerTestGacelaCacheExtension}: isolates Gacela's
 * per-project config cache between tests.
 *
 * Class and service caches persist; merged configuration must not carry
 * another test's source or temporary directories into the next test.
 */
final readonly class PerTestGacelaCache
{
    private string $dir;

    public function __construct()
    {
        // From `tests/bootstrap.php`, before a test points it elsewhere.
        $this->dir = (string) getenv('GACELA_CACHE_DIR');
    }

    public function isolate(): void
    {
        $dir = $this->dir;
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        putenv('GACELA_CACHE_DIR=' . $dir);
        $_ENV['GACELA_CACHE_DIR'] = $dir;
        $_SERVER['GACELA_CACHE_DIR'] = $dir;

        foreach (glob($dir . '/' . MergedConfigCache::FILENAME_PREFIX . '*.php') ?: [] as $merged) {
            if (is_file($merged)) {
                unlink($merged);
            }
        }
    }
}
