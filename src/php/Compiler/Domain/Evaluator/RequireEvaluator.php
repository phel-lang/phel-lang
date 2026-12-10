<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Evaluator;

use ParseError;
use Phel\Compiler\Infrastructure\Service\DebugLineTap;
use Phel\Shared\Exceptions\CompiledCodeIsMalformedException;
use Phel\Shared\Exceptions\FileException;
use Phel\Shared\Facade\FilesystemFacadeInterface;

use function md5;
use function md5_file;
use function sprintf;

/**
 * @internal
 */
final readonly class RequireEvaluator implements EvaluatorInterface
{
    private const string TEMP_PREFIX = '__phel';

    private const string FILE_EXTENSION = '.php';

    public function __construct(
        private FilesystemFacadeInterface $filesystemFacade,
    ) {}

    /**
     * Reuses the verified PHP file and executes it for every call so top-level side effects run.
     *
     * @throws CompiledCodeIsMalformedException
     * @throws FileException
     */
    public function eval(string $code): mixed
    {
        $phpCode = $this->buildPhpCode($code);
        $hash = md5($phpCode);

        $filename = $this->buildFilename($hash);

        try {
            // Verify file exists and content matches before requiring
            if (!file_exists($filename) || md5_file($filename) !== $hash) {
                $this->writeFile($filename, $phpCode);
            }

            return require $filename;
        } catch (ParseError $parseError) {
            // Parse errors indicate malformed generated PHP code
            throw CompiledCodeIsMalformedException::fromThrowable($parseError);
        }
    }

    /**
     * Builds the PHP code with optional debug declarations.
     */
    private function buildPhpCode(string $code): string
    {
        return DebugLineTap::isEnabled()
            ? "<?php\ndeclare(ticks=1);\n" . $code
            : "<?php\n" . $code;
    }

    private function buildFilename(string $hash): string
    {
        return sprintf(
            '%s%s%s_%s%s',
            $this->filesystemFacade->getProcessTempDir(),
            DIRECTORY_SEPARATOR,
            self::TEMP_PREFIX,
            $hash,
            self::FILE_EXTENSION,
        );
    }

    /**
     * Writes the PHP code to file and registers it for cleanup.
     *
     * Nothing pre-compiles the file into OPcache: the caller `require`s it on
     * the very next line, and the file is deleted at the end of the run, so a
     * `.bin` for it could only ever become unreachable weight in the file
     * cache (#3268).
     *
     * @throws FileException
     */
    private function writeFile(string $filename, string $phpCode): void
    {
        if (file_put_contents($filename, $phpCode) === false) {
            throw FileException::canNotCreateFile($filename);
        }

        $this->filesystemFacade->addFile($filename);
    }
}
