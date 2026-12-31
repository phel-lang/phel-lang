<?php

declare(strict_types=1);

namespace PhelTest\Support;

use PHPUnit\Framework\Assert;

use function array_find;
use function dirname;
use function explode;
use function filemtime;
use function filter_var;
use function getenv;
use function is_file;
use function sprintf;
use function trim;

use const FILTER_VALIDATE_BOOLEAN;

/**
 * The archive of `build/phar.sh`, for the tests that run it.
 */
final class BuiltPhar
{
    /**
     * Skips the test when there is no archive, or an old one: it fails on
     * whatever changed since, which says nothing about the code.
     */
    public static function pathOrSkip(): string
    {
        $repoRoot = dirname(__DIR__, 3);
        $archive = $repoRoot . '/build/out/phel.phar';
        if (!is_file($archive)) {
            Assert::markTestSkipped(sprintf('phel.phar not found at %s; run build/phar.sh to generate it', $archive));
        }

        $newer = self::sourceNewerThan($archive, $repoRoot);
        if ($newer !== null) {
            $reason = sprintf('%s changed after phel.phar was built; run build/phar.sh to test it', $newer);
            // CI builds the archive right before these tests, so there it is a fault of the job.
            filter_var(getenv('CI'), FILTER_VALIDATE_BOOLEAN) ? Assert::fail($reason) : Assert::markTestSkipped($reason);
        }

        return $archive;
    }

    /**
     * The files here are the ones that decide what the archive does:
     * `build/phar.sh` packs tracked files only, and no agent notes.
     */
    private static function sourceNewerThan(string $archive, string $repoRoot): ?string
    {
        $built = filemtime($archive);
        $sources = Subprocess::run(
            [
                'git', 'ls-files', '--',
                'bin', 'resources', 'src', 'build/*.php', 'build/*.sh',
                'composer.json', 'composer.lock', 'phel-config.php', 'phel.ini',
                ':(exclude,glob)src/**/AGENTS.md',
            ],
            $repoRoot,
        );

        return array_find(
            explode("\n", trim($sources->stdout)),
            static fn(string $file): bool => is_file($repoRoot . '/' . $file) && filemtime($repoRoot . '/' . $file) > $built,
        );
    }
}
