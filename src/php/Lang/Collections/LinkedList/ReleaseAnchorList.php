<?php

declare(strict_types=1);

namespace Phel\Lang\Collections\LinkedList;

use Phel\Lang\Collections\Map\PersistentMapInterface;
use Phel\Lang\EqualizerInterface;
use Phel\Lang\HasherInterface;

use function register_shutdown_function;

/**
 * Every 1024th cell of a list. PHP frees an object chain recursively with no
 * stack guard, so this cell frees its tail in a loop and a long list cannot
 * overflow the C stack on release.
 *
 * @internal
 *
 * @template T
 *
 * @extends PersistentList<T>
 */
final class ReleaseAnchorList extends PersistentList
{
    /** @var list<PersistentListInterface<mixed>> */
    private static array $graveyard = [];

    private static bool $burying = false;

    private static bool $shutdownHooked = false;

    private static bool $shuttingDown = false;

    public function __destruct()
    {
        if (self::$shuttingDown) {
            // PHP also destructs lists still in use at shutdown: keep the tail whole, and alive past this cell.
            self::$graveyard[] = $this->pop();
            return;
        }

        // Detached, or the engine recurses into the tail after this returns.
        $rest = $this->detachRest();
        if (self::$burying) {
            self::$graveyard[] = $rest;
            return;
        }

        self::$burying = true;
        try {
            while (true) {
                $rest = null;
                if (self::$graveyard === []) {
                    break;
                }

                $rest = array_pop(self::$graveyard);
            }
        } finally {
            self::$burying = false;
        }
    }

    /**
     * @template TValue
     *
     * @param PersistentMapInterface<mixed, mixed>|null $meta
     * @param TValue                                    $first
     * @param PersistentListInterface<TValue>           $rest
     *
     * @return self<TValue>
     */
    public static function anchor(
        HasherInterface $hasher,
        EqualizerInterface $equalizer,
        ?PersistentMapInterface $meta,
        mixed $first,
        PersistentListInterface $rest,
        int $count,
        bool $isList,
    ): self {
        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            // Registered from a shutdown function, so it runs after the ones the program registered.
            register_shutdown_function(static function (): void {
                register_shutdown_function(static function (): void {
                    self::$shuttingDown = true;
                });
            });
        }

        return new self($hasher, $equalizer, $meta, $first, $rest, $count, $isList);
    }
}
