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

/**
 * "Go to definition" opens the file and line that `info` answers (#4309).
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PlaceOfCodeFromAnEditorTest extends TestCase
{
    private const string PATH = '/work/src/shop/cart.phel';

    private const string BUFFER = <<<'PHEL'
        (ns shop.cart
          (:require phel.string :as str)
          (:require phel.walk :refer [postwalk]))

        (defn total [xs]
          (apply + xs))
        PHEL;

    private OpDispatcher $dispatcher;

    private string $session;

    protected function setUp(): void
    {
        Phel::bootstrap(__DIR__);
        $factory = new NreplFactory();
        $factory->getRunFacade()->loadPhelNamespaces();
        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::INTERACTIVE_MODE, true);

        $this->dispatcher = $factory->createOpDispatcher();
        $this->session = $this->request(['op' => 'clone'])['new-session'];
        $this->request(['op' => 'load-file', 'file' => self::BUFFER, 'file-path' => self::PATH, 'file-name' => 'cart.phel']);
    }

    public function test_a_loaded_buffer_keeps_its_places(): void
    {
        self::assertSame(['shop.cart', self::PATH, 5], $this->definitionOf('total'));
    }

    public function test_a_form_keeps_its_place_in_the_buffer(): void
    {
        $this->request(['op' => 'eval', 'code' => "(defn tax [x]\n  (* x 2))", 'ns' => 'shop.cart', 'file' => self::PATH, 'line' => 8, 'column' => 1]);

        self::assertSame(['shop.cart', self::PATH, 8], $this->definitionOf('tax'));
    }

    public function test_a_form_without_a_place_has_no_file(): void
    {
        $this->request(['op' => 'eval', 'code' => '(defn typed [] 1)', 'ns' => 'shop.cart']);

        self::assertSame(['shop.cart', '', 0], $this->definitionOf('typed'));
    }

    public function test_an_alias_and_an_imported_name_lead_to_the_function(): void
    {
        foreach (['str/join' => 'phel.string', 'postwalk' => 'phel.walk', 'map' => 'phel.core'] as $symbol => $namespace) {
            [$found, $file, $line] = $this->definitionOf($symbol);

            self::assertSame($namespace, $found, $symbol);
            self::assertFileExists($file, $symbol);
            self::assertGreaterThan(1, $line, $symbol);
        }
    }

    public function test_an_error_names_its_place(): void
    {
        $form = ['op' => 'eval', 'code' => "(defn broken [x]\n  (nope x))", 'ns' => 'shop.cart'];

        self::assertStringStartsWith(
            'AnalyzerException (' . self::PATH . ":21): Cannot resolve symbol 'nope'",
            $this->request([...$form, 'file' => self::PATH, 'line' => 20])['err'],
        );
        self::assertStringStartsWith("AnalyzerException: Cannot resolve symbol 'nope'", $this->request($form)['err']);

        $file = ['op' => 'load-file', 'file' => "(ns shop.cart)\n\n(nope 1)"];
        self::assertStringStartsWith(
            'AnalyzerException (' . self::PATH . ":3): Cannot resolve symbol 'nope'",
            $this->request([...$file, 'file-path' => self::PATH, 'file-name' => 'cart.phel'])['err'],
        );
        self::assertStringStartsWith(
            "AnalyzerException (cart.phel:3): Cannot resolve symbol 'nope'",
            $this->request([...$file, 'file-name' => 'cart.phel'])['err'],
        );
    }

    /**
     * @return array{string, string, int}
     */
    private function definitionOf(string $symbol): array
    {
        $info = $this->request(['op' => 'info', 'sym' => $symbol, 'ns' => 'shop.cart'])['info'];

        return [$info['ns'], $info['file'], $info['line']];
    }

    /**
     * @return array<string, mixed>
     */
    private function request(array $request): array
    {
        return $this->dispatcher->dispatch([...$request, 'session' => $this->session ?? null])[0]->payload;
    }
}
