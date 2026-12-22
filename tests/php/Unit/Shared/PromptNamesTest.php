<?php

declare(strict_types=1);

namespace PhelTest\Unit\Shared;

use Phel;
use Phel\Shared\CompilerConstants;
use Phel\Shared\PromptNames;
use Phel\Shared\ReplConstants;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function preg_match;
use function preg_split;
use function sort;

final class PromptNamesTest extends TestCase
{
    protected function setUp(): void
    {
        Phel::clear();
    }

    protected function tearDown(): void
    {
        Phel::clear();
    }

    public function test_only_a_prompt_offers_names(): void
    {
        self::assertSame([], PromptNames::all());
        self::assertFalse(PromptNames::has('doc'));

        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE, true);

        self::assertContains('doc', PromptNames::all());
        self::assertTrue(PromptNames::has('doc'));
        self::assertFalse(PromptNames::has('fix'), 'it calls a service');
    }

    /**
     * What works in `user` works after `(ns my-app)`.
     */
    public function test_user_imports_the_same_names(): void
    {
        $startup = (string) file_get_contents(dirname(__DIR__, 4) . '/resources/repl/startup.phel');
        self::assertSame(1, preg_match('/:require phel\.repl :refer \[([^\]]+)\]/', $startup, $import));
        $imported = preg_split('/\s+/', $import[1]);
        sort($imported);

        Phel::addDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, ReplConstants::REPL_MODE, true);

        self::assertSame($imported, PromptNames::all());
    }
}
