<?php

declare(strict_types=1);

namespace Phel\Run\Domain\Init;

use function ctype_digit;
use function preg_replace;
use function strtolower;

/**
 * @internal
 */
final class NamespaceNormalizer
{
    /**
     * The `.main` suffix matches the `main.phel` entry module the scaffolder writes.
     */
    public function normalize(string $projectName): string
    {
        return $this->startingWithALetter(strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $projectName))) . '.main';
    }

    /**
     * No namespace starts with a digit, and a name in another script can leave nothing.
     */
    public function startingWithALetter(string $base): string
    {
        return match (true) {
            $base === '' => 'app',
            ctype_digit($base[0]) => 'app' . $base,
            default => $base,
        };
    }
}
