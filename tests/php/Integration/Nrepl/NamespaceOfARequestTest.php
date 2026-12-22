<?php

declare(strict_types=1);

namespace PhelTest\Integration\Nrepl;

use Phel;
use Phel\Nrepl\Domain\Op\OpDispatcher;
use Phel\Nrepl\NreplFactory;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

use function array_column;

/**
 * An editor names the namespace of the buffer in each request (#4308).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class NamespaceOfARequestTest extends TestCase
{
    private OpDispatcher $dispatcher;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        $factory = new NreplFactory();
        $factory->getRunFacade()->loadPhelNamespaces();
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);

        $this->dispatcher = $factory->createOpDispatcher();
        $this->eval('(ns shop.cart (:require phel.string :as str))', $this->openSession());
        $this->eval('(defn total [] :total)', $this->openSession(), 'shop.cart');
    }

    public function test_a_form_runs_in_the_namespace_that_the_request_names(): void
    {
        $session = $this->openSession();

        self::assertSame(':total', $this->eval('(total)', $session, 'shop.cart')['value']);
        self::assertSame('"a,b"', $this->eval('(str/join "," ["a" "b"])', $session, 'shop.cart')['value']);
        self::assertSame("#'shop.cart/tax", $this->eval('(def tax 1)', $session, 'shop.cart')['value']);
        self::assertSame(['shop.cart', '"shop.cart"'], $this->namespaceAndValue($this->eval('*ns*', $session, 'shop.cart')));
    }

    public function test_the_session_stays_where_it_is(): void
    {
        $session = $this->openSession();

        foreach (['1', '(nope)', '(ns elsewhere)', ''] as $code) {
            $this->eval($code, $session, 'shop.cart');
            self::assertSame(['user', '"user"'], $this->namespaceAndValue($this->eval('*ns*', $session)), $code);
        }
    }

    public function test_a_request_without_a_session_leaves_the_next_one_alone(): void
    {
        $this->eval('(ns scratch)');
        $this->eval('1', null, 'shop.cart');

        self::assertSame(['scratch', '"scratch"'], $this->namespaceAndValue($this->eval('*ns*')));
    }

    /**
     * A prompt sends the namespace of the last answer with its next form.
     */
    public function test_the_answer_names_the_namespace_that_the_form_moved_to(): void
    {
        $session = $this->openSession();

        self::assertSame('elsewhere', $this->eval('(ns elsewhere)', $session, 'user')['ns']);
        self::assertSame('elsewhere', $this->eval('', $session, 'elsewhere')['ns']);
    }

    public function test_an_unknown_namespace_is_an_error(): void
    {
        $responses = $this->dispatcher->dispatch(['op' => 'eval', 'code' => '(def landed 1)', 'ns' => 'no.such.ns', 'session' => $this->openSession()]);

        self::assertCount(1, $responses);
        self::assertSame(['error', 'namespace-not-found', 'done'], $responses[0]->payload['status']);
        self::assertSame('no.such.ns', $responses[0]->payload['ns']);
        self::assertNull(Phel::getDefinition('user', 'landed'));
    }

    public function test_completion_knows_the_names_and_aliases_of_the_namespace(): void
    {
        $session = $this->openSession();

        self::assertContains('total', $this->completions('tot', $session, 'shop.cart'));
        self::assertContains('str/join', $this->completions('str/jo', $session, 'shop.cart'));
        self::assertNotContains('str/join', $this->completions('str/jo', $session));

        $this->eval('(in-ns shop.cart)', $session);
        $this->eval('1', $this->openSession());
        self::assertContains('str/join', $this->completions('str/jo', $session), 'the namespace of the session');
        self::assertContains('str/join', $this->completions('str/jo', $session, 'no.such.ns'), 'as a fallback');
    }

    public function test_no_operation_moves_a_session_to_the_namespace_of_another(): void
    {
        $session = $this->openSession();
        $this->eval('(in-ns shop.cart)', $session);
        $other = $this->openSession();

        foreach ([['op' => 'reload'], ['op' => 'run-tests', 'ns' => 'shop.cart'], ['op' => 'eval', 'code' => '']] as $request) {
            $this->eval('1', $other);
            $this->dispatcher->dispatch([...$request, 'session' => $session]);
            self::assertSame('"shop.cart"', $this->eval('*ns*', $session)['value'], $request['op']);
        }
    }

    private function openSession(): string
    {
        return $this->dispatcher->dispatch(['op' => 'clone'])[0]->payload['new-session'];
    }

    /**
     * @return array<string, mixed>
     */
    private function eval(string $code, ?string $session = null, ?string $namespace = null): array
    {
        $request = ['op' => 'eval', 'code' => $code];
        if ($session !== null) {
            $request['session'] = $session;
        }

        if ($namespace !== null) {
            $request['ns'] = $namespace;
        }

        return $this->dispatcher->dispatch($request)[0]->payload;
    }

    /**
     * @return array{mixed, mixed}
     */
    private function namespaceAndValue(array $payload): array
    {
        return [$payload['ns'], $payload['value']];
    }

    /**
     * @return list<string>
     */
    private function completions(string $prefix, string $session, ?string $namespace = null): array
    {
        $request = ['op' => 'completions', 'prefix' => $prefix, 'session' => $session];
        if ($namespace !== null) {
            $request['ns'] = $namespace;
        }

        return array_column($this->dispatcher->dispatch($request)[0]->payload['completions'], 'candidate');
    }
}
