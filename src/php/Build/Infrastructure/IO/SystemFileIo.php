<?php

declare(strict_types=1);

namespace Phel\Build\Infrastructure\IO;

use Phel\Build\Domain\IO\FileContentsIoInterface;
use RuntimeException;

use function sprintf;
use function strlen;

/**
 * @internal
 */
final class SystemFileIo implements FileContentsIoInterface
{
    public function getContents(string $filename): string
    {
        $contents = @file_get_contents($filename);

        if ($contents === false) {
            throw new RuntimeException(sprintf('Unable to read file "%s".', $filename));
        }

        return $contents;
    }

    public function putContents(string $filename, string $content): void
    {
        if (@file_put_contents($filename, $content) !== strlen($content)) {
            throw new RuntimeException(sprintf('Unable to write file "%s".', $filename));
        }
    }

    public function removeFile(string $filename): void
    {
        if (file_exists($filename) && !@unlink($filename)) {
            throw new RuntimeException(sprintf('Unable to remove file "%s".', $filename));
        }
    }
}
