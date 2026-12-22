<?php

declare(strict_types=1);

/**
 * Tells whether two archives hold the same: files, content, permissions,
 * timestamps, metadata and stub. Their bytes can differ all the same: PHP with
 * zlib-ng, as on Fedora, compresses the same file to something else.
 *
 * Usage: php build/compare-phars.php released/phel.phar rebuilt/phel.phar
 * Exit code: 0 same, 1 different, 2 not an archive.
 */
if ($argc !== 3) {
    fwrite(STDERR, "Usage: php build/compare-phars.php <archive> <archive>\n");
    exit(2);
}

/**
 * @return array<string, string> a digest by what it stands for
 */
$describe = static function (string $file): array {
    // Opening it checks the signature over all bytes.
    $phar = new Phar($file);
    $parts = [
        'the stub' => $phar->getStub(),
        'the metadata' => serialize($phar->getMetadata()),
        // Without one, PHP answers the path of the archive.
        'the alias' => $phar->getAlias() === $phar->getPath() ? '' : (string) $phar->getAlias(),
    ];

    $packed = 0;
    foreach (new RecursiveIteratorIterator($phar) as $entry) {
        $path = substr($entry->getPathname(), strlen('phar://' . $phar->getPath()));
        $packed += $entry->getCompressedSize();
        $parts[$path] = implode(' ', [
            hash('sha256', $entry->getContent()),
            decoct($entry->getPerms()),
            $entry->getMTime(),
            serialize($entry->getMetadata()),
        ]);
    }

    // Bytes that belong to no file would show up here.
    $parts['the size of all but the files'] = (string) (filesize($file) - $packed);

    return $parts;
};

try {
    [$first, $second] = [$describe($argv[1]), $describe($argv[2])];
} catch (Exception $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}

$different = [];
foreach ($first + $second as $part => $_) {
    if (($first[$part] ?? null) !== ($second[$part] ?? null)) {
        $different[] = match (true) {
            !isset($first[$part]) => $part . ' (only in the second)',
            !isset($second[$part]) => $part . ' (only in the first)',
            default => (string) $part,
        };
    }
}

if ($different === []) {
    printf("Same content: %d files\n", count($first) - 4);
    exit(0);
}

printf("Different: %d\n", count($different));
foreach (array_slice($different, 0, 20) as $part) {
    echo '  ', $part, "\n";
}

exit(1);
