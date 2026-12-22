<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use Phel\Compiler\Domain\Analyzer\AnalyzerInterface;
use Phel\Compiler\Domain\Analyzer\Ast\LoadNode;
use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Compiler\Domain\Analyzer\Exceptions\AnalyzerException;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Shared\Exceptions\ErrorCode;

use function get_debug_type;
use function is_string;
use function sprintf;
use function str_ends_with;
use function str_starts_with;

/**
 * (load path).
 *
 * Runs a Phel source file in the namespace of the caller. A path that starts
 * with `/` begins at a source directory, any other one at the directory of the
 * file with the `ns` form (see {@see \Phel\Shared\LoadedSourceLocator}).
 *
 * @internal
 */
final readonly class LoadSymbol implements SpecialFormAnalyzerInterface
{
    private const string EXTENSION = '.phel';

    public function __construct(
        private AnalyzerInterface $analyzer,
    ) {}

    public function analyze(PersistentListInterface $list, NodeEnvironmentInterface $env): LoadNode
    {
        $path = $this->extractPath($list);
        $error = $this->findError($path);
        if ($error !== null) {
            throw AnalyzerException::withLocation($error, $list);
        }

        return new LoadNode($env, $path, $this->analyzer->getNamespace(), $list->getStartLocation());
    }

    private function findError(string $path): ?string
    {
        return match (true) {
            $path === '' => "'load path must not be empty",
            str_ends_with($path, self::EXTENSION) => sprintf("'load path must not include the '%s' extension, got: %s", self::EXTENSION, $path),
            str_starts_with($path, './'), str_starts_with($path, '../') => sprintf(
                "'load path must not start with './' or '../'; use a relative or classpath-absolute path, got: %s",
                $path,
            ),
            default => null,
        };
    }

    /**
     * @param PersistentListInterface<mixed> $list
     */
    private function extractPath(PersistentListInterface $list): string
    {
        $listCount = $list->count();

        if ($listCount < 2) {
            throw AnalyzerException::withLocation("'load requires exactly 1 argument (the file path)", $list, errorCode: ErrorCode::ARITY_ERROR);
        }

        if ($listCount > 2) {
            throw AnalyzerException::withLocation("'load requires exactly 1 argument, got " . ($listCount - 1), $list, errorCode: ErrorCode::ARITY_ERROR);
        }

        $path = $list->get(1);

        if (!is_string($path)) {
            throw AnalyzerException::withLocation("First argument of 'load must be a string, got: " . get_debug_type($path), $list, errorCode: ErrorCode::TYPE_ERROR);
        }

        return $path;
    }
}
