<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Application;

use Phel\Build\Application\LooseFiles;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Lang\SourceLocation;
use Phel\Shared\Exceptions\AbstractLocatedException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Parser\ReadModel\CodeSnippet;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;
use Throwable;

use function array_keys;
use function bin2hex;
use function mkdir;
use function random_bytes;
use function str_ends_with;
use function sys_get_temp_dir;
use function touch;

final class LooseFilesTest extends TestCase
{
    use RemoveDirTrait;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/phel-loose-files-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        touch($this->directory . '/helper.phel');
        touch($this->directory . '/helper.cljc');
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->directory);
    }

    public function test_a_file_without_the_namespace_is_passed_over(): void
    {
        $located = $this->createStub(AbstractLocatedException::class);
        $location = new SourceLocation('helper.phel', 1, 0);
        foreach ([
            new NamespaceInformation('other', 'other', []),
            new NamespaceInformation('part', 'helper', [], isPrimaryDefinition: false),
            ExtractorException::cannotParseFile('helper.phel'),
            MissingNsFormException::inFile('helper.phel', $located),
            new CompilerException($located, new CodeSnippet($location, $location, '(ns)')),
        ] as $first) {
            $found = $this->looseFiles($first)->addTo([], $this->directory, ['helper']);

            self::assertSame($this->directory . '/helper.cljc', ($found['helper'] ?? null)?->getFile());
        }
    }

    public function test_what_is_known_is_not_looked_up(): void
    {
        $known = [
            'helper' => new NamespaceInformation('/src/helper.phel', 'helper', []),
            'phel.string' => new NamespaceInformation('/phel/string.phel', 'phel.string', []),
        ];

        self::assertSame($known, $this->looseFiles(ExtractorException::cannotParseFile('no'))->addTo($known, $this->directory, ['helper', 'clojure.string', 'missing']));
        self::assertSame(['helper', 'phel.string'], array_keys($known));
    }

    private function looseFiles(NamespaceInformation|Throwable $first): LooseFiles
    {
        $extractor = $this->createStub(NamespaceExtractorInterface::class);
        $extractor->method('getNamespaceFromFile')->willReturnCallback(static fn(string $file): NamespaceInformation => match (true) {
            str_ends_with($file, '.cljc') => new NamespaceInformation($file, 'helper', []),
            $first instanceof Throwable => throw $first,
            default => $first,
        });

        return new LooseFiles($extractor);
    }
}
