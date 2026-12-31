<?php

declare(strict_types=1);

namespace Phel\Shared\Printer\TypePrinter;

use Phel\Lang\Collections\LazySeq\LazySeqConfig;
use Phel\Lang\Collections\LazySeq\LazySeqInterface;
use Phel\Shared\Printer\PrinterInterface;

/**
 * @implements TypePrinterInterface<LazySeqInterface<mixed>>
 */
final readonly class LazySeqPrinter implements TypePrinterInterface
{
    use RealizedElementsTrait;

    /**
     * @param bool $realizedOnly print only what is already realized, never running user code
     */
    public function __construct(
        private PrinterInterface $printer,
        private bool $realizedOnly = false,
    ) {}

    /**
     * @param LazySeqInterface<mixed> $form
     */
    public function print(mixed $form): string
    {
        if ($this->realizedOnly) {
            return $this->printRealized($form);
        }

        // Realize up to REPL_DISPLAY_LIMIT elements to prevent infinite realization
        $values = [];
        $count = 0;
        $limit = LazySeqConfig::REPL_DISPLAY_LIMIT;

        foreach ($form as $value) {
            if ($count >= $limit) {
                $values[] = '...';
                break;
            }

            $values[] = $this->printer->print($value);
            ++$count;
        }

        // `(...)`, as `ConsPrinter` and `PersistentListPrinter` already print.
        // The old `@[...]` did not round-trip: `@` is the deref reader macro,
        // so reading `@[2 3]` back produced `(deref [2 3])` rather than the
        // sequence it printed (#3113). Clojure prints the realized view the
        // same way, and a lazy sequence is a seq, not a vector.
        return '(' . implode(' ', $values) . ')';
    }

    /**
     * @param LazySeqInterface<mixed> $form
     */
    private function printRealized(LazySeqInterface $form): string
    {
        [$elements, $more] = $this->realizedElements($form, LazySeqConfig::REPL_DISPLAY_LIMIT);
        $values = array_map($this->printer->print(...), $elements);
        if ($more) {
            $values[] = '...';
        }

        return '(' . implode(' ', $values) . ')';
    }
}
