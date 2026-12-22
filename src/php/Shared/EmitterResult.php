<?php

declare(strict_types=1);

namespace Phel\Shared;

use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\SourceMap\InlineSourceMapComments;

/**
 * @phpstan-import-type DeprecationRecord from CompilerFacadeInterface
 */
final readonly class EmitterResult
{
    /**
     * @param list<DeprecationRecord> $deprecations   the notices this compile found, raised or not (#3222)
     * @param list<string>            $usedNamespaces the namespaces whose definitions the source uses
     */
    public function __construct(
        private bool $enableSourceMaps,
        private string $phpCode,
        private string $sourceMap,
        private string $source,
        private array $deprecations = [],
        private array $usedNamespaces = [],
    ) {}

    /**
     * @param list<DeprecationRecord> $deprecations
     */
    public function withDeprecations(array $deprecations): self
    {
        return new self($this->enableSourceMaps, $this->phpCode, $this->sourceMap, $this->source, $deprecations, $this->usedNamespaces);
    }

    /**
     * @param list<string> $usedNamespaces
     */
    public function withUsedNamespaces(array $usedNamespaces): self
    {
        return new self($this->enableSourceMaps, $this->phpCode, $this->sourceMap, $this->source, $this->deprecations, $usedNamespaces);
    }

    /**
     * Whose macros, types and inlined functions the code can hold. Also a
     * namespace that the source does not require, but names in full.
     *
     * @return list<string>
     */
    public function getUsedNamespaces(): array
    {
        return $this->usedNamespaces;
    }

    /**
     * The deprecation notices found while compiling this source, whether or
     * not the flag let them be raised, so a cache can replay them on a hit.
     *
     * @return list<DeprecationRecord>
     */
    public function getDeprecations(): array
    {
        return $this->deprecations;
    }

    public function getPhpCode(): string
    {
        return $this->phpCode;
    }

    public function getSourceMap(): string
    {
        return $this->sourceMap;
    }

    public function getCodeWithSourceMap(): string
    {
        if ($this->enableSourceMaps) {
            return (
                InlineSourceMapComments::filenameComment($this->source) . "\n"
                . InlineSourceMapComments::MAPPINGS_PREFIX . $this->sourceMap . "\n"
                . $this->phpCode
            );
        }

        return $this->phpCode;
    }
}
