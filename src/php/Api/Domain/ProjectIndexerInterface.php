<?php

declare(strict_types=1);

namespace Phel\Api\Domain;

use Phel\Shared\Api\ProjectIndex;

/**
 * @internal
 */
interface ProjectIndexerInterface
{
    /**
     * @param list<string>          $srcDirs
     * @param array<string, string> $openTexts what counts for a file, by its real path, instead of its content on disk
     */
    public function index(array $srcDirs, array $openTexts = []): ProjectIndex;
}
