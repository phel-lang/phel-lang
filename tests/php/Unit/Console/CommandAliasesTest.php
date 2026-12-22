<?php

declare(strict_types=1);

namespace PhelTest\Unit\Console;

use Phel;
use Phel\Console\ConsoleFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function explode;

/**
 * Short aliases for high-frequency commands (#2507).
 */
final class CommandAliasesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provider(): iterable
    {
        yield 'run -> r' => ['run', 'r'];
        yield 'test -> t' => ['test', 't'];
        yield 'build -> b' => ['build', 'b'];
        yield 'eval -> e' => ['eval', 'e'];
        yield 'format -> fmt' => ['format', 'fmt'];
    }

    #[DataProvider('provider')]
    public function test_alias_resolves_to_command(string $name, string $alias): void
    {
        Phel::bootstrap(__DIR__);
        $application = new ConsoleFactory()->createConsoleBootstrap();

        // find() resolves both canonical names and aliases; an unknown or
        // ambiguous alias would throw.
        self::assertSame($name, $application->find($alias)->getName());
    }

    /**
     * Since version 8.2, Symfony runs `profile report` as `profile:report`
     * when there is such a command, so an argument would change its meaning.
     */
    public function test_no_argument_of_a_command_is_read_as_a_sub_command(): void
    {
        Phel::bootstrap(__DIR__);
        $commands = new ConsoleFactory()->createConsoleBootstrap()->all();
        $hiding = [];

        foreach (array_keys($commands) as $name) {
            $parent = explode(':', $name)[0];
            if ($parent !== $name && $parent !== 'list' && isset($commands[$parent]) && $commands[$parent]->getDefinition()->getArgumentCount() > 0) {
                $hiding[] = $name;
            }
        }

        self::assertSame([], $hiding);
    }
}
