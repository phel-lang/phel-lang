<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Emitter\OutputEmitter\NodeEmitter\Specialized;

use Phel\Compiler\Domain\Analyzer\Ast\AbstractNode;
use Phel\Compiler\Domain\Analyzer\Ast\LocalVarNode;
use Phel\Compiler\Domain\Emitter\OutputEmitterInterface;

/**
 * An argument that the generated code reads more than once. A local is read again
 * as it is, any other argument runs once and stays in a temporary.
 *
 * @internal
 */
final readonly class RepeatedArgument
{
    private const string TEMPORARY = '$__phel_subject';

    private function __construct(
        public string $first,
        public string $again,
    ) {}

    public static function of(AbstractNode $argument, OutputEmitterInterface $outputEmitter): self
    {
        $php = $outputEmitter->captureNodeAsExpression($argument);

        return $argument instanceof LocalVarNode
            ? new self($php, $php)
            : new self('(' . self::TEMPORARY . ' = ' . $php . ')', self::TEMPORARY);
    }
}
