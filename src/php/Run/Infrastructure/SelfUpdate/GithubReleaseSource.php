<?php

declare(strict_types=1);

namespace Phel\Run\Infrastructure\SelfUpdate;

use InvalidArgumentException;
use Phel\HttpClient\StreamTransport;
use Phel\Run\Domain\SelfUpdate\AvailableReleases;
use Phel\Run\Domain\SelfUpdate\Release;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceException;
use Phel\Run\Domain\SelfUpdate\ReleaseSourceInterface;
use Phel\Shared\ScalarCoercion;
use RuntimeException;

use function in_array;
use function is_array;
use function json_decode;
use function preg_match;
use function sprintf;
use function str_starts_with;
use function stream_get_wrappers;

/**
 * Phel's releases on GitHub, with the sha256 GitHub publishes for each file.
 * Both come over HTTPS from GitHub, so the digest finds a broken or changed
 * download and does not protect against a release changed on GitHub itself.
 *
 * @internal
 */
final readonly class GithubReleaseSource implements ReleaseSourceInterface
{
    private const string RELEASES_URL = 'https://api.github.com/repos/phel-lang/phel-lang/releases?per_page=100';

    private const string ARCHIVE = 'phel.phar';

    private const int MAX_BYTES = 100_000_000;

    public function __construct(private string $releasesUrl = self::RELEASES_URL) {}

    public function releases(): AvailableReleases
    {
        $decoded = json_decode($this->get($this->releasesUrl, 'application/vnd.github+json'), true);
        if (!is_array($decoded)) {
            throw new ReleaseSourceException('GitHub answered with something that is not a list of releases.');
        }

        $releases = [];
        foreach ($decoded as $release) {
            $archive = is_array($release) ? $this->stableArchive($release) : null;
            if ($archive instanceof Release) {
                $releases[] = $archive;
            }
        }

        return new AvailableReleases($releases);
    }

    public function download(Release $release): string
    {
        return $this->get($release->url, 'application/octet-stream');
    }

    /**
     * @param array<mixed> $release
     */
    private function stableArchive(array $release): ?Release
    {
        $version = ScalarCoercion::toString($release['tag_name'] ?? null);
        if (($release['draft'] ?? true) !== false
            || ($release['prerelease'] ?? true) !== false
            || preg_match('/\Av\d+\.\d+\.\d+\z/', $version) !== 1
            || !is_array($release['assets'] ?? null)
        ) {
            return null;
        }

        foreach ($release['assets'] as $asset) {
            if (is_array($asset) && ($asset['name'] ?? null) === self::ARCHIVE
                && preg_match('/\Asha256:([0-9a-f]{64})\z/', ScalarCoercion::toString($asset['digest'] ?? null), $digest) === 1
            ) {
                return new Release($version, ScalarCoercion::toString($asset['browser_download_url'] ?? null), $digest[1]);
            }
        }

        return null;
    }

    private function get(string $url, string $accept): string
    {
        if (str_starts_with($url, 'https:') && !in_array('https', stream_get_wrappers(), true)) {
            throw new ReleaseSourceException('PHP needs the openssl extension to reach GitHub.');
        }

        try {
            $response = StreamTransport::send(
                'GET',
                $url,
                ['Accept' => $accept, 'User-Agent' => 'phel-self-update'],
                null,
                ['max_body_bytes' => self::MAX_BYTES],
            );
        } catch (RuntimeException|InvalidArgumentException $exception) {
            throw new ReleaseSourceException('Cannot reach GitHub: ' . $exception->getMessage(), 0, $exception);
        }

        if (in_array($response['status'], [403, 429], true)) {
            throw new ReleaseSourceException(sprintf(
                'GitHub refused the request (HTTP %d). It allows 60 per hour from one address: try again later.',
                $response['status'],
            ));
        }

        if ($response['status'] !== 200) {
            throw new ReleaseSourceException(sprintf('GitHub answered with HTTP %d for %s', $response['status'], $url));
        }

        return $response['body'];
    }
}
