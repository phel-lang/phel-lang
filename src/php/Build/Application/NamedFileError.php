<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\NamespaceFileNames;
use RuntimeException;

use function is_file;

/**
 * Why the file with the name of a missing namespace was passed over. A scan
 * leaves out a file that it cannot read, so that a stray one does no harm.
 *
 * @internal
 */
final readonly class NamedFileError
{
    public function __construct(
        private NamespaceExtractorInterface $namespaceExtractor,
    ) {}

    /**
     * @param list<string> $directories
     */
    public function find(string $namespace, array $directories): ?RuntimeException
    {
        foreach ($directories as $directory) {
            foreach (NamespaceFileNames::of($namespace) as $name) {
                $file = $directory . '/' . $name;
                $error = is_file($file) ? $this->errorIn($file) : null;
                if ($error instanceof RuntimeException) {
                    return $error;
                }
            }
        }

        return null;
    }

    private function errorIn(string $file): ?RuntimeException
    {
        try {
            $this->namespaceExtractor->getNamespaceFromFile($file);
        } catch (ExtractorException $extractorException) {
            $cause = $extractorException->getPrevious();

            return $cause instanceof CompilerException ? $cause : $extractorException;
        } catch (AnalyzerException|CompilerException|MissingNsFormException $exception) {
            return $exception;
        }

        return null;
    }
}
