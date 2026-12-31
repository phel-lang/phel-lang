<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Closure;
use Phel\Build\Domain\Extractor\DirectoryAccess;
use Phel\Build\Domain\Extractor\ExcludedScanPaths;
use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Build\Domain\Extractor\NamespaceFileGrouper;
use Phel\Build\Domain\Extractor\NamespaceSorterInterface;
use Phel\Build\Domain\Extractor\SourcePathResolver;
use Phel\Build\Domain\Extractor\SourcePrecedence;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Compiler\Domain\Analyzer\Ast\InNsNode;
use Phel\Compiler\Domain\Analyzer\Ast\NsNode;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Compiler\Domain\Lexer\Exceptions\LexerValueException;
use Phel\Compiler\Domain\Parser\Exceptions\AbstractParserException;
use Phel\Compiler\Domain\Reader\Exceptions\ReaderException;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Symbol;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\Parser\Node\NodeInterface;
use Phel\Shared\Parser\Node\TriviaNodeInterface;
use Phel\Shared\PathContainment;
use Phel\Shared\PhelFiles;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RegexIterator;
use RuntimeException;
use SplFileInfo;
use UnexpectedValueException;

use function array_any;
use function array_values;
use function in_array;
use function is_array;

/**
 * @internal
 */
final readonly class NamespaceExtractor implements NamespaceExtractorInterface
{
    private NamespaceFileGrouper $grouper;

    private ExcludedScanPaths $excludedPaths;

    /**
     * @param (Closure(string): void)|null $warningWriter
     * @param string                       $projectRoot   see {@see self::holdsProjectRoot()}
     * @param list<string>                 $ignoredPaths  see {@see self::isIgnored()}
     */
    public function __construct(
        private CompilerFacadeInterface $compilerFacade,
        NamespaceSorterInterface $namespaceSorter,
        private FileContentsIoInterface $fileIo,
        ?ExcludedScanPaths $excludedPaths = null,
        ?Closure $warningWriter = null,
        private SourcePrecedence $precedence = new SourcePrecedence(),
        private string $projectRoot = '',
        private array $ignoredPaths = [],
        private PathContainment $paths = new PathContainment(),
    ) {
        $this->grouper = new NamespaceFileGrouper($namespaceSorter, $warningWriter);
        $this->excludedPaths = $excludedPaths ?? ExcludedScanPaths::none();
    }

    /**
     * @throws ExtractorException
     * @throws CompilerException      when the file's ns form does not analyze
     * @throws MissingNsFormException when the file does not start with an ns form
     * @throws AnalyzerException      when its first form is not ns and fails otherwise
     */
    public function getNamespaceFromFile(string $path): NamespaceInformation
    {
        try {
            $content = $this->fileIo->getContents($path);
        } catch (RuntimeException $runtimeException) {
            // A file listed by a directory scan can be gone by the time it is
            // read - another process writing a temp `.phel` and removing it
            // again is enough. Raise the module's own exception so the scan in
            // findAllNs() skips it, exactly as it already skips a file it
            // cannot parse. A caller asking for one specific file still gets a
            // thrown exception; only the scan swallows it.
            throw ExtractorException::cannotReadFile($path, $runtimeException);
        }

        // Indexing a file is not compiling it: its deprecations are reported
        // by the compile that loads it, never by a scan that only read its
        // `ns` form while some other source was being compiled (#3381). Its
        // refers are checked by that compile too, once their namespaces load.
        return $this->compilerFacade->withoutDeprecations(
            fn(): NamespaceInformation => $this->compilerFacade->withoutReferChecks(
                fn(): NamespaceInformation => $this->extractFromContent($content, $path),
            ),
        );
    }

    /**
     * @param list<string> $directories
     *
     * @throws ExtractorException
     *
     * @return list<NamespaceInformation>
     */
    public function getNamespacesFromDirectories(array $directories, bool $failOnInvalidNsForm = false): array
    {
        // Source and vendor dirs overlap in a Composer install (Phel's own
        // stdlib is in both), so the same file can be reached twice.
        $allInfos = [];
        foreach ($directories as $directory) {
            foreach ($this->findAllNs($directory, $failOnInvalidNsForm) as $info) {
                $allInfos[$info->getFile()] ??= $info;
            }
        }

        return $this->grouper->groupAndSort($this->precedence->apply(array_values($allInfos), $directories));
    }

    /**
     * @throws ExtractorException
     * @throws CompilerException
     */
    private function extractFromContent(string $content, string $path): NamespaceInformation
    {
        try {
            // Named, not lexed as an anonymous string, so an error in the `ns`
            // form reports names a place the user can open (#3262).
            $tokenStream = $this->compilerFacade->lexString($content, $path);
            do {
                $parseTree = $this->compilerFacade->parseNext($tokenStream);
            } while ($parseTree instanceof TriviaNodeInterface);

            if (!$parseTree instanceof NodeInterface) {
                throw ExtractorException::cannotReadFile($path);
            }

            $readerResult = $this->compilerFacade->read($parseTree);
            $ast = $readerResult->getAst();
            $globalEnvironment = $this->compilerFacade->getGlobalEnvironment();
            $snapshot = $globalEnvironment->snapshot();
            try {
                $node = $this->compilerFacade->analyze($ast, $this->compilerFacade->emptyNodeEnvironment());
            } catch (AnalyzerException $analyzerException) {
                $globalEnvironment->restore($snapshot);
                if (!$this->isNsForm($ast)) {
                    if ($analyzerException->isUnresolvedSymbol()) {
                        throw MissingNsFormException::inFile($path, $analyzerException);
                    }

                    throw $analyzerException;
                }

                // With its snippet, so it prints with the file and line of the
                // `ns` form wherever it surfaces, and a scan can tell it apart.
                throw new CompilerException($analyzerException, $readerResult->getCodeSnippet());
            }

            // Reading which namespace a file has does not enter it. A REPL
            // started in the last file that changed, without its helpers. The
            // aliases stay: when a build keeps the compiled file of a namespace,
            // it compiles a changed part of it with them.
            $globalEnvironment->setNs($snapshot['ns']);

            if ($node instanceof NsNode) {
                $realFile = realpath($path);

                return new NamespaceInformation(
                    $realFile !== false ? $realFile : $path,
                    $node->getNamespace(),
                    array_values(array_unique(array_map(
                        static fn(Symbol $s): string => $s->getFullName(),
                        $node->getRequireNs(),
                    ))),
                    isPrimaryDefinition: true,
                );
            }

            if ($node instanceof InNsNode) {
                $realFile = realpath($path);
                $namespace = $node->getNamespace();

                return new NamespaceInformation(
                    $realFile !== false ? $realFile : $path,
                    $namespace,
                    ($namespace === 'phel.core') ? [] : ['phel.core'],
                    isPrimaryDefinition: false,
                );
            }

            throw ExtractorException::cannotExtractNamespaceFromPath($path);
        } catch (AbstractParserException|ReaderException|LexerValueException $e) {
            // With its snippet, as below, so that it prints with its place.
            throw ExtractorException::cannotParseFile($path, new CompilerException($e, $e->getCodeSnippet()));
        }
    }

    /**
     * A build that leaves the path out on purpose does not need to read it. The
     * other strict scans follow the same list.
     */
    private function isIgnored(string $path): bool
    {
        return array_any($this->ignoredPaths, fn(string $ignored): bool => $this->paths->contains($path, $ignored));
    }

    /**
     * A scan of the project root, or of a directory above it, meets directories
     * that are not the project's, such as the volume of a database.
     */
    private function holdsProjectRoot(string $directory): bool
    {
        $projectRoot = realpath($this->projectRoot);

        return $this->projectRoot !== '' && $projectRoot !== false
            && ($projectRoot === $directory || $this->paths->isUnder($projectRoot, $directory));
    }

    private function isNsForm(mixed $ast): bool
    {
        if (!$ast instanceof PersistentListInterface) {
            return false;
        }

        $head = $ast->first();

        return $head instanceof Symbol && in_array($head->getName(), [Symbol::NAME_NS, Symbol::NAME_IN_NS], true);
    }

    /**
     * @throws ExtractorException
     *
     * @return list<NamespaceInformation>
     */
    private function findAllNs(string $directory, bool $failOnInvalidNsForm): array
    {
        $realpath = SourcePathResolver::resolve($directory);
        if ($realpath === null) {
            return [];
        }

        if (!is_dir($realpath)) {
            return [];
        }

        if ($failOnInvalidNsForm && DirectoryAccess::isLocked($realpath)) {
            throw ExtractorException::cannotReadDirectory($realpath);
        }

        try {
            $unreadable = null;
            $directoryIterator = new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($realpath, RecursiveDirectoryIterator::SKIP_DOTS),
                function (mixed $current) use ($realpath, &$unreadable): bool {
                    if (!$current instanceof SplFileInfo || !$current->isDir()) {
                        return true;
                    }

                    if ($this->excludedPaths->shouldPruneDirectory($current->getFilename(), $current->getPathname(), $realpath)) {
                        return false;
                    }

                    if (!$current->isLink() && DirectoryAccess::isLocked($current->getPathname()) && !$this->isIgnored($current->getPathname() . DIRECTORY_SEPARATOR)) {
                        $unreadable ??= $current->getPathname();
                    }

                    return true;
                },
            );
            $iterator = new RecursiveIteratorIterator($directoryIterator, flags: RecursiveIteratorIterator::CATCH_GET_CHILD);
            $phelIterator = new RegexIterator($iterator, '/^.+\.(phel|cljc)$/is', RegexIterator::GET_MATCH);

            $files = [];
            foreach ($phelIterator as $file) {
                if (!is_array($file)) {
                    continue;
                }

                /** @var array<int, string> $file */
                if ($this->excludedPaths->contains($file[0], $realpath)) {
                    continue;
                }

                $files[] = $file[0];
            }

            if ($failOnInvalidNsForm && $unreadable !== null && !$this->holdsProjectRoot($realpath)) {
                throw ExtractorException::cannotReadDirectory($unreadable);
            }

            $result = [];
            foreach (SourcePathResolver::inOrder($files) as $file) {
                try {
                    $result[] = $this->getNamespaceFromFile($file);
                } catch (AnalyzerException|ExtractorException|MissingNsFormException $exception) {
                    // A missing `)` in the first form is an ns form that does not compile.
                    // Another first form is no Phel file, such as the `.cljc` of a package.
                    clearstatcache(true, $file);
                    if ($failOnInvalidNsForm && is_file($file) && !is_readable($file) && !$this->isIgnored($file)) {
                        throw $exception;
                    }

                    $cause = $exception->getPrevious();
                    if ($failOnInvalidNsForm && $cause instanceof CompilerException && PhelFiles::startsWithNsForm($file)) {
                        throw $cause;
                    }

                    // Skip files that cannot be parsed/lexed, or whose first
                    // form is not ns and does not analyse, so one stray file
                    // in a scanned directory does not abort the whole scan
                    // (e.g. `phel eval` in a cwd holding unrelated Clojure
                    // checkouts, #3484). Asking for one specific file still
                    // throws.
                    continue;
                } catch (CompilerException $compilerException) {
                    if ($failOnInvalidNsForm) {
                        throw $compilerException;
                    }

                    continue;
                }
            }
        } catch (UnexpectedValueException) {
            // The directory itself cannot be read (e.g., permission denied).
            // This can happen with system-protected directories in temp paths
            return [];
        }

        return $result;
    }
}
