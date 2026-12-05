<?php

declare(strict_types=1);

namespace Phel\Mcp\Domain\Tool;

use InvalidArgumentException;

/**
 * An argument a tool cannot use. The spec reports input validation as a tool
 * result with `isError`, so the model can correct the call and retry.
 *
 * @internal
 */
final class InvalidToolArgumentException extends InvalidArgumentException {}
