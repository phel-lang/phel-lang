<?php

declare(strict_types=1);

namespace Phel\Lang;

use function is_array;

/**
 * The source directories that `(load ...)` searches for a file that is not
 * beside its namespace.
 *
 * Stored in the Phel registry under a dedicated key so it does not
 * collide with other namespace-level definitions.
 *
 * The key lives under `phel\core` because `(load ...)` is a core
 * special form; the name follows Phel's earmuff convention for
 * dynamic-var-like config.
 */
final class LoadClasspath
{
    public const string NS = 'phel.core';

    public const string NAME = '*load-classpath*';

    /**
     * The registry loses its definitions when the first file starts to run,
     * which is after the directories were published.
     *
     * @var list<string>|null
     */
    private static ?array $published = null;

    /**
     * @param list<string> $directories
     */
    public static function publish(array $directories): void
    {
        self::$published = $directories;
        Registry::getInstance()->addDefinition(self::NS, self::NAME, $directories);
    }

    /**
     * @return list<string>
     */
    public static function read(): array
    {
        if (self::$published !== null) {
            return self::$published;
        }

        $value = Registry::getInstance()->getDefinition(self::NS, self::NAME);

        /** @var list<string> $result */
        $result = is_array($value) ? $value : [];

        return $result;
    }
}
