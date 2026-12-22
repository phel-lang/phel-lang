<?php

declare(strict_types=1);

namespace PhelTest\Integration\Run\SelfUpdate;

use Phel\Run\Domain\SelfUpdate\ReleaseSourceException;
use Phel\Run\Infrastructure\SelfUpdate\GithubReleaseSource;
use PhelTest\Support\LocalHttpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function hash;
use function json_encode;
use function rawurlencode;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

final class GithubReleaseSourceTest extends TestCase
{
    private const string DIGEST = 'sha256:0626a9694b29beeacd67ea64d49ea967585aa8400321208e664b7440a9418f59';

    private static LocalHttpServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = LocalHttpServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    public function test_it_reads_stable_releases_that_have_a_phar_with_a_digest(): void
    {
        $releases = $this->sourceAnswering([
            $this->release('v1.1.0'),
            $this->release('v9.0.0', ['draft' => true]),
            $this->release('v9.0.0', ['prerelease' => true]),
            $this->release('v9.0.0-rc1'),
            $this->release('v9.0.0', ['assets' => []]),
            $this->release('v9.0.0', ['assets' => [['name' => 'phel.phar', 'digest' => null, 'browser_download_url' => 'x']]]),
            $this->release('v9.0.0', ['assets' => [['name' => 'other.phar', 'digest' => self::DIGEST, 'browser_download_url' => 'x']]]),
            'not a release',
        ])->releases();

        $newest = $releases->newest();
        self::assertSame('v1.1.0', $newest?->version);
        self::assertSame(self::$server->url('/bytes?size=5'), $newest->url);
        self::assertSame('0626a9694b29beeacd67ea64d49ea967585aa8400321208e664b7440a9418f59', $newest->sha256);
    }

    public function test_it_downloads_the_archive(): void
    {
        $source = $this->sourceAnswering([$this->release('v1.1.0')]);
        $release = $source->releases()->newest();
        self::assertNotNull($release);

        self::assertSame(hash('sha256', str_repeat('x', 5)), hash('sha256', $source->download($release)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badAnswers(): iterable
    {
        yield 'rate limit' => ['/bytes?status=403', 'It allows 60 per hour from one address'];
        yield 'server error' => ['/bytes?status=500', 'GitHub answered with HTTP 500'];
        yield 'not JSON' => ['/bytes?size=3', 'not a list of releases'];
        yield 'redirect loop' => ['/loop', 'Cannot reach GitHub: Too many redirects'];
    }

    #[DataProvider('badAnswers')]
    public function test_a_bad_answer_names_the_reason(string $path, string $message): void
    {
        $this->expectException(ReleaseSourceException::class);
        $this->expectExceptionMessage($message);

        new GithubReleaseSource(self::$server->url($path))->releases();
    }

    /**
     * @param list<mixed> $answer
     */
    private function sourceAnswering(array $answer): GithubReleaseSource
    {
        return new GithubReleaseSource(self::$server->url('/text?body=' . rawurlencode(json_encode($answer, JSON_THROW_ON_ERROR))));
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function release(string $version, array $changes = []): array
    {
        return $changes + [
            'tag_name' => $version,
            'draft' => false,
            'prerelease' => false,
            'assets' => [[
                'name' => 'phel.phar',
                'digest' => self::DIGEST,
                'browser_download_url' => self::$server->url('/bytes?size=5'),
            ]],
        ];
    }
}
