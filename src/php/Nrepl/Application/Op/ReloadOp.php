<?php

declare(strict_types=1);

namespace Phel\Nrepl\Application\Op;

use Phel\Nrepl\Application\Session\SessionNamespaceBinder;
use Phel\Nrepl\Domain\Op\OpHandlerInterface;
use Phel\Nrepl\Domain\Op\OpRequest;
use Phel\Shared\CompileOptions;
use Phel\Shared\Facade\RunFacadeInterface;

/**
 * Reloads project namespaces whose source files changed since the last load
 * (or all of them when the `all` param is truthy), delegating to the
 * `phel.repl/reload!` / `phel.repl/reload-all!` helpers. Editors bind this to
 * a "reload changed namespaces" shortcut.
 *
 * @internal
 */
final readonly class ReloadOp implements OpHandlerInterface
{
    public function __construct(
        private RunFacadeInterface $runFacade,
        private EvalResultResponder $responder,
        private SessionNamespaceBinder $namespaceBinder,
    ) {}

    public function name(): string
    {
        return 'reload';
    }

    public function handle(OpRequest $request): array
    {
        $all = $request->stringParam('all');
        $reloadFn = ($all === '1' || $all === 'true') ? 'reload-all!' : 'reload!';

        return $this->namespaceBinder->within($request, fn(): array => $this->responder->respond(
            $request,
            $this->runFacade->structuredEval('(phel.repl/' . $reloadFn . ')', new CompileOptions()),
            'reload failed.',
        ));
    }
}
