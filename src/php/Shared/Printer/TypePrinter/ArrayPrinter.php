<?php

declare(strict_types=1);

namespace Phel\Shared\Printer\TypePrinter;

use ArrayObject;
use Phel\Shared\Printer\PrinterInterface;
use ReflectionReference;

use function array_keys;
use function count;
use function implode;
use function is_array;
use function sprintf;

/**
 * @implements TypePrinterInterface<array<int|string, mixed>>
 */
final readonly class ArrayPrinter implements TypePrinterInterface
{
    use ColorizeTrait;

    private const string COLOR = '0;37';

    /**
     * @param ArrayObject<string, true> $openReferences the array references being printed around this one
     */
    public function __construct(
        private PrinterInterface $printer,
        private bool $withColor = false,
        private ArrayObject $openReferences = new ArrayObject(),
    ) {}

    /**
     * @param array<int|string, mixed> $form
     */
    public function print(mixed $form): string
    {
        $arr = $this->isList($form)
            ? $this->formatValuesFromList($form)
            : $this->formatKeyValuesFromDict($form);

        return sprintf('<PHP-Array [%s]>', $this->colorize(implode(', ', $arr), self::COLOR));
    }

    /**
     * @param array<int|string, mixed> $form
     */
    private function isList(array $form): bool
    {
        return array_keys($form) === range(0, count($form) - 1);
    }

    /**
     * @param array<int|string, mixed> $form
     *
     * @return list<string>
     */
    private function formatValuesFromList(array $form): array
    {
        $result = [];
        foreach (array_keys($form) as $k) {
            $result[] = $this->printElement($form, $k);
        }

        return $result;
    }

    /**
     * @param array<int|string, mixed> $form
     *
     * @return list<string>
     */
    private function formatKeyValuesFromDict(array $form): array
    {
        $result = [];
        foreach (array_keys($form) as $k) {
            $result[] = sprintf('%s:%s', $this->printer->print($k), $this->printElement($form, $k));
        }

        return $result;
    }

    /**
     * An array can hold itself only through a reference, so each one is
     * followed once.
     *
     * @param array<int|string, mixed> $form
     */
    private function printElement(array $form, int|string $key): string
    {
        $reference = is_array($form[$key]) ? ReflectionReference::fromArrayElement($form, $key) : null;
        if (!$reference instanceof ReflectionReference) {
            return $this->printer->print($form[$key]);
        }

        $id = $reference->getId();
        if ($this->openReferences->offsetExists($id)) {
            return '#<cycle>';
        }

        $this->openReferences->offsetSet($id, true);
        try {
            return $this->printer->print($form[$key]);
        } finally {
            $this->openReferences->offsetUnset($id);
        }
    }
}
