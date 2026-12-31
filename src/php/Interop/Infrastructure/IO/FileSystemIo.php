<?php

declare(strict_types=1);

namespace Phel\Interop\Infrastructure\IO;

use Phel\Interop\Domain\FileCreator\FileWriterInterface;
use RuntimeException;

use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class FileSystemIo implements FileWriterInterface
{
    public function createDirectory(string $directory): void
    {
        if (mkdir($directory, 0777, true) || is_dir($directory)) {
            return;
        }

        throw new RuntimeException(sprintf('Directory "%s" was not created', $directory));
    }

    public function filePutContents(string $filename, string $content): void
    {
        if (@file_put_contents($filename, $content) !== strlen($content)) {
            throw new RuntimeException(sprintf('Unable to write file "%s".', $filename));
        }
    }
}
