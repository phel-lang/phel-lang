<?php

declare(strict_types=1);

namespace Phel\Build\Application;

use Phel;
use Phel\Build\Domain\Cache\CompiledEntry;
use Phel\Shared\CompiledSourceHash;
use Phel\Shared\CompilerConstants;
use Phel\Shared\FrameworkNamespaces;
use Phel\Shared\Munge;
use Phel\Shared\NamespaceFiles;
use Phel\Shared\NamespaceInformation;
use Phel\Shared\ReplConstants;

use function array_all;
use function array_diff;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function dirname;
use function end;
use function file_get_contents;
use function hash;
use function implode;
use function ksort;

/**
 * What the files of this process were compiled from.
 *
 * Compiled code holds macros, inlined functions and types of other namespaces.
 * So the key of a file is made of its source and the keys of the namespaces it
 * requires, and an entry of the compile cache names the keys of those it uses
 * without a require. The cache has the right code for a file then, or none.
 *
 * The parts of a namespace, which `(load ...)` pulls in, are compiled as if they
 * stood where the `load` stands: a part sees what came before it, and what comes
 * after it sees the part. So a namespace keeps the parts it has loaded, and an
 * entry names those it was compiled with.
 *
 * @internal
 */
final class LoadedSources
{
    /** @var array<string, LoadedNamespace> by canonical name */
    private array $namespaces = [];

    /** @var list<LoadingFile> innermost last */
    private array $loading = [];

    /** @var array<string, array<string, string>> the first version of each file of a namespace, by path, '' for the primary */
    private array $firstVersions = [];

    /** @var array<string, true> namespaces that hold definitions of more than one version */
    private array $mixed = [];

    /** @var array<string, true> namespaces whose file has run to its end */
    private array $complete = [];

    /**
     * @param string $compiler    the version of the compiler and of the format of its code
     * @param string $environment what else goes into the code, such as a declared environment variable
     */
    public function __construct(
        private readonly string $compiler,
        private readonly string $environment = '',
        private readonly ReaderTags $readerTags = new ReaderTags(),
    ) {}

    /**
     * Call it before the first form of a file runs, and {@see finish()} or
     * {@see fail()} after the last one.
     *
     * @param string|null $code null when the file comes compiled with this version of Phel
     */
    public function start(NamespaceInformation $info, string $path, ?string $code, int $optimizationLevel): LoadingFile
    {
        $this->attributeReaderTags();
        $name = Munge::canonicalNs($info->getNamespace());
        $hash = $code === null ? 'comes compiled' : $this->hash($code, $name, $optimizationLevel);
        $isPrimary = $info->isPrimaryDefinition();
        // `phel watch` loads a file again when it changed, and what only its
        // earlier version defined is still there.
        $firstVersion = $this->firstVersions[$name][$isPrimary ? '' : $path] ??= $hash;
        if ($firstVersion !== $hash && $this->isAtPrompt()) {
            $this->mixed[$name] = true;
        }

        if ($isPrimary) {
            NamespaceFiles::start($name, dirname($path));
            // What the library requires comes with the same version.
            $this->namespaces[$name] = new LoadedNamespace($hash, $code === null ? [] : array_map(Munge::canonicalNs(...), $info->getDependencies()));

            return $this->loading[] = new LoadingFile($name, $path, $hash, true, [], $optimizationLevel);
        }

        $namespace = $this->namespaces[$name] ??= $this->withoutSource($name);
        $this->distrustWhatWasTyped($name, $namespace);
        $before = $namespace->parts;
        unset($before[$path]);
        // Loaded again, it keeps its place: it is compiled as the first time.
        if (($namespace->parts[$path] ?? null) !== $hash) {
            $namespace->parts = [...$before, $path => $hash];
        }

        $this->noteLoad($name, $path, $hash);

        return $this->loading[] = new LoadingFile($name, $path, $hash, false, $before, $optimizationLevel);
    }

    /**
     * The key for the code of the file, or null when it must not be cached: it
     * uses something that has no source, such as a macro typed at the prompt, or
     * a namespace that it requires is not loaded. Code from the cache does not
     * load that, but the `ns` form of a fresh compile does, or reports it.
     */
    public function key(LoadingFile $file): ?string
    {
        $primary = $this->primaryKey($file->namespace);

        return $file->isPrimary || $primary === null ? $primary : $this->digest('part', $primary, $file->hash);
    }

    /**
     * Whether the entry was compiled with what is loaded now, and with the
     * versions of its own parts that it will load.
     */
    public function isCurrent(LoadingFile $file, CompiledEntry $entry): bool
    {
        foreach ($entry->loadedBefore as $path => $hash) {
            if (($file->loadedBefore[$path] ?? null) !== $hash) {
                return false;
            }
        }

        foreach ($entry->loads as $path => $hash) {
            $code = @file_get_contents($path);
            if ($code === false || $this->hash($code, $file->namespace, $file->optimizationLevel) !== $hash) {
                return false;
            }
        }

        return array_all($entry->uses, fn(string $key, string $namespace): bool => $this->namespaceKey($namespace) === $key);
    }

    /**
     * Notes the namespaces that the code of the file uses. Its key stands for
     * those that it requires. The others are returned with the key of each,
     * together with those of the parts it was compiled with.
     *
     * @param list<string> $used
     *
     * @return array<string, string>
     */
    public function noteUses(LoadingFile $file, array $used): array
    {
        $namespace = $this->namespaces[$file->namespace];
        $uses = [];
        foreach (array_diff(array_map(Munge::canonicalNs(...), $used), $namespace->requires, [$file->namespace]) as $name) {
            $key = $this->namespaceKey($name);
            if ($key === null) {
                $this->distrust($file);

                return [];
            }

            $uses[$name] = $key;
        }

        return $namespace->uses = [...$namespace->uses, ...$uses];
    }

    public function finish(LoadingFile $file): void
    {
        $this->close($file);
        if ($file->isPrimary) {
            $this->complete[$file->namespace] = true;
        }
    }

    /**
     * What requires the file can still be compiled, against the forms that ran.
     * That stays right for as long as the same source fails at the same place.
     */
    public function fail(LoadingFile $file): void
    {
        $key = $this->primaryKey($file->namespace);
        $failed = $this->digest('failed', $key ?? '', $file->hash, ...array_keys($this->definitions($file->namespace)));
        if (!$file->isPrimary) {
            $this->namespaces[$file->namespace]->parts[$file->path] = $failed;
            $this->noteLoad($file->namespace, $file->path, $failed);
        } else {
            $this->setKey($this->namespaces[$file->namespace], $key === null ? null : $failed);
        }

        $this->close($file);
        // A reload that failed leaves the definitions of the version before.
        if ($file->isPrimary && $this->isAtPrompt() && !isset($this->complete[$file->namespace])) {
            NamespaceFiles::noteIncomplete($file->namespace);
        }
    }

    /**
     * Call it when code from the cache has run. It is false when a `load` that
     * depends on the moment took another file than when the code was compiled,
     * so that the code does not go with it.
     */
    public function confirm(LoadingFile $file, CompiledEntry $entry): bool
    {
        if ($file->loads === $entry->loads) {
            return true;
        }

        $this->distrust($file);

        return false;
    }

    private function close(LoadingFile $file): void
    {
        $this->primaryKey($file->namespace);
        $this->loading = array_values(array_filter($this->loading, static fn(LoadingFile $other): bool => $other !== $file));

        $namespace = $this->namespaces[$file->namespace];
        if ($file->isPrimary) {
            $namespace->isLoading = false;
        }

        $this->readerTags->attribute($file->namespace, fn(): ?string => $this->contentKey($file->namespace));
        if ($this->isAtPrompt()) {
            $namespace->definitions = $this->definitions($file->namespace);
        }
    }

    private function distrust(LoadingFile $file): void
    {
        $this->setKey($this->namespaces[$file->namespace], null);
    }

    /**
     * A handler that no file has registered comes from the prompt or a host.
     */
    private function attributeReaderTags(): void
    {
        $running = end($this->loading);
        if ($running instanceof LoadingFile) {
            $this->readerTags->attribute($running->namespace, fn(): ?string => $this->key($running));
        } else {
            $this->readerTags->attribute('', fn(): ?string => $this->isAtPrompt() ? null : $this->digest('host'));
        }
    }

    private function noteLoad(string $namespace, string $path, string $hash): void
    {
        foreach ($this->loading as $file) {
            if ($file->namespace === $namespace && $file->path !== $path) {
                $file->loads[$path] = $hash;
            }
        }
    }

    private function setKey(LoadedNamespace $namespace, ?string $key): void
    {
        $namespace->hasKey = true;
        $namespace->key = $key;
    }

    private function primaryKey(string $name): ?string
    {
        if (isset($this->mixed[$name])) {
            return null;
        }

        $namespace = $this->namespaces[$name];
        if (!$namespace->hasKey) {
            if (!array_all($namespace->requires, $this->isLoaded(...))) {
                return null;
            }

            $keys = [];
            foreach ($namespace->requires as $required) {
                $keys[$required] = $this->namespaceKey($required);
            }

            $known = array_filter($keys, static fn(?string $key): bool => $key !== null);
            $this->setKey($namespace, count($known) === count($keys) ? $this->digest('primary', $namespace->hash, ...array_values($known)) : null);
        }

        return $namespace->key;
    }

    private function isLoaded(string $name): bool
    {
        return isset($this->namespaces[$name])
            // It is there before any other file runs.
            || $name === CompilerConstants::PHEL_CORE_NAMESPACE
            || Phel::isNamespaceLoaded($name)
            || $this->isLoadedAsPhel($name);
    }

    private function isLoadedAsPhel(string $name): bool
    {
        $target = FrameworkNamespaces::clojureTarget($name);

        return $target !== null && (isset($this->namespaces[$target]) || Phel::isNamespaceLoaded($target));
    }

    /**
     * Stands for all that a file can take from a namespace that is loaded.
     */
    private function namespaceKey(string $name): ?string
    {
        if (!$this->isLoaded($name)) {
            return null;
        }

        $name = isset($this->namespaces[$name]) ? $name : (FrameworkNamespaces::clojureTarget($name) ?? $name);
        $namespace = $this->namespaces[$name] ??= $this->withoutSource($name);
        $this->distrustWhatWasTyped($name, $namespace);

        return $namespace->isLoading ? null : $this->contentKey($name);
    }

    private function contentKey(string $name): ?string
    {
        $primary = $this->primaryKey($name);
        if ($primary === null) {
            return null;
        }

        $content = [...$this->namespaces[$name]->parts, ...$this->namespaces[$name]->uses];
        ksort($content);

        return $this->digest('namespace', $primary, ...array_keys($content), ...array_values($content));
    }

    /**
     * No file of this process has defined the namespace. The compiler finds no
     * more than the names of what a host has defined in PHP. What comes from
     * Phel code, at the prompt or with `load-file`, can be a macro.
     */
    private function withoutSource(string $name): LoadedNamespace
    {
        $encoded = new Munge()->encodeRegistryKey($name);
        $isFromHost = !$this->isAtPrompt() && array_all(
            array_keys($this->definitions($name)),
            static fn(int|string $definition): bool => count(Phel::getDefinitionMetaData($encoded, (string) $definition) ?? []) === 0,
        );

        $namespace = new LoadedNamespace('', []);
        $namespace->isLoading = false;
        $this->setKey($namespace, $isFromHost ? $this->digest('host') : null);

        return $namespace;
    }

    /**
     * At the prompt a macro of a file can get another definition. Code that is
     * compiled with it is not the code of the sources. `phel.core` is left out:
     * it holds `*ns*` and other things that change all the time.
     */
    private function distrustWhatWasTyped(string $name, LoadedNamespace $namespace): void
    {
        if ($namespace->definitions !== null
            && !$namespace->isLoading
            && $name !== CompilerConstants::PHEL_CORE_NAMESPACE
            && $namespace->definitions !== $this->definitions($name)
        ) {
            $this->setKey($namespace, null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function definitions(string $name): array
    {
        return Phel::getDefinitionInNamespace(new Munge()->encodeRegistryKey($name));
    }

    private function isAtPrompt(): bool
    {
        return Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE) === true;
    }

    private function hash(string $code, string $namespace, int $optimizationLevel): string
    {
        // Set to false, `assert` compiles to nothing.
        $asserts = Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, '*assert*') === false ? '|no-assert' : '';
        $hash = CompiledSourceHash::of($code, $optimizationLevel, $this->environment . $asserts);
        $tags = $this->readerTags->keysIn($code, $namespace);

        return $tags === [] ? $hash : $this->digest($hash, ...array_keys($tags), ...array_values($tags));
    }

    private function digest(string ...$values): string
    {
        return hash('xxh128', $this->compiler . "\n" . implode("\n", $values));
    }
}
