<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\SelfUpdate;

use Phel\Run\Domain\SelfUpdate\AvailableReleases;
use Phel\Run\Domain\SelfUpdate\Release;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceException;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceInterface;

use function array_keys;
use function array_map;
use function hash;

/**
 * Serves archives from memory. A PHP script that prints a version stands in
 * for a `phel.phar`, since the updater only ever starts it with `--version`.
 */
final class FakeReleaseSource implements ReleaseSourceInterface
{
    public int $downloads = 0;

    /**
     * @param array<string, string> $archives contents by version
     */
    public function __construct(
        private readonly array $archives,
        private readonly bool $reachable = true,
        private readonly bool $damagesDownloads = false,
    ) {}

    public static function archive(string $version, int $exitCode = 0): string
    {
        return '<?php echo "Phel ' . $version . '\n"; exit(' . $exitCode . ');';
    }

    public function releases(): AvailableReleases
    {
        if (!$this->reachable) {
            throw new ReleaseSourceException('Cannot reach GitHub: no route to host');
        }

        return new AvailableReleases(array_map(
            fn(string $version): Release => new Release($version, 'https://example.test/' . $version, hash('sha256', $this->archives[$version])),
            array_keys($this->archives),
        ));
    }

    public function download(Release $release): string
    {
        ++$this->downloads;

        return $this->archives[$release->version] . ($this->damagesDownloads ? ' ' : '');
    }
}
