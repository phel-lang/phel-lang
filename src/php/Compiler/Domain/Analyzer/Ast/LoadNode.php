<?php

declare(strict_types=1);

namespace Phel\Compiler\Domain\Analyzer\Ast;

use Phel\Compiler\Domain\Analyzer\Environment\NodeEnvironmentInterface;
use Phel\Lang\SourceLocation;

/**
 * @internal
 */
final class LoadNode extends AbstractNode
{
    public function __construct(
        NodeEnvironmentInterface $env,
        private readonly string $path,
        private readonly string $callerNamespace,
        ?SourceLocation $sourceLocation = null,
    ) {
        parent::__construct($env, $sourceLocation);
    }

    /**
     * As it is written: a leading `/` starts at a source directory.
     */
    public function getPath(): string
    {
        return $this->path;
    }

    public function getCallerNamespace(): string
    {
        return $this->callerNamespace;
    }
}
