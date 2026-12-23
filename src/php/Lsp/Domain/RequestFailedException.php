<?php

declare(strict_types=1);

namespace Phel\Lsp\Domain;

use RuntimeException;

/**
 * A well-formed request that cannot be done. The editor shows the message.
 *
 * @internal
 */
final class RequestFailedException extends RuntimeException {}
