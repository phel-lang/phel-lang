<?php

declare(strict_types=1);

namespace Phel\Shared\Printer\TypePrinter;

use Phel\Lang\Collections\LazySeq\Cons;
use Phel\Lang\Collections\LazySeq\LazySeqConfig;
use Phel\Shared\Printer\PrinterInterface;

/**
 * @implements TypePrinterInterface<Cons<mixed>>
 */
final readonly class ConsPrinter implements TypePrinterInterface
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
     * @param Cons<mixed> $form
     */
    public function print(mixed $form): string
    {
        if ($this->realizedOnly) {
            [$elements, $more] = $this->realizedElements($form, LazySeqConfig::REPL_DISPLAY_LIMIT);
            $values = array_map($this->printer->print(...), $elements);
            if ($more) {
                $values[] = '...';
            }

            return '(' . implode(' ', $values) . ')';
        }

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

        return '(' . implode(' ', $values) . ')';
    }
}
