<?php

declare(strict_types=1);

namespace PhelTest\Unit\Nrepl\Domain\Op;

use Phel\Nrepl\Application\Op\CompletionsOp;
use Phel\Nrepl\Application\Session\SessionNamespaceBinder;
use Phel\Nrepl\Domain\Op\OpRequest;
use Phel\Nrepl\Domain\Session\SessionRegistry;
use Phel\Shared\Api\CompletionResultTransfer;
use Phel\Shared\Facade\ApiFacadeInterface;
use Phel\Shared\Facade\CompilerFacadeInterface;
use PHPUnit\Framework\TestCase;

final class CompletionsOpTest extends TestCase
{
    public function test_it_delegates_to_api_facade_complete_with_types(): void
    {
        $api = $this->createStub(ApiFacadeInterface::class);
        $api->method('replCompleteWithTypes')->willReturn([
            new CompletionResultTransfer('map', 'function'),
            new CompletionResultTransfer('map?', 'function'),
        ]);

        $op = $this->completionsOp($api);
        $responses = $op->handle(new OpRequest('completions', 'r1', null, [
            'op' => 'completions',
            'prefix' => 'ma',
        ]));

        self::assertCount(1, $responses);
        $completions = $responses[0]->payload['completions'];
        self::assertCount(2, $completions);
        self::assertSame(['candidate' => 'map', 'type' => 'function'], $completions[0]);
        self::assertContains('done', $responses[0]->payload['status']);
    }

    public function test_op_name_is_completions(): void
    {
        $op = $this->completionsOp($this->createStub(ApiFacadeInterface::class));
        self::assertSame('completions', $op->name());
    }

    private function completionsOp(ApiFacadeInterface $api): CompletionsOp
    {
        return new CompletionsOp(
            $api,
            new SessionNamespaceBinder($this->createStub(CompilerFacadeInterface::class), new SessionRegistry()),
        );
    }
}
