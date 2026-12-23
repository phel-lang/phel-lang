<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Document;

use Phel\Lsp\Application\Convert\UriConverter;

use function clearstatcache;
use function explode;
use function file_get_contents;
use function is_file;
use function stat;
use function str_replace;

/**
 * The lines of a file as the editor sees them: from its buffer, or from the disk
 * when the file is not open.
 *
 * @internal
 */
final class SourceLines
{
    private string $lastFile = '';

    /** @var list<string> */
    private array $lastLines = [];

    public function __construct(
        private readonly DocumentStore $documents,
        private readonly UriConverter $uris,
    ) {}

    /**
     * @param int $line counted from 1
     */
    public function lineOf(string $uri, int $line): string
    {
        $clientUri = $this->uris->toClientUri($uri);
        $document = $this->documents->get($clientUri);
        if ($document instanceof Document) {
            return $document->lineAt($line - 1) ?? '';
        }

        return $this->linesOf($this->uris->toFilePath($clientUri))[$line - 1] ?? '';
    }

    /**
     * Places come file by file, so keeping the last file is enough.
     *
     * @return list<string>
     */
    private function linesOf(string $path): array
    {
        clearstatcache(true, $path);
        $stat = is_file($path) ? stat($path) : false;
        if ($stat === false) {
            return [];
        }

        $file = $path . '|' . $stat['mtime'] . '|' . $stat['size'];
        if ($file !== $this->lastFile) {
            $this->lastFile = $file;
            $this->lastLines = explode("\n", str_replace("\r\n", "\n", (string) file_get_contents($path)));
        }

        return $this->lastLines;
    }
}
