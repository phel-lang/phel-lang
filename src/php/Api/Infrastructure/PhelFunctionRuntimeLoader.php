<?php

declare(strict_types=1);

namespace Phel\Api\Infrastructure;

use Phar;
use Phel;
use Phel\Lang\Registry;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\StandardError;
use RuntimeException;

use function dirname;
use function getcwd;
use function is_dir;
use function mkdir;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

/**
 * @phpstan-import-type RegistrySnapshot from Registry
 *
 * @internal
 */
final readonly class PhelFunctionRuntimeLoader
{
    public function __construct(
        private RunFacadeInterface $runFacade,
        private CompilerFacadeInterface $compilerFacade,
    ) {}

    /**
     * Loads what is missing next to what the session has: a REPL and an nREPL
     * server go on with their definitions. The library of a PHAR could not be
     * loaded a second time, either, since it comes in by `require_once`.
     *
     * @param list<string> $namespaces
     */
    public function load(array $namespaces): void
    {
        $this->compilerFacade->initializeGlobalEnvironment();
        $environment = $this->compilerFacade->getGlobalEnvironment();
        $currentNs = $environment->getNs();
        $session = Registry::getInstance()->snapshot();

        [$phelFile, $tempDir] = $this->writeDocumentSource($namespaces);

        try {
            $namespace = $this->runFacade
                ->getNamespaceFromFile($phelFile)
                ->getNamespace();

            // Seed the topological sort with every requested namespace
            // (in addition to the temp doc namespace and core) so a stray
            // parse / require failure on the generated doc.phel cannot
            // silently drop one of them. CI saw `phel.async` go missing
            // intermittently otherwise.
            $namespaceInformation = $this->runFacade->getDependenciesForNamespace(
                [
                    dirname($phelFile),
                    ...$this->runFacade->getAllPhelDirectories(),
                ],
                [$namespace, 'phel.core', ...$namespaces],
            );

            // What a documented namespace prints is not documentation:
            // `doc --format=json` and the LSP own stdout. The generated file
            // does not run: all it requires comes before it, and each of its
            // paths would stay in the cache, one for every hover in an editor.
            StandardError::redirectEcho(function () use ($namespaceInformation, $namespace): void {
                foreach ($namespaceInformation as $info) {
                    if ($info->getNamespace() !== $namespace && !$this->isLoaded($info->getNamespace())) {
                        $this->runFacade->evalFile($info);
                    }
                }
            });
        } finally {
            unlink($phelFile);

            if ($tempDir !== null && is_dir($tempDir)) {
                rmdir($tempDir);
            }

            $this->restoreSession($session);
            if ($currentNs !== '') {
                $environment->setNs($currentNs);
            }
        }
    }

    private function isLoaded(string $namespace): bool
    {
        // The environment defines a few names in `phel.core` before it is loaded.
        return $namespace === CompilerConstants::PHEL_CORE_NAMESPACE
            ? Phel::hasDefinition($namespace, 'defn')
            : Phel::isNamespaceLoaded($namespace);
    }

    /**
     * What the session defined wins, `*ns*` and a `(def map ...)` included.
     *
     * @param RegistrySnapshot $session
     */
    private function restoreSession(array $session): void
    {
        $registry = Registry::getInstance();
        $merged = $registry->snapshot();
        foreach (['definitions', 'definitionsMetaData'] as $kind) {
            foreach ($session[$kind] as $ns => $entries) {
                $merged[$kind][$ns] = $entries + ($merged[$kind][$ns] ?? []);
            }
        }

        $registry->restore($merged);
    }

    /**
     * @param list<string> $namespaces
     *
     * @return array{0: string, 1: ?string}
     */
    private function writeDocumentSource(array $namespaces): array
    {
        $phelFile = $this->createDocumentPath();
        file_put_contents($phelFile, $this->documentSource($namespaces));

        return [$phelFile, dirname($phelFile)];
    }

    private function createDocumentPath(): string
    {
        // A unique per-call dir keeps concurrent processes (paratest workers,
        // parallel `phel doc` invocations) from clobbering a shared doc.phel,
        // and keeps the generated file out of the (possibly read-only) package
        // tree. Inside a PHAR sys_get_temp_dir() is fine too, but the cwd keeps
        // the generated namespace resolvable against the project's own sources.
        // An unwritable cwd (read-only sandbox) falls back to sys temp.
        $baseDirs = Phar::running() !== ''
            ? [$this->currentWorkingDir(), sys_get_temp_dir()]
            : [sys_get_temp_dir()];

        $suffix = '/.phel_temp_' . uniqid('', true);
        foreach ($baseDirs as $baseDir) {
            $tempDir = $baseDir . $suffix;
            if (@mkdir($tempDir, 0755, true) || is_dir($tempDir)) {
                return $tempDir . '/doc.phel';
            }
        }

        throw new RuntimeException(sprintf('Unable to create temporary directory at "%s%s".', array_last($baseDirs), $suffix));
    }

    private function currentWorkingDir(): string
    {
        $cwd = getcwd();
        if ($cwd === false) {
            throw new RuntimeException('Unable to determine current working directory.');
        }

        return $cwd;
    }

    /**
     * @param list<string> $namespaces
     */
    private function documentSource(array $namespaces): string
    {
        $requireNamespaces = '';
        foreach ($namespaces as $ns) {
            $requireNamespaces .= sprintf('(:require %s)', $ns);
        }

        // The dot separator, like any Phel source: `\` is deprecated and now
        // announces without the flag, so generating it here made `phel doc`
        // warn the user about a namespace only Phel writes (ADR 0014).
        return <<<EOF
;; Simply require all namespaces that should be documented
(ns phel-internal.doc
  {$requireNamespaces}
)
EOF;
    }
}
