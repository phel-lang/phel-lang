<?php

declare(strict_types=1);

namespace Phel\Lang;

use function array_key_exists;
use function array_keys;
use function array_merge;
use function array_unique;
use function array_values;
use function is_callable;
use function sort;

/**
 * Global registry for reader tagged-literal handlers.
 *
 * A handler is a callable `fn(mixed $form): mixed` applied by the reader
 * when it encounters `#tag <form>`. The value returned by the handler
 * replaces the tagged literal in the read output.
 *
 * Last registration wins: re-registering an existing tag overwrites its
 * handler.
 */
final class TagRegistry
{
    /** @var array<string, callable(mixed): mixed> */
    private array $handlers = [];

    /** @var (callable(Symbol, mixed): mixed)|null */
    private $defaultHandler;

    private static ?self $instance = null;

    private function __construct() {}

    public static function getInstance(): self
    {
        if (!self::$instance instanceof self) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * @param callable(mixed): mixed $handler receives the read form, returns its replacement
     */
    public function register(string $tag, callable $handler): void
    {
        $this->handlers[$tag] = $handler;
    }

    public function unregister(string $tag): void
    {
        unset($this->handlers[$tag]);
    }

    public function has(string $tag): bool
    {
        return array_key_exists($tag, $this->handlers);
    }

    /**
     * @return (callable(mixed): mixed)|null
     */
    public function get(string $tag): ?callable
    {
        $handler = $this->handlers[$tag] ?? null;
        return is_callable($handler) ? $handler : null;
    }

    /**
     * The handler for a tag with no handler of its own, as `:default` in
     * `clojure.edn/read-string`. Null restores the unknown-tag error.
     *
     * @param (callable(Symbol, mixed): mixed)|null $handler receives the tag and the read form
     */
    public function setDefaultHandler(?callable $handler): void
    {
        $this->defaultHandler = $handler;
    }

    /**
     * @return (callable(Symbol, mixed): mixed)|null
     */
    public function getDefaultHandler(): ?callable
    {
        return $this->defaultHandler;
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        $tags = array_keys($this->handlers);
        sort($tags);
        return $tags;
    }

    /**
     * Returns the sorted union of {@see tags()} and any additional reserved
     * tags handled elsewhere (e.g. `#php` resolved inside the reader).
     * Callers building "unknown tag" error messages use this so the
     * advertised list matches what the reader will actually accept.
     *
     * @param list<string> $reserved
     *
     * @return list<string>
     */
    public function allTags(array $reserved): array
    {
        $merged = array_values(array_unique(array_merge($this->tags(), $reserved)));
        sort($merged);
        return $merged;
    }

    public function clear(): void
    {
        $this->handlers = [];
        $this->defaultHandler = null;
    }
}
