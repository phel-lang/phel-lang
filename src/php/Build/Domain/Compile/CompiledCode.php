<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Phel\Shared\SourceMap\InlineSourceMapComments;

use function count;
use function explode;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * The content of a file of the compile cache, taken apart for an artifact, which
 * has its source map in a file of its own.
 *
 * @internal
 */
final readonly class CompiledCode
{
    public function __construct(
        public string $phpCode,
        public string $mappings,
    ) {}

    public static function fromCacheFile(string $content): self
    {
        // The first line has the entry of the cache behind the opening tag.
        $phpCode = (string) preg_replace('/\A<\?php[^\n]*\n/', '', $content, 1);

        $parts = explode("\n", $phpCode, 3);
        if (count($parts) === 3
            && str_starts_with($parts[0], InlineSourceMapComments::FILENAME_PREFIX)
            && str_starts_with($parts[1], InlineSourceMapComments::MAPPINGS_PREFIX)
        ) {
            return new self($parts[2], substr($parts[1], strlen(InlineSourceMapComments::MAPPINGS_PREFIX)));
        }

        return new self($phpCode, '');
    }
}
