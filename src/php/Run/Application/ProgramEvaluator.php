<?php

declare(strict_types=1);

namespace Phel\Run\Application;

use Phel\Shared\Facade\BuildFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceInformation;

/**
 * Evaluates the files of a program. A server runs in the file it was started
 * with until a signal stops it, and PHP then writes no cache index any more. So
 * the index is saved before, or each start would compile everything again.
 *
 * @internal
 */
final readonly class ProgramEvaluator
{
    public function __construct(
        private BuildFacadeInterface $buildFacade,
    ) {}

    /**
     * @param list<NamespaceInformation> $files          in dependency order
     * @param string                     $entryNamespace the program starts with
     */
    public function evaluate(array $files, string $entryNamespace): void
    {
        $entryNamespace = Munge::canonicalNs($entryNamespace);
        foreach ($files as $file) {
            if (Munge::canonicalNs($file->getNamespace()) === $entryNamespace) {
                $this->buildFacade->flushCompiledCodeCache();
            }

            $this->buildFacade->evalFile($file->getFile());
        }
    }
}
