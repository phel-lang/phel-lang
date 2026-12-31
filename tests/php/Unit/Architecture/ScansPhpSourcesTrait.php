<?php

declare(strict_types=1);

namespace PhelTest\Unit\Architecture;

use Phel\Phel;
use PhelTest\Support\Paths;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

use function array_filter;
use function array_unique;
use function array_values;
use function count;
use function dirname;
use function in_array;
use function ltrim;
use function sprintf;

/**
 * Shared file walking for the architecture tests, which all need "every PHP
 * file under a directory, keyed by its path relative to that directory".
 */
trait ScansPhpSourcesTrait
{
    /**
     * @param string $relativeDir directory relative to the repository root, e.g. `src/php`
     *
     * @return array<string, string> relative path => file contents
     */
    private function phpFilesIn(string $relativeDir): array
    {
        $baseDir = dirname(__DIR__, 4) . '/' . $relativeDir;
        self::assertDirectoryExists($baseDir);

        $files = [];

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir)) as $file) {
            if (!$file->isFile()) {
                continue;
            }

            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace(Paths::slashes($baseDir) . '/', '', Paths::slashes($file->getPathname()));
            $files[$relative] = (string) file_get_contents($file->getPathname());
        }

        ksort($files);

        return $files;
    }

    /**
     * The members of the composition root `Phel\Phel` that a file reaches
     * through either of its names, sorted. The public `\Phel` extends it, so
     * `use Phel;` reaches bootstrap state too; what `\Phel` adds is a front for
     * `Lang\Registry` and `Lang\TypeFactory`, and does not count.
     *
     * @return list<string>
     */
    private function compositionRootMembersUsedIn(string $contents): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($contents),
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $root = new ReflectionClass(Phel::class);
        $names = ['Phel', Phel::class];
        if (preg_match_all('/^use\s+\\\\?Phel(?:\\\\Phel)?\s+as\s+(\w+)\s*;/mi', $contents, $aliases) > 0) {
            $names = [...$names, ...$aliases[1]];
        }

        $members = [];

        for ($i = 0; $i < count($tokens) - 2; ++$i) {
            if (!in_array(ltrim($tokens[$i]->text, '\\'), $names, true)) {
                continue;
            }

            if (!$tokens[$i + 1]->is(T_DOUBLE_COLON)) {
                continue;
            }

            $member = $tokens[$i + 2]->text;
            if ($root->hasMethod($member) || $root->hasConstant($member)) {
                $members[] = $member;
            }
        }

        $members = array_values(array_unique($members));
        sort($members);

        return $members;
    }

    /**
     * Every `use …;` import under $rootNamespace, with its 1-based line number.
     *
     * @return list<array{int, string}> [line, fully qualified name]
     */
    private function importsUnder(string $contents, string $rootNamespace): array
    {
        $pattern = sprintf(
            '/^use\s+(?:function\s+|const\s+)?(%s\\\\[\w\\\\]+)/',
            preg_quote($rootNamespace, '/'),
        );

        $imports = [];

        foreach (explode("\n", $contents) as $index => $line) {
            if (preg_match($pattern, $line, $matches) === 1) {
                $imports[] = [$index + 1, $matches[1]];
            }
        }

        return $imports;
    }
}
