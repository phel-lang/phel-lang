<?php

declare(strict_types=1);

namespace Phel\Mcp\Application;

use Phel\Mcp\Application\Tool\ListLimit;
use Phel\Mcp\Domain\Tool\InvalidToolArgumentException;
use Phel\Mcp\Domain\Tool\ToolArguments;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\RunFacadeInterface;
use Phel\Shared\Munge;
use Phel\Shared\ScalarCoercion;
use Throwable;

use function array_map;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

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
     * @return array<string, mixed>
     */
    private function analyze(ToolArguments $arguments): array
    {
        $diagnostics = $this->apiFacade->analyzeDaemonSource($arguments->requiredString('source'), $arguments->requiredString('uri'));

        return ListLimit::payload(
            'diagnostics',
            array_map(static fn(Diagnostic $d): array => $d->toArray(), $diagnostics),
            ListLimit::DIAGNOSTICS,
        );
    }

    /**
     * Without `namespaces` the search covers the standard library and every
     * project namespace, which the search loads itself in this fresh process,
     * so the answer does not depend on what an earlier call happened to load.
     * A project that fails to load still gets the standard library, and the
     * reason in `projectLoadError`.
     *
     * @return array<string, mixed>
     */
    private function doc(ToolArguments $arguments): array
    {
        $search = $arguments->requiredString('search');
        $namespaces = $arguments->optionalStringList('namespaces');
        $project = $this->runFacade->getAllNamespaces();
        if ($namespaces !== []) {
            return $this->docPayload($this->apiFacade->searchFunctionDocs($search, $namespaces), $project);
        }

        try {
            return $this->docPayload($this->apiFacade->searchFunctionDocs($search, [], $project), $project);
        } catch (Throwable $throwable) {
            return [
                ...$this->docPayload($this->apiFacade->searchFunctionDocs($search), $project),
                'projectLoadError' => $throwable->getMessage(),
            ];
        }
    }

    /**
     * The `phel doc --format=json` matches, shaped for an agent:
     *
     * - A project namespace by its source name: the registry keeps
     *   `app.user_repository` for `app.user-repository`, which `require`
     *   would not find.
     * - `githubUrl` only for the standard library: it points into phel-lang.
     * - No `description`, which repeats `doc` on one line.
     * - At most `ListLimit::MATCHES`, the best first.
     *
     * @param list<array<string, mixed>> $matches
     * @param list<string>               $project source names of the project namespaces
     *
     * @return array<string, mixed>
     */
    private function docPayload(array $matches, array $project): array
    {
        $munge = new Munge();
        $sourceNames = [];
        foreach ($project as $namespace) {
            $sourceNames[$munge->encodeRegistryKey($namespace)] = $namespace;
        }

        $shaped = [];
        foreach ($matches as $match) {
            unset($match['description']);
            $label = ScalarCoercion::toString($match['namespace'] ?? '');
            $source = $sourceNames[$label] ?? null;
            if ($source !== null && $source !== $label) {
                $name = substr(ScalarCoercion::toString($match['name'] ?? ''), strlen($label) + 1);
                $match['namespace'] = $source;
                $match['name'] = $source . '/' . $name;
                $match['requireNs'] = $source;
                $match['require'] = sprintf('(:require %s :refer [%s])', $source, $name);
            }

            if (!str_starts_with(ScalarCoercion::toString($match['requireNs'] ?? ''), 'phel.')) {
                unset($match['githubUrl']);
            }

            $shaped[] = $match;
        }

        return ListLimit::payload('matches', $shaped, ListLimit::MATCHES);
    }
}
