<?php

declare(strict_types=1);

namespace Phel\Api\Domain;

/**
 * @internal
 */
enum BindingStepKind
{
    case Reads;
    case Binds;
    case Scope;
}
