<?php

declare(strict_types=1);

namespace Phel\Api\Application;

use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\TypeInterface;

use function mb_strlen;

/**
 * A place in a source, counted from 1 as editors do, asked against forms whose
 * columns count from 0.
 *
 * @internal
 */
final readonly class SourcePoint
{
    private int $column;

    public function __construct(
        private int $line,
        int $col,
    ) {
        $this->column = $col - 1;
    }

    /**
     * On the symbol or right behind it, where the caret rests after typing it.
     */
    public function isOn(Symbol $symbol): bool
    {
        $start = $symbol->getStartLocation();

        return $start instanceof SourceLocation
            && $start->getLine() === $this->line
            && $this->column >= $start->getColumn()
            && $this->column <= self::endColumn($symbol, $start);
    }

    /**
     * Between the brackets of the form. Yes for a form without a location, as a macro makes it.
     */
    public function isIn(mixed $form): bool
    {
        $start = $form instanceof TypeInterface ? $form->getStartLocation() : null;
        $end = $form instanceof TypeInterface ? $form->getEndLocation() : null;
        if (!$start instanceof SourceLocation || !$end instanceof SourceLocation) {
            return true;
        }

        return $this->isAfter($start->getLine(), $start->getColumn())
            && ($this->line < $end->getLine() || ($this->line === $end->getLine() && $this->column < $end->getColumn()));
    }

    public function isBefore(TypeInterface $form): bool
    {
        $start = $form->getStartLocation();

        return $start instanceof SourceLocation && !$this->isAfter($start->getLine(), $start->getColumn());
    }

    /**
     * A form that a macro or the reader made can lack a place.
     */
    public static function hasPlace(mixed $form): bool
    {
        return $form instanceof TypeInterface
            && $form->getStartLocation() instanceof SourceLocation
            && $form->getEndLocation() instanceof SourceLocation;
    }

    /**
     * The reader always notes an end; the length counts for a symbol that a macro made.
     */
    public static function endColumn(Symbol $symbol, SourceLocation $start): int
    {
        $end = $symbol->getEndLocation();

        return $end instanceof SourceLocation
            ? $end->getColumn()
            : $start->getColumn() + mb_strlen($symbol->getName());
    }

    private function isAfter(int $line, int $column): bool
    {
        return $this->line > $line || ($this->line === $line && $this->column > $column);
    }
}
