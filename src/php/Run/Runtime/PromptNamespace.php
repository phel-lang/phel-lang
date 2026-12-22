<?php

declare(strict_types=1);

namespace Phel\Run\Runtime;

use Phel;
use Phel\Compiler\CompilerFacade;
use Phel\Shared\CompilerConstants;
use Phel\Shared\ScalarCoercion;

/**
 * A prompt is back in its namespace after an input that called `load-file`.
 * The rest of that input runs in the namespace of the file, as in a program.
 *
 * @internal
 */
final class PromptNamespace
{
    /** @var array{loaded: string, before: string, fileBefore: string}|null */
    private static ?array $move = null;

    /**
     * `load-file` calls it, with what `*ns*` and `*file*` were.
     */
    public static function movedByLoadFile(string $before, string $fileBefore): void
    {
        self::$move = ['loaded' => self::read('*ns*'), 'before' => $before, 'fileBefore' => $fileBefore];
    }

    /**
     * An input can end with an `ns` or `in-ns` form of its own, and that one
     * counts: `*file*` names the source of the last such form.
     *
     * @param string $inputSource the source name that the input was compiled with
     */
    public static function goBack(string $inputSource): void
    {
        $move = self::$move;
        self::$move = null;
        if ($move === null || self::read('*ns*') !== $move['loaded'] || self::read('*file*') === $inputSource) {
            return;
        }

        new CompilerFacade()->getGlobalEnvironment()->setNs($move['before']);
        Phel::setVar(CompilerConstants::PHEL_CORE_NAMESPACE, '*ns*', $move['before']);
        Phel::setVar(CompilerConstants::PHEL_CORE_NAMESPACE, '*file*', $move['fileBefore']);
    }

    private static function read(string $name): string
    {
        return ScalarCoercion::toString(Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, $name));
    }
}
