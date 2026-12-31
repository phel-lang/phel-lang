<?php

declare(strict_types=1);

namespace Phel\Shared\Facade;

use Gacela\Framework\Health\ModuleHealthCheckInterface;

use Phel\Shared\CompiledFile;
use Phel\Shared\Exceptions\CompilerException;
use Phel\Shared\NamespaceInformation;

interface BuildFacadeInterface
{
    public function refreshNamespaceScans(): void;

    /**
     * Extracts the namespace from a given file. It expects that the
     * first statement in the file is the 'ns statement.
     */
    public function getNamespaceFromFile(string $filename): NamespaceInformation;

    /**
     * Extracts all namespaces from all Phel files in the given directories.
     * It expects that the first statement in the file is the 'ns statement.
     *
     * The result is topologically sorted. That means that file that have dependencies
     * to other files are sorted behind the files that have no dependencies.
     *
     * A file whose `ns` form does not compile is skipped, unless
     * `$failOnInvalidNsForm` is set: then its `CompilerException` is thrown, as is an error for
     * a file or directory that cannot be read, except for a directory below the
     * project root when the root itself is scanned.
     *
     * @param list<string> $directories The list of the directories
     *
     * @throws CompilerException with `$failOnInvalidNsForm`, located on the bad `ns` form
     *
     * @return list<NamespaceInformation>
     */
    public function getNamespaceFromDirectories(array $directories, bool $failOnInvalidNsForm = false): array;

    /**
     * Gets a list of all dependencies for a given list of namespaces. It first extracts all
     * namespaces from all Phel files in the give directories and then return a
     * topological sorted subset of these namespaces' information.
     *
     * @param string[] $directories The list of the directories
     * @param string[] $ns          A list of namespace for which we should find the subset
     *
     * @return list<NamespaceInformation>
     */
    public function getDependenciesForNamespace(array $directories, array $ns): array;

    /**
     * Compiles a phel file and saves it to the give destination.
     */
    public function compileFile(string $src, string $dest): CompiledFile;

    /**
     * Same as `compileFile`. However, the generated code is not written to a destination.
     */
    public function evalFile(string $src): CompiledFile;

    /**
     * Does nothing. A subprocess finds what this process has compiled without
     * it, since each compiled file is on disk at once.
     */
    public function flushCompiledCodeCache(): void;

    /**
     * Returns the module's health check for diagnostics (`phel doctor`).
     */
    public function getHealthCheck(): ModuleHealthCheckInterface;
}
