<?php

declare(strict_types=1);

namespace Phel\Nrepl\Application\Op;

use Phel\Nrepl\Application\Session\SessionNamespaceBinder;
use Phel\Nrepl\Domain\Op\OpHandlerInterface;
use Phel\Nrepl\Domain\Op\OpRequest;
use Phel\Nrepl\Domain\Op\OpResponse;
use Phel\Nrepl\Domain\Op\OpStatus;
use Phel\Shared\Facade\ApiFacadeInterface;

/**
 * @internal
 */
final readonly class CompletionsOp implements OpHandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private SessionNamespaceBinder $namespaceBinder,
    ) {}

    public function name(): string
    {
        return 'completions';
    }

    public function handle(OpRequest $request): array
    {
        $prefix = $request->stringParam('prefix');
        $namespace = $request->stringParam('ns');
        $results = $this->namespaceBinder->within(
            $request,
            fn(): array => $this->apiFacade->replCompleteWithTypes($prefix),
            $this->namespaceBinder->exists($namespace) ? $namespace : '',
        );

        $completions = [];
        foreach ($results as $result) {
            $completions[] = [
                'candidate' => $result->candidate,
                'type' => $result->type,
            ];
        }

        return [OpResponse::forRequest(
            $request,
            ['completions' => $completions],
            [OpStatus::DONE],
        )];
    }
}
