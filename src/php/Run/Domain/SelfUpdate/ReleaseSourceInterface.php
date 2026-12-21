<?php

declare(strict_types=1);

namespace Phel\Run\Domain\SelfUpdate;

/**
 * @internal
 */
interface ReleaseSourceInterface
{
    /**
     * @throws ReleaseSourceException
     */
    public function releases(): AvailableReleases;

    /**
     * @throws ReleaseSourceException
     *
     * @return string the bytes as they arrived, not checked against the digest
     */
    public function download(Release $release): string;
}
