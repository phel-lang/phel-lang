<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm;

use function array_intersect;
use function in_array;

/**
 * Integer arithmetic may promote, so only floating arithmetic has a primitive result tag.
 *
 * @internal
 */
final class ArithmeticResultType
{
    /** PHP converts the operands of these to integers. On two strings, `|`, `&` and `^` give a string. */
    private const array INTEGER_OPERATORS = ['%' => true, '<<' => true, '>>' => true];

    private const array BITWISE_OPERATORS = ['|' => true, '&' => true, '^' => true];

    private function __construct() {}

    /**
     * The result of a PHP operator.
     *
     * @param list<?string> $operandTypes the resolved type tag of each operand
     *                                    (`int` / `float`, or `null`/other when not statically numeric)
     */
    public static function ofPhpOperator(string $operator, array $operandTypes): ?string
    {
        if (isset(self::INTEGER_OPERATORS[$operator])) {
            return 'int';
        }

        if (isset(self::BITWISE_OPERATORS[$operator])) {
            return array_intersect($operandTypes, ['int', 'float']) === [] ? null : 'int';
        }

        $hasFloat = false;
        foreach ($operandTypes as $type) {
            if ($type === 'float') {
                $hasFloat = true;
                continue;
            }

            if ($type !== 'int') {
                return null;
            }
        }

        return $hasFloat ? 'float' : null;
    }

    /**
     * The result of `+`, `-` or `*` of `phel.core`, where a float wins over
     * every other number and all else is an error.
     *
     * @param list<?string> $operandTypes
     */
    public static function ofCoreFunction(array $operandTypes): ?string
    {
        return in_array('float', $operandTypes, true) ? 'float' : null;
    }
}
