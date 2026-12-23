<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Shared\Api\Location;
use Throwable;

use function str_contains;

/**
 * Where the local under the cursor is bound. The project index only knows
 * global definitions.
 *
 * @internal
 */
final readonly class LocalBindingResolver
{
    public function __construct(
        private FormReader $formReader,
    ) {}

    /**
     * @param int $line 1-based line of the cursor
     * @param int $col  1-based column of the cursor
     */
    public function resolve(string $source, string $uri, int $line, int $col, string $word): ?Location
    {
        // A local has no namespace. Answering here skips the read of the whole
        // buffer below, which is most of the cost.
        if (str_contains($word, '/')) {
            return null;
        }

        $point = new SourcePoint($line, $col);

        try {
            $scopes = LocalScopes::of([$this->formReader->at($source, $uri, $line, $col)]);
        } catch (Throwable) {
            // No local is better than a broken editor.
            return null;
        }

        foreach ($scopes->symbols() as $symbol) {
            $binding = $symbol->getName() === $word && $point->isOn($symbol) ? $scopes->bindingOf($symbol) : null;
            if ($binding instanceof Symbol) {
                return $this->toLocation($uri, $binding);
            }
        }

        return null;
    }

    private function toLocation(string $uri, Symbol $binding): Location
    {
        $start = $binding->getStartLocation();
        $line = $start?->getLine() ?? 0;
        $column = $start?->getColumn() ?? 0;

        // Columns of the reader count from 0, those of a Location from 1.
        return new Location(
            uri: $uri,
            line: $line,
            col: $column + 1,
            endLine: $line,
            endCol: ($start instanceof SourceLocation ? SourcePoint::endColumn($binding, $start) : $column) + 1,
        );
    }
}
