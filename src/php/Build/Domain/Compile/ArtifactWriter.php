<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Shared\SourceMap\BuiltFilePreamble;
use Phel\Shared\SourceMap\SourceMapSiblings;

use function array_keys;
use function explode;
use function file_get_contents;
use function filemtime;
use function function_exists;
use function implode;
use function is_file;
use function sort;
use function str_starts_with;
use function strlen;
use function substr;
use function touch;

/**
 * Writes the compiled files of a build, each with a copy of its source and its
 * source map beside it. A file that has the same content is left alone, so its
 * time tells when it changed.
 *
 * It keeps a list of them in the output directory. What the last build wrote and
 * this one did not is removed: the file of a deleted namespace, or of one that
 * `(load ...)` does not pull in any more.
 *
 * @internal
 */
final class ArtifactWriter
{
    private const string LIST_FILE = '.phel-files';

    private const string EMPTY_FILE = "<?php\n";

    /** Up to 1.0.0 a build remembered its settings in them. */
    private const array OBSOLETE_FILES = ['.phel-optimization-level', '.phel-strip-symbol-meta', '.phel-cache-env-fingerprint', '.phel-incomplete'];

    private ?ArtifactSourcePaths $sourcePaths = null;

    /** @var array<string, true> */
    private array $written = [];

    public function __construct(
        private readonly FileContentsIoInterface $fileIo,
        private readonly bool $stripSymbolMeta = false,
    ) {}

    /**
     * @param ArtifactSourcePaths $sourcePaths the files name the copies of the sources instead of the sources
     */
    public function start(ArtifactSourcePaths $sourcePaths): void
    {
        $this->sourcePaths = $sourcePaths;
        $this->written = [];
    }

    public function finish(): void
    {
        $this->sourcePaths = null;
    }

    public function write(Artifact $artifact, CompiledCode $code): void
    {
        $this->put($artifact->target, $this->writeCompanions($artifact, $code));
    }

    /**
     * For a file whose definitions the files after it need. Those come with a
     * `require_once` for it, which must not run it a second time, so PHP has to
     * know the path.
     *
     * @param bool $isLoaded whether the definitions are there already, since the code was just compiled
     */
    public function writeAndLoad(Artifact $artifact, CompiledCode $code, bool $isLoaded): void
    {
        $target = $artifact->target;
        $previous = is_file($target) ? (string) file_get_contents($target) : null;
        $previousTime = $previous === null ? 0 : (int) filemtime($target);
        $content = $this->writeCompanions($artifact, $code);

        // The meta of a definition tells what is a macro, so a stripped file
        // does not do for what is compiled after it.
        $this->put($target, $isLoaded ? self::EMPTY_FILE : $this->portable($target, $code->phpCode, '')[0]);
        /** @psalm-suppress UnresolvableInclude */
        require_once $target;

        $this->put($target, $content);
        if ($content === $previous) {
            touch($target, $previousTime);
        }
    }

    /**
     * Nothing in the output directory is a source, since a scan skips it.
     */
    public function removeWhatTheLastBuildLeft(string $directory): void
    {
        $prefix = $directory . '/';
        foreach (self::OBSOLETE_FILES as $file) {
            $this->fileIo->removeFile($prefix . $file);
        }

        $list = $prefix . self::LIST_FILE;
        foreach (explode("\n", is_file($list) ? (string) file_get_contents($list) : '') as $file) {
            if ($file !== '' && !isset($this->written[$prefix . $file]) && $this->isBuilt($prefix . $file)) {
                $this->fileIo->removeFile($prefix . $file);
                $this->fileIo->removeFile(SourceMapSiblings::sourceFile($prefix . $file));
                $this->fileIo->removeFile(SourceMapSiblings::mapFile($prefix . $file));
            }
        }

        $files = [];
        foreach (array_keys($this->written) as $target) {
            if (str_starts_with($target, $prefix)) {
                $files[] = substr($target, strlen($prefix));
            }
        }

        sort($files);
        $this->put($list, implode("\n", $files) . "\n");
    }

    /**
     * Writes the source and the source map beside the file.
     *
     * @return string the content of the file itself
     */
    private function writeCompanions(Artifact $artifact, CompiledCode $code): string
    {
        $target = $artifact->target;
        [$phpCode, $mappings] = $this->portable(
            $target,
            $this->stripSymbolMeta ? SymbolMetaStripper::strip($code->phpCode) : $code->phpCode,
            $code->mappings,
        );
        $this->put(SourceMapSiblings::sourceFile($target), $artifact->phelCode);
        // Without the meta the lines are others than in the source map.
        if ($artifact->hasSourceMap && !$this->stripSymbolMeta) {
            $this->put(SourceMapSiblings::mapFile($target), $mappings);
        } else {
            $this->fileIo->removeFile(SourceMapSiblings::mapFile($target));
        }

        $this->written[$target] = true;

        return $phpCode;
    }

    /**
     * @return array{string, string} the content of a built file and its source map
     */
    private function portable(string $target, string $phpCode, string $mappings): array
    {
        $phpCode = BuiltFilePreamble::prepend($phpCode);
        if (!$this->sourcePaths instanceof ArtifactSourcePaths) {
            return [$phpCode, $mappings];
        }

        $portable = $this->sourcePaths->rewriteWithMap($phpCode, $target, $mappings);

        return [$portable['code'], $portable['map']];
    }

    private function put(string $file, string $content): void
    {
        if (is_file($file) && file_get_contents($file) === $content) {
            return;
        }

        $this->fileIo->putContents($file, $content);
        if (function_exists('opcache_invalidate') && str_starts_with($content, '<?php')) {
            @opcache_invalidate($file, true);
            @opcache_compile_file($file);
        }
    }

    private function isBuilt(string $file): bool
    {
        return is_file($file) && BuiltFilePreamble::isPresent((string) file_get_contents($file, length: 100));
    }
}
