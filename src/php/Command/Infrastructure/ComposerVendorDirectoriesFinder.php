<?php

declare(strict_types=1);

namespace Phel\Command\Infrastructure;

use Gacela\Framework\Config\ConfigReader\PhpConfigReader;
use Phel\Command\Domain\Finder\VendorDirectoriesFinderInterface;
use Phel\Config\PhelConfig;
use Phel\Shared\ScalarCoercion;
use RuntimeException;

use function dirname;
use function glob;
use function sprintf;

/**
 * @internal
 */
final readonly class ComposerVendorDirectoriesFinder implements VendorDirectoriesFinderInterface
{
    private const string CONFIG_FILE_NAME = 'phel-config.php';

    private const string PHEL_PACKAGE = 'phel-lang/phel-lang';

    public function __construct(
        private string $vendorDirectory,
        private PhpConfigReader $configReader,
    ) {}

    /**
     * @return list<string>
     */
    public function findPhelSourceDirectories(): array
    {
        $vendorDir = $this->vendorDirectory;
        $pattern = $vendorDir . '/*/*/' . self::CONFIG_FILE_NAME;

        $result = [];

        $configPaths = glob($pattern) ?: [];

        foreach ($configPaths as $phelConfigPath) {
            // Phel's own package: under Composer it is the running Phel, already
            // scanned as the internal source dir; under a PHAR it is a second
            // copy whose stdlib would override the bundled one. `phel doctor`
            // reports it; a warning here would repeat on every command.
            if ($phelConfigPath === $vendorDir . '/' . self::PHEL_PACKAGE . '/' . self::CONFIG_FILE_NAME) {
                continue;
            }

            try {
                $config = $this->configReader->read($phelConfigPath);
            } catch (RuntimeException) {
                $this->triggerNotice($phelConfigPath);
                continue;
            }

            $sourceDirectories = ScalarCoercion::toStringList($config[PhelConfig::SRC_DIRS] ?? null);

            foreach ($sourceDirectories as $sourceDirectory) {
                $result[] = dirname($phelConfigPath) . '/' . $sourceDirectory;
            }
        }

        return $result;
    }

    public function triggerNotice(string $phelConfigPath): void
    {
        $message = sprintf(
            'The "%s" must return an array or a PhelConfig object. Path: %s',
            self::CONFIG_FILE_NAME,
            $phelConfigPath,
        );

        trigger_error($message);
    }
}
