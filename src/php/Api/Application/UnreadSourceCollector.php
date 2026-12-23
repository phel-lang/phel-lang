<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Shared\Api\Location;
use Phel\Shared\Api\UnreadSource;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Munge;

use function array_map;
use function array_unique;
use function array_values;
use function preg_match_all;
use function str_contains;

/**
 * Collects what a rename cannot vouch for while the files of a project are read.
 *
 * @phpstan-import-type Extraction from SymbolExtractor
 * @phpstan-import-type Requires from SymbolExtractor
 *
 * @internal
 */
final class UnreadSourceCollector
{
    /** @var list<array{file: string, text: string, namespace: string, line: int, hasAliases: bool}> */
    private array $broken = [];

    /** @var list<array{file: string, text: string, namespace: string}> files that start with `in-ns` */
    private array $parts = [];

    /**
     * @param Extraction $extraction
     */
    public function add(string $file, string $text, array $extraction): void
    {
        $namespace = Munge::canonicalNs($extraction['namespace']);
        if ($extraction['brokenLine'] !== null) {
            $this->broken[] = [
                'file' => $file,
                'text' => $text,
                'namespace' => $namespace,
                'line' => $extraction['brokenLine'],
                'hasAliases' => $extraction['hasAliases'],
            ];
        }

        if ($namespace !== '' && !$extraction['namespaceLocation'] instanceof Location) {
            $this->parts[] = ['file' => $file, 'text' => $text, 'namespace' => $namespace];
        }
    }

    /**
     * @param array<string, Requires> $namespaceRequires by canonical namespace
     *
     * @return list<UnreadSource>
     */
    public function sources(array $namespaceRequires): array
    {
        $sources = [];
        foreach ($this->broken as ['file' => $file, 'text' => $text, 'namespace' => $namespace, 'line' => $line, 'hasAliases' => $hasAliases]) {
            $requires = $namespaceRequires[$namespace] ?? ['aliases' => [], 'refers' => [], 'imports' => []];
            $sources[] = new UnreadSource(
                $file,
                $text,
                new Location($file, $line, 1),
                $this->namespaces([...$this->wordsOf($text), ...array_values($requires['aliases']), ...array_values($requires['refers'])]),
                $hasAliases,
            );
        }

        return [...$sources, ...$this->partsWithoutAliases($namespaceRequires)];
    }

    /**
     * A file that starts with `in-ns` uses the aliases of the `ns` form in another
     * file. When that form is broken, nobody knows what `a/total` is.
     *
     * @param array<string, Requires> $namespaceRequires
     *
     * @return list<UnreadSource>
     */
    private function partsWithoutAliases(array $namespaceRequires): array
    {
        $sources = [];
        foreach ($this->parts as ['file' => $file, 'text' => $text, 'namespace' => $namespace]) {
            foreach ($this->broken as $broken) {
                $isNamespaceForm = $broken['namespace'] === $namespace
                    || ($broken['namespace'] === '' && !isset($namespaceRequires[$namespace]) && str_contains($broken['text'], $namespace));
                if (!$broken['hasAliases'] && $isNamespaceForm) {
                    $sources[] = new UnreadSource(
                        $file,
                        $text,
                        new Location($broken['file'], $broken['line'], 1),
                        $this->namespaces([...$this->wordsOf($text), ...$this->wordsOf($broken['text'])]),
                        hasAliases: false,
                    );

                    break;
                }
            }
        }

        return $sources;
    }

    /**
     * Every word, since each one can name a namespace.
     *
     * @return list<string>
     */
    private function wordsOf(string $text): array
    {
        preg_match_all('~[^\s()\[\]{}"`,@;\~^\'/]+~', $text, $words);

        return $words[0];
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function namespaces(array $names): array
    {
        return array_values(array_unique([CompilerConstants::PHEL_CORE_NAMESPACE, ...array_map(Munge::canonicalNs(...), $names)]));
    }
}
