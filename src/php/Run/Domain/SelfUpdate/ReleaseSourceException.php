<?php

declare(strict_types=1);

namespace Phel\Run\Domain\SelfUpdate;

use RuntimeException;

/**
 * @internal the releases could not be read
 */
final class ReleaseSourceException extends RuntimeException {}
