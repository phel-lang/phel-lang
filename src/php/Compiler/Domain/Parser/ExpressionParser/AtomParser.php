<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Parser\ExpressionParser;

use InvalidArgumentException;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Compiler\Domain\Parser\Exceptions\KeywordParserException;
use Phel\Compiler\Domain\Parser\Exceptions\NumberParserException;
use Phel\Compiler\Domain\Parser\Exceptions\ZeroDenominatorRatioParserException;
use Phel\Lang\BigDecimal;
use Phel\Lang\BigInt;
use Phel\Lang\Keyword;
use Phel\Lang\Ratio;
use Phel\Lang\Symbol;
use Phel\Shared\Parser\Node\AbstractAtomNode;
use Phel\Shared\Parser\Node\BooleanNode;
use Phel\Shared\Parser\Node\KeywordNode;
use Phel\Shared\Parser\Node\NilNode;
use Phel\Shared\Parser\Node\NumberNode;
use Phel\Shared\Parser\Node\SymbolNode;
use Phel\Shared\Parser\Node\Token;

use function intval;
use function ltrim;
use function ord;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final readonly class AtomParser
{
    // Anchored end-to-end so the whole token is consumed. The name part
    // allows `/` after its first char, matching Clojure: `:a/b/c` is
    // namespace `a` with name `b/c` (previously the trailing `/c` was
    // silently dropped). `:/` is handled before this regex; `:/foo` fails.
    private const string REGEX_KEYWORD = '/^:(?<second_colon>:?)((?<namespace>[^\/]+)\/)?(?<keyword>[^\/].*)$/';

    private const string REGEX_BINARY_NUMBER = '/^([+-])?0[bB]([01]+(?:_[01]+)*)$/';

    private const string REGEX_HEXADECIMAL_NUMBER = '/^([+-])?0[xX]([0-9a-fA-F]+(?:_[0-9a-fA-F]+)*)$/';

    private const string REGEX_OCTAL_NUMBER = '/^([+-])?0([0-7]+(?:_[0-7]+)*)$/';

    private const string REGEX_LEADING_ZERO_NON_OCTAL = '/^[+-]?0[0-9_]*[89][0-9_]*N?$/';

    private const string REGEX_RADIX_NUMBER = '/^([+-])?(2|[3-9]|[12]\d|3[0-6])[rR]([0-9a-zA-Z]+(?:_[0-9a-zA-Z]+)*)$/';

    private const string REGEX_BIGINT_LITERAL = '/^([+-]?\d+(?:_\d+)*)N$/';

    private const string REGEX_BIGDEC_LITERAL = '/^([+-]?\d+(?:_\d+)*(?:\.\d+(?:_\d+)*)?(?:[eE][+-]?\d+)?)M$/';

    /**
     * Ratio literal, e.g. `1/2`, `-3/4`, `0/5`. Parsed into an exact
     * {@see Ratio} (or collapsed int / BigInt when integral).
     * Zero denominators are rejected at parse time.
     */
    private const string REGEX_RATIO_LITERAL = '/^([+-]?\d+(?:_\d+)*)\/(\d+(?:_\d+)*)$/';

    private const string REGEX_DECIMAL_NUMBER = '/^[+-]?\d+(?:_\d+)*$/';

    /** Ten times a 4096-bit key in hex; longer only slows the reader down. Also caps each ratio part. */
    private const int MAX_RADIX_DIGITS = 10_240;

    public function __construct(private GlobalEnvironmentInterface $globalEnvironment) {}

    /**
     * @return AbstractAtomNode<mixed>
     */
    public function parse(Token $token): AbstractAtomNode
    {
        $word = $token->getCode();

        if ($word === 'true') {
            return new BooleanNode($word, $token->getStartLocation(), $token->getEndLocation(), true);
        }

        if ($word === 'false') {
            return new BooleanNode($word, $token->getStartLocation(), $token->getEndLocation(), false);
        }

        if ($word === 'nil') {
            return new NilNode($word, $token->getStartLocation(), $token->getEndLocation(), null);
        }

        if (str_starts_with($word, ':')) {
            return $this->parseKeyword($token);
        }

        // Every numeric branch below (and `is_numeric` for a lexer token)
        // requires the first character to be a digit, sign, or dot — the
        // number regexes are all `^`-anchored on `[+-]?\d`/`0`/`.`. So any
        // other leading char can only be a symbol; skip the whole regex
        // gauntlet.
        $first = $word[0] ?? '';
        if (!$this->couldStartNumber($first)) {
            return new SymbolNode($word, $token->getStartLocation(), $token->getEndLocation(), Symbol::create($word));
        }

        if (preg_match(self::REGEX_LEADING_ZERO_NON_OCTAL, $word) === 1) {
            throw new NumberParserException('Invalid number: ' . $word);
        }

        if (preg_match(self::REGEX_BINARY_NUMBER, $word, $matches)) {
            return $this->parseBinaryNumber($matches, $word, $token);
        }

        if (preg_match(self::REGEX_HEXADECIMAL_NUMBER, $word, $matches)) {
            return $this->parseHexadecimalNumber($matches, $word, $token);
        }

        if (preg_match(self::REGEX_OCTAL_NUMBER, $word, $matches)) {
            return $this->parseOctalNumber($matches, $word, $token);
        }

        if (preg_match(self::REGEX_RADIX_NUMBER, $word, $matches)
            && $this->isValidDigitsForBase($matches[3], (int) $matches[2])
        ) {
            return $this->parseRadixNumber($matches, $word, $token);
        }

        if (preg_match(self::REGEX_BIGINT_LITERAL, $word, $matches)) {
            return $this->parseBigintLiteral($matches, $word, $token);
        }

        if (preg_match(self::REGEX_BIGDEC_LITERAL, $word, $matches)) {
            return $this->parseBigdecLiteral($matches, $word, $token);
        }

        if (preg_match(self::REGEX_RATIO_LITERAL, $word, $matches)) {
            return $this->parseRatioLiteral($matches, $word, $token);
        }

        if (is_numeric($word)) {
            $value = strpbrk($word, '.eE') !== false
                ? (float) $word
                : $this->parseIntegerWithOverflowFallback($word);

            return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
        }

        if (preg_match(self::REGEX_DECIMAL_NUMBER, $word)) {
            return $this->parseDecimalNumber($word, $token);
        }

        if (preg_match('/^[+-]?\d/', $word) === 1) {
            throw new NumberParserException('Invalid number: ' . $word);
        }

        return new SymbolNode($word, $token->getStartLocation(), $token->getEndLocation(), Symbol::create($word));
    }

    /**
     * A Phel numeric literal always begins with a digit, a leading sign,
     * or a dot (`.5`, which `is_numeric` accepts). Any other first char
     * rules out every numeric form.
     */
    private function couldStartNumber(string $first): bool
    {
        return ($first >= '0' && $first <= '9') || $first === '+' || $first === '-' || $first === '.';
    }

    private function parseKeyword(Token $token): KeywordNode
    {
        $word = $token->getCode();
        if ($word === ':/') {
            return new KeywordNode($word, $token->getStartLocation(), $token->getEndLocation(), Keyword::create('/'));
        }

        $isValid = preg_match(self::REGEX_KEYWORD, $word, $matches);

        if ($word === '::' || strpos($word, '/') === strlen($word) - 1 || $isValid === 0 || $isValid === false) {
            throw new KeywordParserException('This is not a valid keyword');
        }

        $isDualColon = $matches['second_colon'] === ':';
        $hasNamespace = $matches['namespace'] !== '';

        $namespace = null;
        if ($isDualColon && $hasNamespace) {
            // First case is a dual colon with a namespace alias
            // like ::foo/bar
            $alias = $matches['namespace'];
            // A tool that only parses, such as the formatter, knows no alias.
            // The reader reports one that does not exist.
            $namespace = $this->globalEnvironment->resolveAlias($alias) ?? $alias;
        } elseif ($isDualColon) {
            // Second case is a dual colon without a namespace alias
            // like ::bar
            $namespace = $this->globalEnvironment->getNs();
        } elseif ($hasNamespace) {
            // Second case is a single colon with a absolute namespace
            // like :foo/bar
            $namespace = $matches['namespace'];
        }

        return new KeywordNode(
            $word,
            $token->getStartLocation(),
            $token->getEndLocation(),
            Keyword::create($matches['keyword'], $namespace),
            $isDualColon ? $matches['namespace'] : null,
        );
    }

    /**
     * @param array<int|string, string> $matches
     */
    private function parseBinaryNumber(array $matches, string $word, Token $token): NumberNode
    {
        $sign = (isset($matches[1]) && $matches[1] === '-') ? -1 : 1;
        $unsignedInteger = (string) ($matches[2] ?? $word);
        $value = $this->unsignedInBase(str_replace('_', '', $unsignedInteger), 2);

        if ($sign === -1) {
            $value = $this->negateInteger($value);
        }

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * @param array<int|string, string> $matches
     */
    private function parseHexadecimalNumber(array $matches, string $word, Token $token): NumberNode
    {
        $sign = (isset($matches[1]) && $matches[1] === '-') ? -1 : 1;
        $unsignedInteger = (string) ($matches[2] ?? $word);
        $value = $this->unsignedInBase(str_replace('_', '', $unsignedInteger), 16);

        if ($sign === -1) {
            $value = $this->negateInteger($value);
        }

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * @param array<int|string, string> $matches
     */
    private function parseOctalNumber(array $matches, string $word, Token $token): NumberNode
    {
        $sign = (isset($matches[1]) && $matches[1] === '-') ? -1 : 1;
        $unsignedInteger = (string) ($matches[2] ?? $word);
        $value = $this->unsignedInBase(str_replace('_', '', $unsignedInteger), 8);

        if ($sign === -1) {
            $value = $this->negateInteger($value);
        }

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * Parses Clojure-style radix literals of the form `NrXXX` where `N` is the
     * base (2–36) and `XXX` are digits valid for that base (case-insensitive
     * for bases greater than 10). Examples: `2r1111`, `16rFF`, `36rZZ`.
     *
     * @param array<int|string, string> $matches
     */
    private function parseRadixNumber(array $matches, string $word, Token $token): NumberNode
    {
        $sign = (isset($matches[1]) && $matches[1] === '-') ? -1 : 1;
        $base = (int) $matches[2];
        $digits = str_replace('_', '', (string) $matches[3]);

        $value = $this->unsignedInBase($digits, $base);

        if ($sign === -1) {
            $value = $this->negateInteger($value);
        }

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * Explicit per-digit validation against the base. `base_convert` is
     * permissive: it silently treats out-of-range digits as zero, so we must
     * reject them ourselves to keep the radix parser strict.
     */
    private function isValidDigitsForBase(string $digits, int $base): bool
    {
        $digits = strtolower(str_replace('_', '', $digits));
        $length = strlen($digits);
        for ($i = 0; $i < $length; ++$i) {
            $char = $digits[$i];
            if ($char >= '0' && $char <= '9') {
                $digitValue = ord($char[0]) - ord('0');
            } elseif ($char >= 'a' && $char <= 'z') {
                $digitValue = ord($char[0]) - ord('a') + 10;
            } else {
                return false;
            }

            if ($digitValue >= $base) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads the digits a chunk at a time, each chunk small enough for a
     * native int, so a long literal costs one BigInt step per chunk instead
     * of per digit. The work is still quadratic in the length, hence the cap.
     *
     * @throws NumberParserException
     */
    private function unsignedInBase(string $digits, int $base): int|BigInt
    {
        if (strlen($digits) > self::MAX_RADIX_DIGITS) {
            throw new NumberParserException(sprintf('Number literal longer than %d digits', self::MAX_RADIX_DIGITS));
        }

        $chunkSize = 1;
        $chunkLimit = $base;
        while ($chunkLimit <= intdiv(PHP_INT_MAX, $base)) {
            $chunkLimit *= $base;
            ++$chunkSize;
        }

        if (strlen($digits) <= $chunkSize) {
            return intval($digits, $base);
        }

        $value = BigInt::fromInt(0);
        foreach (str_split($digits, $chunkSize) as $chunk) {
            $value = $value
                ->multiply(BigInt::fromInt($base ** strlen($chunk)))
                ->add(BigInt::fromInt(intval($chunk, $base)));
        }

        return $value->fitsInPhpInt() ? $value->toInt() : $value;
    }

    private function negateInteger(int|BigInt $value): int|BigInt
    {
        if ($value instanceof BigInt) {
            $negative = $value->negate();

            return $negative->fitsInPhpInt() ? $negative->toInt() : $negative;
        }

        return -$value;
    }

    private function parseIntegerWithOverflowFallback(string $word): int|BigInt
    {
        $intValue = (int) $word;
        $magnitude = ltrim($word, '+-0') ?: '0';
        $canonical = ($word[0] === '-' && $magnitude !== '0' ? '-' : '') . $magnitude;

        return ((string) $intValue === $canonical) ? $intValue : BigInt::fromString($canonical);
    }

    private function parseDecimalNumber(string $word, Token $token): NumberNode
    {
        $digits = str_replace('_', '', $word);
        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $this->parseIntegerWithOverflowFallback($digits));
    }

    /**
     * Parses an `N`-suffixed integer literal (e.g. `42N`, `9223372036854775808N`).
     * Returns a native PHP int when the value fits in the PHP int range,
     * otherwise a {@see BigInt}, mirroring the auto-collapse used by
     * arithmetic overflow promotion.
     *
     * @param array<int|string, string> $matches
     */
    private function parseBigintLiteral(array $matches, string $word, Token $token): NumberNode
    {
        // BigInt::fromString rejects an explicit `+` sign; strip it.
        $digits = ltrim(str_replace('_', '', (string) $matches[1]), '+');
        $bigInt = BigInt::fromString($digits);
        $value = $bigInt->fitsInPhpInt() ? $bigInt->toInt() : $bigInt;

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * Parses an `M`-suffixed decimal literal (e.g. `1.5M`,
     * `9999999999999999999.123M`) into a {@see BigDecimal} value with
     * arbitrary precision.
     *
     * @param array<int|string, string> $matches
     */
    private function parseBigdecLiteral(array $matches, string $word, Token $token): NumberNode
    {
        try {
            $value = BigDecimal::fromString(str_replace('_', '', (string) $matches[1]));
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new NumberParserException($invalidArgumentException->getMessage(), 0, $invalidArgumentException);
        }

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * Parses a ratio literal `N/M` into an exact value. The result is a
     * {@see Ratio} when irreducible, a {@see BigInt} when the
     * normalised numerator no longer fits in a PHP int, otherwise a
     * native int. Zero denominators are rejected at parse time.
     *
     * @param array<int|string, string> $matches
     */
    private function parseRatioLiteral(array $matches, string $word, Token $token): NumberNode
    {
        $numeratorDigits = $this->ratioPart((string) $matches[1]);
        $denominatorDigits = $this->ratioPart((string) $matches[2]);
        // Reducing the ratio runs a gcd, which is slow on very long parts.
        if (strlen($numeratorDigits) > self::MAX_RADIX_DIGITS || strlen($denominatorDigits) > self::MAX_RADIX_DIGITS) {
            throw new NumberParserException(sprintf('Number literal longer than %d digits', self::MAX_RADIX_DIGITS));
        }

        $numerator = BigInt::fromString($numeratorDigits);
        $denominator = BigInt::fromString($denominatorDigits);

        if ($denominator->isZero()) {
            throw new ZeroDenominatorRatioParserException(
                sprintf('Invalid ratio %s: the denominator is zero', $word),
            );
        }

        $value = Ratio::create($numerator, $denominator);

        return new NumberNode($word, $token->getStartLocation(), $token->getEndLocation(), $value);
    }

    /**
     * Ratio parts are decimal, as in Clojure: `+02/03` is `2/3`, so the plus
     * sign and leading zeros go before BigInt sees them.
     */
    private function ratioPart(string $part): string
    {
        $negative = str_starts_with($part, '-');
        $digits = ltrim(str_replace('_', '', $part), '+-');
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '0';
        }

        return $negative ? '-' . $digits : $digits;
    }
}
