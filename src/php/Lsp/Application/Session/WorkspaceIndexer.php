<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Session;

use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\Document\Document;
use Phel\Shared\Api\ProjectIndex;
use Phel\Shared\Facade\ApiFacadeInterface;

use function file_get_contents;
use function is_file;

/**
 * Keeps the project index in step with the editor. An open document counts as it
 * is in its buffer, saved or not: the editor applies an answer to that text.
 *
 * @internal
 */
final class WorkspaceIndexer
{
    /** @var array<string, string> the open texts in the index, by file */
    private array $indexedTexts = [];

    public function __construct(
        private readonly ApiFacadeInterface $apiFacade,
        private readonly UriConverter $uris,
    ) {}

    /**
     * @param string $current the document that the request is about
     */
    public function index(Session $session, string $current = ''): void
    {
        $roots = $session->workspaceRoots();
        if ($roots === []) {
            return;
        }

        $this->indexedTexts = $this->openTexts($session, $current);
        $session->setProjectIndex($this->apiFacade->indexProject($roots, $this->indexedTexts));
    }

    /**
     * Reads the workspace again when a document was opened, changed or closed since.
     */
    public function refresh(Session $session, string $current): void
    {
        if ($session->projectIndex() instanceof ProjectIndex && $this->openTexts($session, $current) !== $this->indexedTexts) {
            $this->index($session, $current);
        }
    }

    /**
     * The project as it would be with these texts. The session keeps its index.
     *
     * @param array<string, string> $changedTexts by file
     */
    public function indexWith(Session $session, array $changedTexts): ProjectIndex
    {
        return $this->apiFacade->indexProject($session->workspaceRoots(), [...$this->indexedTexts, ...$changedTexts]);
    }

    /**
     * The text of a file that the index was made from, null when it is gone.
     */
    public function textOf(string $file): ?string
    {
        if (isset($this->indexedTexts[$file])) {
            return $this->indexedTexts[$file];
        }

        $text = is_file($file) ? file_get_contents($file) : false;

        return $text === false ? null : $text;
    }

    /**
     * @return array<string, string>
     */
    private function openTexts(Session $session, string $current): array
    {
        $texts = [];
        foreach ($this->uris->rememberDocuments($session->documents()->uris(), $current) as $path => $uri) {
            $document = $session->documents()->get($uri);
            if ($document instanceof Document) {
                $texts[$path] = $document->text;
            }
        }

        return $texts;
    }
}
