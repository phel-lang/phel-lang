<?php

declare(strict_types=1);

namespace Phel\Run\Application\SelfUpdate;

use function flock;
use function rename;

use const LOCK_UN;

/**
 * The last step of an update: a rename that loads no class. PHP reads each
 * class of a running PHAR from its path, so once another archive is there the
 * next class of this process would be cut out of the wrong file.
 *
 * @internal
 */
final readonly class PharReplacement
{
    /**
     * @param resource|null $lock on the PHAR that is replaced
     */
    public function __construct(
        public string $version,
        public string $newFile,
        private string $pharPath,
        private mixed $lock,
    ) {}

    public function apply(): bool
    {
        $replaced = @rename($this->newFile, $this->pharPath);
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
        }

        return $replaced;
    }
}
