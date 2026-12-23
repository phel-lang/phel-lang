<?php

declare(strict_types=1);

namespace Phel\Lsp\Application\Handler;

use Phel\Lsp\Application\Convert\UriConverter;
use Phel\Lsp\Application\HandlerInterface;
use Phel\Lsp\Application\Session\Session;
use Phel\Lsp\LspConfig;
use Phel\Shared\Facade\ApiFacadeInterface;

use function is_array;
use function is_string;

/**
 * Handles `initialize`. Advertises the capabilities the server implements
 * and primes the project index from the workspace root(s).
 *
 * @internal
 */
final readonly class InitializeHandler implements HandlerInterface
{
    public function __construct(
        private ApiFacadeInterface $apiFacade,
        private UriConverter $uris,
    ) {}

    public function method(): string
    {
        return 'initialize';
    }

    public function isNotification(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    public function handle(array $params, Session $session): array
    {
        $session->setClientCapabilities($this->clientCapabilities($params));
        $roots = $this->extractWorkspaceRoots($params);
        $session->setWorkspaceRoots($roots);
        $this->uris->rememberRoots($roots);

        if ($roots !== []) {
            $session->setProjectIndex($this->apiFacade->indexProject($roots));
        }

        return [
            'capabilities' => [
                'textDocumentSync' => [
                    'openClose' => true,
                    'change' => 2, // Incremental
                    'save' => ['includeText' => false],
                ],
                'hoverProvider' => true,
                'definitionProvider' => true,
                'referencesProvider' => true,
                'completionProvider' => [
                    'triggerCharacters' => ['/', ':', '.'],
                    'resolveProvider' => false,
                ],
                'signatureHelpProvider' => [
                    'triggerCharacters' => [' ', '('],
                ],
                'documentSymbolProvider' => true,
                'workspaceSymbolProvider' => true,
                'renameProvider' => true,
                'documentFormattingProvider' => true,
            ],
            'serverInfo' => [
                'name' => LspConfig::defaultServerName(),
                'version' => LspConfig::defaultServerVersion(),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function clientCapabilities(array $params): array
    {
        $raw = $params['capabilities'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return list<string>
     */
    private function extractWorkspaceRoots(array $params): array
    {
        $roots = [];
        $folders = $params['workspaceFolders'] ?? null;
        if (is_array($folders)) {
            foreach ($folders as $folder) {
                if (!is_array($folder)) {
                    continue;
                }

                $uri = $folder['uri'] ?? null;
                if (is_string($uri) && $uri !== '') {
                    $roots[] = $this->uris->toFilePath($uri);
                }
            }
        }

        if ($roots === []) {
            $rootUri = $params['rootUri'] ?? null;
            if (is_string($rootUri) && $rootUri !== '') {
                $roots[] = $this->uris->toFilePath($rootUri);
            }
        }

        if ($roots === []) {
            $rootPath = $params['rootPath'] ?? null;
            if (is_string($rootPath) && $rootPath !== '') {
                $roots[] = $rootPath;
            }
        }

        return $roots;
    }
}
