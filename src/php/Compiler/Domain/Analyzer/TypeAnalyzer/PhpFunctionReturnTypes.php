<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\TypeAnalyzer;

/**
 * Single source of truth for the return types of `php/*` built-in calls
 * the compiler trusts statically: functions whose result is exactly one
 * primitive (`int` / `float` / `bool` / `string`) on every non-throwing
 * input, regardless of argument types. `ReturnTypeInferrer` stamps them on
 * fn returns and `BindingTypeInferrer` on let/loop bindings, where they feed
 * later inference (equality, collection access, string concat).
 *
 * Not in the table:
 *
 *  - A result that depends on the argument types (`abs`, `min`, `max`,
 *    `pow`). `pow` looks harmless as `float`, but it gives an int for two
 *    ints, and a sum of two such ints can overflow where Phel gives a big
 *    number.
 *  - A function that falls back to `false` or another type family on failure
 *    (`strpos`, `json_encode`, `hex2bin`, `str_replace`): a `false` spliced
 *    into a native `.` concat emits `""` where runtime `str` renders
 *    `"false"`.
 *
 * PHP `floor`/`ceil`/`round` return float, not int
 * (`gettype(floor(3.7)) === "double"`).
 *
 * @internal
 */
final readonly class PhpFunctionReturnTypes
{
    /** @var array<string, string> */
    private const array STRICT_RETURN_TYPES = [
        // int
        'strlen' => 'int',
        'mb_strlen' => 'int',
        'count' => 'int',
        'intval' => 'int',
        'intdiv' => 'int',
        'ord' => 'int',
        'crc32' => 'int',
        'random_int' => 'int',
        'mt_rand' => 'int',
        'rand' => 'int',
        'time' => 'int',
        'substr_count' => 'int',
        'strcmp' => 'int',
        'strcasecmp' => 'int',
        'strncmp' => 'int',
        'strncasecmp' => 'int',
        'mb_strwidth' => 'int',

        // float — PHP `floor`/`ceil`/`round` return float, not int.
        'floatval' => 'float',
        'doubleval' => 'float',
        'floor' => 'float',
        'ceil' => 'float',
        'round' => 'float',
        'sqrt' => 'float',
        'exp' => 'float',
        'log' => 'float',
        'log10' => 'float',
        'cos' => 'float',
        'sin' => 'float',
        'tan' => 'float',
        'acos' => 'float',
        'asin' => 'float',
        'atan' => 'float',
        'atan2' => 'float',
        'fmod' => 'float',
        'fdiv' => 'float',
        'hypot' => 'float',
        'deg2rad' => 'float',
        'rad2deg' => 'float',
        'pi' => 'float',
        'lcg_value' => 'float',

        // bool
        'boolval' => 'bool',
        'is_int' => 'bool',
        'is_integer' => 'bool',
        'is_long' => 'bool',
        'is_float' => 'bool',
        'is_double' => 'bool',
        'is_string' => 'bool',
        'is_bool' => 'bool',
        'is_null' => 'bool',
        'is_array' => 'bool',
        'is_object' => 'bool',
        'is_callable' => 'bool',
        'is_numeric' => 'bool',
        'is_iterable' => 'bool',
        'is_countable' => 'bool',
        'array_key_exists' => 'bool',
        'in_array' => 'bool',
        'ctype_alpha' => 'bool',
        'ctype_digit' => 'bool',
        'ctype_alnum' => 'bool',
        'ctype_space' => 'bool',
        'ctype_upper' => 'bool',
        'ctype_lower' => 'bool',
        'ctype_punct' => 'bool',
        'ctype_xdigit' => 'bool',
        'str_contains' => 'bool',
        'str_starts_with' => 'bool',
        'str_ends_with' => 'bool',
        'array_is_list' => 'bool',
        'is_a' => 'bool',
        'is_subclass_of' => 'bool',
        'is_nan' => 'bool',
        'is_infinite' => 'bool',
        'is_finite' => 'bool',
        'is_resource' => 'bool',
        'class_exists' => 'bool',
        'interface_exists' => 'bool',
        'enum_exists' => 'bool',
        'function_exists' => 'bool',
        'method_exists' => 'bool',
        'property_exists' => 'bool',

        // string
        'strval' => 'string',
        'gettype' => 'string',
        'sprintf' => 'string',
        'strtolower' => 'string',
        'strtoupper' => 'string',
        'mb_strtolower' => 'string',
        'mb_strtoupper' => 'string',
        'ucfirst' => 'string',
        'ucwords' => 'string',
        'lcfirst' => 'string',
        'trim' => 'string',
        'ltrim' => 'string',
        'rtrim' => 'string',
        'str_repeat' => 'string',
        'str_pad' => 'string',
        'substr' => 'string',
        'chr' => 'string',
        'implode' => 'string',
        'join' => 'string',
        'bin2hex' => 'string',
        'base64_encode' => 'string',
        'htmlspecialchars' => 'string',
        'htmlspecialchars_decode' => 'string',
        'htmlentities' => 'string',
        'html_entity_decode' => 'string',
        'mb_substr' => 'string',
        'mb_strimwidth' => 'string',
        'get_debug_type' => 'string',
        'number_format' => 'string',
        'strtr' => 'string',
        'preg_quote' => 'string',
        'strrev' => 'string',
        'nl2br' => 'string',
        'wordwrap' => 'string',
        'addslashes' => 'string',
        'stripslashes' => 'string',
        'serialize' => 'string',
        'uniqid' => 'string',
        'date' => 'string',
        'md5' => 'string',
        'sha1' => 'string',
        'dechex' => 'string',
        'decbin' => 'string',
        'decoct' => 'string',
    ];

    private function __construct() {}

    /**
     * The exact primitive the function returns on every non-throwing
     * input, or `null`. Safe to persist on bindings and fn returns.
     */
    public static function strictReturnTypeOf(string $phpFunctionName): ?string
    {
        return self::STRICT_RETURN_TYPES[$phpFunctionName] ?? null;
    }
}
