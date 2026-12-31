<?php

declare(strict_types=1);

namespace PhelTest\Unit\Interop\Application;

use Phel\Interop\Application\ExportCodeGenerator;
use Phel\Interop\Domain\DirectoryRemover\DirectoryRemoverInterface;
use Phel\Interop\Domain\ExportFinder\FunctionsToExportFinderInterface;
use Phel\Interop\Domain\FileCreator\FileCreatorInterface;
use Phel\Interop\Domain\Generator\WrapperGeneratorInterface;
use Phel\Shared\Interop\Wrapper;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExportCodeGeneratorTest extends TestCase
{
    public function test_a_wrapper_that_cannot_be_written_does_not_stop_the_others(): void
    {
        $finder = self::createStub(FunctionsToExportFinderInterface::class);
        $finder->method('findInPaths')->willReturn(['bad' => [], 'good' => []]);

        $wrappers = self::createStub(WrapperGeneratorInterface::class);
        $wrappers->method('generateCompiledPhp')
            ->willReturnCallback(static fn(string $ns): Wrapper => new Wrapper($ns . '.php', '<?php'));

        $files = new class() implements FileCreatorInterface {
            /** @var list<string> */
            public array $written = [];

            public function createFromWrapper(Wrapper $wrapper): void
            {
                if ($wrapper->relativeFilenamePath() === 'bad.php') {
                    throw new RuntimeException('Unable to write bad.php');
                }

                $this->written[] = $wrapper->relativeFilenamePath();
            }
        };

        $generator = new ExportCodeGenerator(
            self::createStub(DirectoryRemoverInterface::class),
            $wrappers,
            $finder,
            $files,
        );

        try {
            $generator->generateExportCode();
            self::fail('The export must report the wrapper it could not write.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('Unable to write bad.php', $runtimeException->getMessage());
        }

        self::assertSame(['good.php'], $files->written);
    }
}
