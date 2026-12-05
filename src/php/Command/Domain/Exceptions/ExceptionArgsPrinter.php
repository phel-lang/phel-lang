<?php

declare(strict_types=1);

namespace Phel\Command\Domain\Exceptions;

use Phel\Shared\Printer\PrinterInterface;
use Phel\Shared\ScalarCoercion;
use Throwable;

use function is_array;
use function is_bool;
use function is_object;
use function is_resource;
use function is_string;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class ExceptionArgsPrinter implements ExceptionArgsPrinterInterface
{
    private const int MAX_ARG_LENGTH = 200;

    private const int MAX_STRING_ARG_LENGTH = 15;

    public function __construct(
        private PrinterInterface $printer,
    ) {}

    /**
     * @param list<mixed> $frameArgs
     */
    public function parseArgsAsString(array $frameArgs): string
    {
        $argParts = array_map(
            fn($arg): string => $this->truncate($this->printArg($arg)),
            $frameArgs,
        );

        return $argParts !== [] ? ' ' . implode(' ', $argParts) : '';
    }

    /**
     * @param list<mixed> $args
     */
    public function buildPhpArgsString(array $args): string
    {
        $result = array_map(
            $this->buildPhpArg(...),
            $args,
        );

        return implode(', ', $result);
    }

    /**
     * The printer runs no lazy seq body, but a value's own `__toString` can
     * still throw, and the report must survive it.
     */
    private function printArg(mixed $arg): string
    {
        try {
            return $this->printer->print($arg);
        } catch (Throwable $throwable) {
            return '#<unprintable: ' . $throwable::class . '>';
        }
    }

    private function truncate(string $s): string
    {
        if (strlen($s) <= self::MAX_ARG_LENGTH) {
            return $s;
        }

        return substr($s, 0, self::MAX_ARG_LENGTH) . '...';
    }

    /**
     * Formats a single PHP value for display in a stack trace frame.
     *
     * Strings are quoted and truncated to 15 characters to keep trace lines
     * readable; resources are rendered as their resource id, objects as their
     * class name. This differs from {@see parseArgsAsString()}, which formats
     * Phel function arguments via the {@see PrinterInterface}.
     */
    private function buildPhpArg(mixed $arg): string
    {
        if ($arg === null) {
            return 'NULL';
        }

        if (is_string($arg)) {
            $s = $arg;
            if (strlen($s) > self::MAX_STRING_ARG_LENGTH) {
                $s = substr($s, 0, self::MAX_STRING_ARG_LENGTH) . '...';
            }

            return sprintf("'%s'", $s);
        }

        if (is_bool($arg)) {
            return ($arg) ? 'true' : 'false';
        }

        if (is_array($arg)) {
            return 'Array';
        }

        if (is_object($arg)) {
            return 'Object(' . $arg::class . ')';
        }

        if (is_resource($arg)) {
            return 'Resource id #' . get_resource_id($arg);
        }

        return ScalarCoercion::toString($arg);
    }
}
