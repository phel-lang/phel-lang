<?php

declare(strict_types=1);

namespace PhelTest\Unit\Interop\Infrastructure\IO;

use Phel\Interop\Infrastructure\IO\FileSystemIo;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function sys_get_temp_dir;
use function uniqid;

final class FileSystemIoTest extends TestCase
{
    public function test_a_file_that_cannot_be_written_is_an_error(): void
    {
        $file = sys_get_temp_dir() . '/phel-missing-' . uniqid() . '/Wrapper.php';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to write file "' . $file . '".');

        new FileSystemIo()->filePutContents($file, '<?php');
    }
}
