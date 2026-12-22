<?php

declare(strict_types=1);

namespace Phel\Run\Runtime;

use Phel;
use Phel\Compiler\CompilerFacade;
use Phel\Compiler\Domain\Analyzer\Environment\GlobalEnvironmentInterface;
use Phel\Shared\CompilerConstants;
use Phel\Shared\Munge;
use Phel\Shared\ScalarCoercion;

/**
 * A prompt is back in its namespace after an input that failed, or that called
 * `load-file`. The rest of that input runs in the namespace of the file, as in
 * a program.
 *
 * @phpstan-type Place array{ns: string, file: string}
 *
 * @internal
 */
final class PromptNamespace
{
    /** @var array{loaded: string, before: Place}|null */
    private static ?array $move = null;

    /**
     * @return Place
     */
    public static function here(GlobalEnvironmentInterface $environment): array
    {
        return ['ns' => $environment->getNs(), 'file' => self::read('*file*')];
    }

    /**
     * @param Place $place
     */
    public static function backTo(array $place, GlobalEnvironmentInterface $environment): void
    {
        self::$move = null;
        $environment->setNs($place['ns']);
        Phel::setVar(CompilerConstants::PHEL_CORE_NAMESPACE, '*ns*', Munge::displayNs($place['ns']));
        Phel::setVar(CompilerConstants::PHEL_CORE_NAMESPACE, '*file*', $place['file']);
    }

    /**
     * `load-file` calls it, with what `*ns*` and `*file*` were.
     */
    public static function movedByLoadFile(string $before, string $fileBefore): void
    {
        self::$move = ['loaded' => self::read('*ns*'), 'before' => ['ns' => $before, 'file' => $fileBefore]];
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
        if ($move !== null && self::read('*ns*') === $move['loaded'] && self::read('*file*') !== $inputSource) {
            self::backTo($move['before'], new CompilerFacade()->getGlobalEnvironment());
        }
    }

    private static function read(string $name): string
    {
        return ScalarCoercion::toString(Phel::getDefinition(CompilerConstants::PHEL_CORE_NAMESPACE, $name));
    }
}
