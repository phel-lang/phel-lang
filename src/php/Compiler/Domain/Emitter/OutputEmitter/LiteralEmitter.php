<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter;

use DateTimeImmutable;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Collections\HashSet\PersistentHashSetInterface;
use Phel\Lang\Collections\LinkedList\PersistentListInterface;
use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\Collections\Vector\PersistentVector;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\SourceLocation;
use Phel\Lang\Symbol;
use Phel\Lang\UUID;
use Phel\Shared\FloatFormatter;
use Phel\Shared\Printer\PrinterInterface;
use RuntimeException;

use function addslashes;
use function count;
use function is_array;
use function is_bool;
use function is_float;
use function is_infinite;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function str_replace;

/**
 * @internal
 */
final readonly class LiteralEmitter
{
    public function __construct(
        private OutputEmitterInterface $outputEmitter,
        private PrinterInterface $printer,
    ) {}

    public function emitLiteral(mixed $x): void
    {
        if (is_float($x)) {
            $this->emitFloat($x);
        } elseif (is_int($x)) {
            $this->emitInt($x);
        } elseif (is_string($x)) {
            $this->emitStr($x);
        } elseif ($x === null) {
            $this->emitNull();
        } elseif (is_bool($x)) {
            $this->emitBool($x);
        } elseif ($x instanceof Keyword) {
            $this->emitKeyword($x);
        } elseif ($x instanceof Symbol) {
            $this->emitSymbol($x);
        } elseif ($x instanceof PersistentMapInterface) {
            $this->emitMap($x);
        } elseif ($x instanceof PersistentHashSetInterface) {
            $this->emitSet($x);
        } elseif ($x instanceof PersistentVector) {
            $this->emitVector($x);
        } elseif ($x instanceof PersistentListInterface) {
            $this->emitList($x);
        } elseif ($x instanceof DateTimeImmutable) {
            $this->emitDateTime($x);
        } elseif ($x instanceof Ratio) {
            $this->emitRatio($x);
        } elseif ($x instanceof BigInt) {
            $this->emitBigInt($x);
        } elseif ($x instanceof BigDecimal) {
            $this->emitBigDecimal($x);
        } elseif ($x instanceof UUID) {
            $this->emitUUID($x);
        } elseif (is_array($x)) {
            $this->emitArray($x);
        } else {
            $typeName = get_debug_type($x);

            throw new RuntimeException('literal not supported: ' . $typeName);
        }

        if ($x instanceof Symbol
            || $x instanceof PersistentMapInterface
            || $x instanceof PersistentHashSetInterface
            || $x instanceof PersistentVector
            || $x instanceof PersistentListInterface
        ) {
            $this->emitMeta($x->getMeta());
        }
    }

    /**
     * @param ?PersistentMapInterface<mixed, mixed> $meta
     */
    private function emitMeta(?PersistentMapInterface $meta): void
    {
        if (!$meta instanceof PersistentMapInterface) {
            return;
        }

        // Code cannot hold a function or an atom. The form is still worth having without it.
        $literal = $meta;
        foreach ($meta as $key => $value) {
            if (!$this->isLiteral($key) || !$this->isLiteral($value)) {
                $literal = $literal->remove($key);
            }
        }

        if (count($literal) === 0) {
            return;
        }

        $this->outputEmitter->emitStr('->withMeta(');
        $this->outputEmitter->emitLiteral($literal);
        $this->outputEmitter->emitStr(')');
    }

    private function isLiteral(mixed $x): bool
    {
        if (is_array($x)
            || $x instanceof PersistentHashSetInterface
            || $x instanceof PersistentVector
            || $x instanceof PersistentListInterface
        ) {
            foreach ($x as $value) {
                if (!$this->isLiteral($value)) {
                    return false;
                }
            }

            return true;
        }

        if ($x instanceof PersistentMapInterface) {
            foreach ($x as $key => $value) {
                if (!$this->isLiteral($key) || !$this->isLiteral($value)) {
                    return false;
                }
            }

            return true;
        }

        return $x === null
            || is_scalar($x)
            || $x instanceof Keyword
            || $x instanceof Symbol
            || $x instanceof DateTimeImmutable
            || $x instanceof Ratio
            || $x instanceof BigInt
            || $x instanceof BigDecimal
            || $x instanceof UUID;
    }

    private function emitDateTime(DateTimeImmutable $x): void
    {
        // Emit an expression that reconstructs the exact instant and timezone.
        // RFC 3339 with microseconds preserves both.
        $iso = $x->format('Y-m-d\\TH:i:s.uP');
        $this->outputEmitter->emitStr('(new \\DateTimeImmutable("' . addslashes($iso) . '"))');
    }

    private function emitBigInt(BigInt $x): void
    {
        $this->outputEmitter->emitStr(
            '\Phel\Lang\BigInt::fromString("' . $x->__toString() . '")',
            $x->getStartLocation(),
        );
    }

    private function emitUUID(UUID $x): void
    {
        $this->outputEmitter->emitStr(
            '\Phel\Lang\UUID::fromString("' . $x->__toString() . '")',
            $x->getStartLocation(),
        );
    }

    private function emitBigDecimal(BigDecimal $x): void
    {
        $this->outputEmitter->emitStr(
            '\Phel\Lang\BigDecimal::fromString("' . $x->toPlainString() . '")',
            $x->getStartLocation(),
        );
    }

    private function emitRatio(Ratio $x): void
    {
        $this->outputEmitter->emitStr(
            '\Phel\Lang\Ratio::create('
            . '\Phel\Lang\BigInt::fromString("' . $x->numerator()->__toString() . '"), '
            . '\Phel\Lang\BigInt::fromString("' . $x->denominator()->__toString() . '")'
            . ')',
            $x->getStartLocation(),
        );
    }

    private function emitFloat(float $x): void
    {
        $this->outputEmitter->emitStr($this->formatFloatLiteral($x));
    }

    private function formatFloatLiteral(float $x): string
    {
        if (is_nan($x)) {
            return 'NAN';
        }

        if (is_infinite($x)) {
            return $x > 0 ? 'INF' : '-INF';
        }

        return FloatFormatter::format($x);
    }

    private function emitInt(int $x): void
    {
        // PHP's own parser cannot represent PHP_INT_MIN as a literal: `-9223372036854775808`
        // is parsed as `-(9223372036854775808)`, and the unsigned magnitude overflows int
        // to a float, yielding `-9.2e18` instead of the expected int. Emit an expression
        // that stays int-valued at evaluation time.
        if ($x === PHP_INT_MIN) {
            $this->outputEmitter->emitStr('(-9223372036854775807 - 1)');

            return;
        }

        $this->outputEmitter->emitStr((string) $x);
    }

    /**
     * The readable printer writes Phel/Clojure syntax, which leaves `$`
     * unescaped (#4010). Inside a PHP double-quoted literal `$` starts
     * variable interpolation, so escape it here. Every `$` in the printed
     * text is a literal one: the printer's own escapes never contain it,
     * and a preceding backslash always belongs to a complete escape.
     */
    private function emitStr(string $x): void
    {
        $this->outputEmitter->emitStr(str_replace('$', '\\$', $this->printer->print($x)));
    }

    private function emitNull(): void
    {
        $this->outputEmitter->emitStr('null');
    }

    private function emitBool(bool $x): void
    {
        $this->outputEmitter->emitStr($x ? 'true' : 'false');
    }

    private function emitKeyword(Keyword $x): void
    {
        $name = PhpStringEscape::doubleQuoted($x->getName());

        if ($x->getNamespace() !== null) {
            $code = '\Phel\Lang\Keyword::create("' . $name . '", "' . PhpStringEscape::doubleQuoted($x->getNamespace()) . '")';
        } elseif (str_contains($x->getName(), '/') && $x->getName() !== '/') {
            // `create` splits a slashed name into ns/name; an unqualified
            // keyword whose name contains `/` must round-trip verbatim.
            $code = '\Phel\Lang\Keyword::createForNamespace(null, "' . $name . '")';
        } else {
            $code = '\Phel\Lang\Keyword::create("' . $name . '")';
        }

        $this->outputEmitter->emitStr($code, $x->getStartLocation());
    }

    private function emitSymbol(Symbol $x): void
    {
        $factory = $x->isGenerated() ? 'createGenerated' : 'create';
        $this->outputEmitter->emitStr(
            '(\Phel\Lang\Symbol::' . $factory . '("' . PhpStringEscape::doubleQuoted($x->getFullName()) . '"))',
            $x->getStartLocation(),
        );
    }

    /**
     * @param PersistentMapInterface<mixed, mixed> $x
     */
    private function emitMap(PersistentMapInterface $x): void
    {
        $count = count($x);
        $this->outputEmitter->emitStr('\Phel::map(', $x->getStartLocation());
        if ($count > 0) {
            $this->outputEmitter->increaseIndentLevel();
            $this->outputEmitter->emitLine();
        }

        $i = 0;
        foreach ($x as $key => $value) {
            $this->outputEmitter->emitLiteral($key);
            $this->outputEmitter->emitStr(', ', $x->getStartLocation());
            $this->outputEmitter->emitLiteral($value);
            if ($i < $count - 1) {
                $this->outputEmitter->emitStr(',', $x->getStartLocation());
            }

            $this->outputEmitter->emitLine();
            ++$i;
        }

        if ($count > 0) {
            $this->outputEmitter->decreaseIndentLevel();
        }

        $this->outputEmitter->emitStr(')', $x->getStartLocation());
    }

    /**
     * @param PersistentListInterface<mixed> $x
     */
    private function emitList(PersistentListInterface $x): void
    {
        $this->emitCollectionLiteral('\Phel::list([', $x, count($x), $x->getStartLocation());
    }

    /**
     * @param PersistentHashSetInterface<mixed> $x
     */
    private function emitSet(PersistentHashSetInterface $x): void
    {
        $this->emitCollectionLiteral('\Phel::set([', $x, count($x), $x->getStartLocation());
    }

    /**
     * @param PersistentVector<mixed> $x
     */
    private function emitVector(PersistentVector $x): void
    {
        $this->emitCollectionLiteral('\Phel::vector([', $x, count($x), $x->getStartLocation());
    }

    /**
     * Emit a `\Phel::<ctor>([ … ])` collection literal: the opening token,
     * one indented `emitLiteral` line per element (comma-separated), then the
     * closing `])`. Shared by list / vector / set, which differ only in the
     * constructor token. A manual element counter is used so a set — whose
     * iteration does not yield integer keys — renders identically to the
     * sequential collections.
     *
     * @param iterable<mixed> $values
     */
    private function emitCollectionLiteral(string $open, iterable $values, int $count, ?SourceLocation $loc): void
    {
        $this->outputEmitter->emitStr($open, $loc);

        if ($count > 0) {
            $this->outputEmitter->increaseIndentLevel();
            $this->outputEmitter->emitLine();
        }

        $i = 0;
        foreach ($values as $value) {
            $this->outputEmitter->emitLiteral($value);
            if ($i < $count - 1) {
                $this->outputEmitter->emitStr(',', $loc);
            }

            $this->outputEmitter->emitLine();
            ++$i;
        }

        if ($count > 0) {
            $this->outputEmitter->decreaseIndentLevel();
        }

        $this->outputEmitter->emitStr('])', $loc);
    }

    /**
     * @param array<array-key, mixed> $x
     */
    private function emitArray(array $x): void
    {
        $this->outputEmitter->emitStr('[');
        $count = count($x);
        $index = 0;
        foreach ($x as $key => $value) {
            $this->outputEmitter->emitLiteral($key);
            $this->outputEmitter->emitStr(' => ');
            $this->outputEmitter->emitLiteral($value);
            if ($index < $count - 1) {
                $this->outputEmitter->emitStr(', ');
            }

            ++$index;
        }

        $this->outputEmitter->emitStr(']');
    }
}
