<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel\Build\Domain\Extractor\ExtractorException;
use Phel\Build\Domain\Extractor\NamespaceExtractorInterface;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\Exceptions\MissingNsFormException;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFileNames;
use Phel\Shared\NamespaceInformation;

use function array_shift;
use function is_file;

/**
 * Files that belong to no project, found by the name of their namespace. Reading
 * the directory instead takes seconds when it is a home directory.
 *
 * @internal
 */
final readonly class LooseFiles
{
    public function __construct(
        private NamespaceExtractorInterface $namespaceExtractor,
    ) {}

    /**
     * Adds the files in the directory that these namespaces need, with what those
     * require. One that has another name is left out.
     *
     * @param array<string, NamespaceInformation> $known by namespace
     * @param list<string>                        $ns
     *
     * @return array<string, NamespaceInformation>
     */
    public function addTo(array $known, string $directory, array $ns): array
    {
        $seen = [];
        while ($ns !== []) {
            $namespace = Munge::canonicalNs(array_shift($ns));
            if (isset($seen[$namespace]) || isset($known[$namespace]) || isset($known[FrameworkNamespaces::clojureTarget($namespace) ?? ''])) {
                continue;
            }

            $seen[$namespace] = true;
            $info = $this->find($directory, $namespace);
            if ($info instanceof NamespaceInformation) {
                $known[$namespace] = $info;
                $ns = [...$ns, ...$info->getDependencies()];
            }
        }

        return $known;
    }

    private function find(string $directory, string $namespace): ?NamespaceInformation
    {
        foreach (NamespaceFileNames::of($namespace) as $name) {
            $file = $directory . '/' . $name;
            if (!is_file($file)) {
                continue;
            }

            try {
                $info = $this->namespaceExtractor->getNamespaceFromFile($file);
            } catch (CompilerException|ExtractorException|MissingNsFormException) {
                continue;
            }

            if ($info->isPrimaryDefinition() && Munge::canonicalNs($info->getNamespace()) === $namespace) {
                return $info;
            }
        }

        return null;
    }
}
