<?php

declare(strict_types=1);

namespace PhelTest\Unit\Architecture;

use PHPUnit\Framework\TestCase;

use function file_get_contents;

/**
 * Rector removes set constants between minor releases, which is a fatal error
 * for the whole quality run (#3133). In 2.9.7 it pointed the ones for a PHP
 * version to an empty file instead, which turns their rules off without a word.
 */
final class RectorSetListConstantsTest extends TestCase
{
    public function test_the_config_takes_its_sets_from_methods_and_not_from_constants(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../../../../rector.php');

        self::assertStringContainsString('->withPhpSets()', $config);
        self::assertDoesNotMatchRegularExpression('/SetList::\w+/', $config);
    }
}
