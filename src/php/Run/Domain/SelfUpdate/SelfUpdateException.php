<?php

declare(strict_types=1);

namespace Phel\Run\Domain\SelfUpdate;

use RuntimeException;

/**
 * @internal The update stopped and the running `phel.phar` is as it was.
 */
final class SelfUpdateException extends RuntimeException {}
