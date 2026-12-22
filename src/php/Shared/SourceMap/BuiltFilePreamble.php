<?php

declare(strict_types=1);

namespace Phel\Shared\SourceMap;

use Phel\Shared\VersionResolver;

use function substr_count;

final class BuiltFilePreamble
{
    /**
     * Without `strict_types`, since the code that `phel run` compiles has none:
     * a call such as `(php/str_repeat 5 3)` would fail in the built app only.
     */
    private const string OPENER = '<?php';

    /** Of files built up to 1.0.0. */
    private const string STRICT_OPENER = '<?php declare(strict_types=1);';

    private const string STAMP = ' // Built with Phel ';

    private function __construct() {}

    public static function prepend(string $phpCode): string
    {
        return self::content() . $phpCode;
    }

    /**
     * 1-based line in a built file where the generated code begins.
     */
    public static function codeStartLine(): int
    {
        return substr_count(self::content(), "\n") + 1;
    }

    /**
     * Whether the given code begins with the build preamble of any version,
     * marking it as a `phel build` artifact.
     */
    public static function isPresent(string $code): bool
    {
        return str_starts_with($code, self::OPENER . self::STAMP)
            || str_starts_with($code, self::STRICT_OPENER . self::STAMP)
            || str_starts_with($code, self::STRICT_OPENER . "\n");
    }

    /**
     * Whether the code was built by this version of Phel. Tells a precompiled
     * `.php` sibling apart from an outdated one and from a hand-written PHP
     * file that sits next to a Phel source.
     */
    public static function isCurrent(string $code): bool
    {
        return str_starts_with($code, self::content());
    }

    private static function content(): string
    {
        // Keep the stamp on the opener line so existing source-map offsets stay valid.
        return self::OPENER . self::STAMP . VersionResolver::current() . "\n";
    }
}
