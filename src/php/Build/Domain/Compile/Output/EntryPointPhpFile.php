<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile\Output;

use Phar;
use Phel\Build\Domain\IO\FileContentsIoInterface;
use Phel\Config\PhelBuildConfig;
use Phel\Shared\VersionResolver;
use RuntimeException;

use function array_splice;
use function count;
use function dirname;
use function sprintf;

/**
 * @internal
 */
final readonly class EntryPointPhpFile implements EntryPointPhpFileInterface
{
    public function __construct(
        private PhelBuildConfig $phelBuildConfig,
        private NamespacePathTransformer $namespacePathTransformer,
        private string $appRootDir,
        private string $vendorDir,
        private FileContentsIoInterface $fileIo,
    ) {}

    public function createFile(): void
    {
        $filepath = $this->buildMainPhpPath();
        $archive = Phar::running(false);
        $runtime = $archive === '' ? null : $this->copyRuntime($archive, dirname($filepath));
        $content = $this->buildMainPhpContent($runtime);

        $this->fileIo->putContents($filepath, $content);
    }

    private function buildMainPhpPath(): string
    {
        return sprintf(
            '%s/%s',
            $this->appRootDir,
            $this->phelBuildConfig->getMainPhpPath(),
        );
    }

    private function copyRuntime(string $archive, string $directory): string
    {
        $hash = hash_file('sha256', $archive);
        if ($hash === false) {
            throw new RuntimeException('Cannot read the Phel runtime.');
        }

        $name = 'phel-runtime-' . $hash . '.phar';
        $path = $directory . '/' . $name;
        if (is_file($path) && hash_file('sha256', $path) === $hash) {
            return $name;
        }

        $temp = tempnam($directory, 'phel-runtime-');
        if ($temp === false) {
            throw new RuntimeException('Cannot create a runtime file in ' . $directory);
        }

        try {
            if (!copy($archive, $temp)
                || hash_file('sha256', $temp) !== $hash
                || !chmod($temp, 0o666 & ~umask())
                || !rename($temp, $path)) {
                throw new RuntimeException('Cannot install the Phel runtime at ' . $path);
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }

        return $name;
    }

    private function buildMainPhpContent(?string $runtime): string
    {
        $projectRoot = $this->projectRootExpression();
        $vendor = $this->vendorDir === '' ? 'vendor' : rtrim($this->vendorDir, '/\\');
        $autoload = $runtime === null
            ? sprintf('require_once %s . %s;', $projectRoot, var_export('/' . $vendor . '/autoload.php', true))
            : str_replace('{{RUNTIME}}', $runtime, <<<'PHP'
$runtime = __DIR__ . '/{{RUNTIME}}';
if (!is_file($runtime)) {
    throw new RuntimeException('Missing ' . $runtime . '. Deploy the whole output directory or run phel build again.');
}
require_once 'phar://' . $runtime . '/vendor/autoload.php';
PHP);
        $template = <<<'TXT'
<?php declare(strict_types=1);

{{AUTOLOAD}}

\Phel::assertBuiltWith('{{BUILD_VERSION}}');

// Core fns such as read-string, eval and promise reach Phel's facades
\Phel::bootstrap({{PROJECT_ROOT}});

// Normalize argv: program is $argv[0], user args are the rest
\Phel::setupRuntimeArgs($argv[0] ?? __FILE__, array_slice($argv ?? [], 1));

$compiledFile = __DIR__ . "/{{OUTPUT_MAIN_PHEL_PATH}}.php";

require_once $compiledFile;
TXT;
        return strtr($template, [
            '{{OUTPUT_MAIN_PHEL_PATH}}' => $this->outputMainPhelPath(),
            '{{BUILD_VERSION}}' => VersionResolver::current(),
            '{{AUTOLOAD}}' => $autoload,
            '{{PROJECT_ROOT}}' => $projectRoot,
        ]);
    }

    private function projectRootExpression(): string
    {
        $root = realpath($this->appRootDir);
        $directory = realpath(dirname($this->buildMainPhpPath()));
        if ($root === false || $directory === false) {
            throw new RuntimeException('Cannot resolve the build directory.');
        }

        $project = explode(DIRECTORY_SEPARATOR, $root);
        $entry = explode(DIRECTORY_SEPARATOR, $directory);
        if (DIRECTORY_SEPARATOR === '\\') {
            $volume = str_starts_with($root, '\\\\') ? 4 : 1;
            $projectVolume = implode('/', array_splice($project, 0, $volume));
            $entryVolume = implode('/', array_splice($entry, 0, $volume));
            if (strcasecmp($projectVolume, $entryVolume) !== 0) {
                throw new RuntimeException('Build the PHAR entry point on the same drive or share as the project.');
            }
        }

        while ($project !== [] && $entry !== [] && $project[0] === $entry[0]) {
            array_shift($project);
            array_shift($entry);
        }

        $base = $entry === [] ? '__DIR__' : sprintf('dirname(__DIR__, %d)', count($entry));
        return $project === [] ? $base : $base . ' . ' . var_export('/' . implode('/', $project), true);
    }

    private function outputMainPhelPath(): string
    {
        return $this->namespacePathTransformer->transform(
            $this->phelBuildConfig->getMainPhelNamespace(),
        );
    }
}
