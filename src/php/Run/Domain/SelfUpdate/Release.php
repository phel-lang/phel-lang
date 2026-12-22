<?php

declare(strict_types=1);

namespace Phel\Run\Domain\SelfUpdate;

use function ltrim;
use function version_compare;

/**
 * A published `phel.phar`.
 *
 * @internal
 */
final readonly class Release
{
    /**
     * @param string $version the tag, such as `v1.2.0`
     * @param string $sha256  of the archive, in lowercase hex
     */
    public function __construct(
        public string $version,
        public string $url,
        public string $sha256,
    ) {}

    public function isNewerThan(string $version): bool
    {
        return version_compare(ltrim($this->version, 'v'), ltrim($version, 'v'), '>');
    }

    public function sharesMajorWith(string $version): bool
    {
        return (int) ltrim($this->version, 'v') === (int) ltrim($version, 'v');
    }
}
