<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Throwable;

use function array_map;
use function sprintf;

/**
 * The child side of every tool that loads or runs project code: `eval`,
 * `analyze` and `doc` (ADR 0024). Each call runs in a fresh `_mcp-worker`
 * process, so project code can neither write to the protocol stream, end
 * the server, nor leave state that changes the next call's answer.
 *
 * @internal
 */
final readonly class WorkerTasks
{
    public const string EVAL = 'eval';

    public const string ANALYZE = 'analyze';

    public const string DOC = 'doc';

    public function __construct(
        private EvalWorker $evalWorker,
        private ApiFacadeInterface $apiFacade,
        private RunFacadeInterface $runFacade,
    ) {}

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    public function run(string $task, array $arguments): array
    {
        $arguments = new ToolArguments($arguments);

        return match ($task) {
            self::EVAL => $this->evalWorker->evaluate($arguments->requiredString('code')),
            self::ANALYZE => $this->analyze($arguments),
            self::DOC => $this->doc($arguments),
            default => throw new InvalidToolArgumentException(sprintf('Unknown worker task "%s".', $task)),
        };
    }

    /**
     * @return array{diagnostics: list<array<string, mixed>>}
     */
    private function analyze(ToolArguments $arguments): array
    {
        $diagnostics = $this->apiFacade->analyzeDaemonSource($arguments->requiredString('source'), $arguments->requiredString('uri'));

        return ['diagnostics' => array_map(static fn(Diagnostic $d): array => $d->toArray(), $diagnostics)];
    }

    /**
     * Without `namespaces` the search covers the standard library and every
     * project namespace, loaded first, so the answer does not depend on what
     * an earlier call happened to load.
     *
     * @return array<string, mixed>
     */
    private function doc(ToolArguments $arguments): array
    {
        $namespaces = $arguments->optionalStringList('namespaces');
        $loadError = $namespaces === [] ? $this->loadProjectNamespaces() : null;
        $result = ['matches' => $this->apiFacade->searchFunctionDocs($arguments->requiredString('search'), $namespaces)];

        return $loadError === null ? $result : [...$result, 'projectLoadError' => $loadError];
    }

    private function loadProjectNamespaces(): ?string
    {
        try {
            $this->runFacade->loadPhelNamespaces();
            $namespaces = $this->runFacade->getDependenciesForNamespace(
                $this->runFacade->getAllPhelDirectories(),
                $this->runFacade->getAllNamespaces(),
            );
            foreach ($namespaces as $namespace) {
                $this->runFacade->evalFile($namespace);
            }

            return null;
        } catch (Throwable $throwable) {
            return $throwable->getMessage();
        }
    }
}
