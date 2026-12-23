<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter;

use Phel\Compiler\Domain\Analyzer\TypeAnalyzer\SpecialForm\LocalBindingName;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;
use Phel\Lang\Symbol;

use function in_array;

/**
 * PHP takes neither the name of a superglobal nor the same name twice in one
 * parameter list. Phel takes `_GET`, and `-x` beside `_x`, which PHP writes alike.
 *
 * @internal
 */
final readonly class PhpParameterNames
{
    public function __construct(
        private OutputEmitterInterface $outputEmitter,
    ) {}

    /**
     * @param array<int, Symbol> $symbols
     *
     * @return array<int, Symbol> the same symbols, with another name where PHP does not take the own one
     */
    public function of(array $symbols): array
    {
        $names = [];
        foreach ($symbols as $i => $symbol) {
            $names[$i] = $this->outputEmitter->mungeEncode($symbol->getName());
        }

        $used = [];
        foreach ($names as $i => $name) {
            $free = $name;
            while (LocalBindingName::isSuperglobal($free) || isset($used[$free]) || ($free !== $name && in_array($free, $names, true))) {
                $free .= '_';
            }

            $used[$free] = true;
            if ($free !== $name) {
                $symbols[$i] = Symbol::create($free)->copyLocationFrom($symbols[$i])->withMeta($symbols[$i]->getMeta());
            }
        }

        return $symbols;
    }
}
