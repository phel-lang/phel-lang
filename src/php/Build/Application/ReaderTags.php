<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Closure;
use Phel\Lang\TagRegistry;

use function bin2hex;
use function is_object;
use function ksort;
use function random_bytes;
use function str_contains;
use function str_starts_with;

/**
 * Which code registered the handler of each reader tag.
 *
 * What a file with `#app/date "2026-12-22"` compiles to is up to that handler,
 * and the file does not have to require it: `data-readers.phel` is loaded before
 * all others.
 *
 * @internal
 */
final class ReaderTags
{
    private const string BUILT_IN = 'Phel\\Lang\\TagHandlers\\';

    /** @var array<string, callable(mixed): mixed> */
    private array $handlers = [];

    /** @var array<string, array{string, string}> the namespace and the key of the code, by tag */
    private array $origins = [];

    /**
     * Takes the handlers that are new since the last time for those of this code.
     *
     * @param Closure(): ?string $key of the code, null when it has none, such as a form at the prompt
     */
    public function attribute(string $namespace, Closure $key): void
    {
        $registry = TagRegistry::getInstance();
        foreach ($registry->tags() as $tag) {
            $handler = $registry->get($tag);
            if ($handler !== null && ($this->handlers[$tag] ?? null) !== $handler && !$this->isBuiltIn($handler)) {
                $this->handlers[$tag] = $handler;
                // Not the same in any other process.
                $this->origins[$tag] = [$namespace, $key() ?? bin2hex(random_bytes(16))];
            }
        }
    }

    /**
     * The keys of the handlers that the source names, those of its own namespace
     * apart, since they are part of what it is compiled with anyway.
     *
     * @return array<string, string> by tag
     */
    public function keysIn(string $code, string $namespace): array
    {
        $keys = [];
        foreach ($this->origins as $tag => [$origin, $key]) {
            if ($origin !== $namespace && str_contains($code, '#' . $tag)) {
                $keys[$tag] = $key;
            }
        }

        ksort($keys);

        return $keys;
    }

    /**
     * @param callable(mixed): mixed $handler
     */
    private function isBuiltIn(callable $handler): bool
    {
        return is_object($handler) && str_starts_with($handler::class, self::BUILT_IN);
    }
}
