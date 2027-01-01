<?php

declare(strict_types=1);

namespace Phel\Build\Domain\Compile;

use Closure;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Shared\SourceMap\SourceMapSiblings;
use Phel\Shared\SourceMap\SourcePathMarker;
use RuntimeException;

use function count;
use function dirname;
use function in_array;
use function is_array;
use function strlen;

/**
 * @phpstan-import-type ColumnEdit from ArtifactSourceMap
 *
 * @internal
 */
final class ArtifactSourcePaths
{
    /**
     * How the compiler starts the `eval()` of a type that cannot stand inline.
     * An `eval()` of the program itself stays as it is: its string is in
     * double quotes.
     */
    private const string EVALUATED_TYPE = "'namespace ";

    private const string OPENING_TAG = '<?php ';

    /** @var array<string, string> */
    private array $targets;

    /** @var array<string, string> */
    private readonly array $originalSources;

    /**
     * @param array<string, string>                   $compiledFiles built file by source
     * @param (Closure(): array<string, string>)|null $loadedFiles   the same for what a `(load ...)` took so far
     */
    public function __construct(
        array $compiledFiles,
        private readonly ?Closure $loadedFiles = null,
    ) {
        $targets = [];
        $originalSources = [];
        foreach ($compiledFiles as $source => $compiled) {
            $source = SourceFilePath::normalize($source);
            $compiled = SourceFilePath::normalize($compiled);
            $copy = SourceMapSiblings::sourceFile($compiled);
            $targets[$source] = $copy;
            $originalSources[$copy] = $source;
        }

        $this->targets = $targets;
        $this->originalSources = $originalSources;
    }

    /**
     * @return array<string, string>
     */
    public function originalSources(): array
    {
        return $this->originalSources;
    }

    public function rewrite(string $phpCode, string $compiledFile): string
    {
        return $this->edit($phpCode, $compiledFile)['code'];
    }

    /**
     * @return array{code: string, map: string}
     */
    public function rewriteWithMap(string $phpCode, string $compiledFile, string $sourceMap): array
    {
        $edited = $this->edit($phpCode, $compiledFile);

        return ['code' => $edited['code'], 'map' => ArtifactSourceMap::rewrite($sourceMap, $edited['edits'])];
    }

    /**
     * @return array{code: string, edits: array<int, list<ColumnEdit>>} the edits by line, as the source map counts them
     */
    private function edit(string $phpCode, string $compiledFile): array
    {
        $tokens = token_get_all($phpCode);
        $replacements = [];
        $declarations = [];
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_EVAL) {
                $valueIndex = $this->nextToken($tokens, $this->nextToken($tokens, $index + 1) + 1);
                $code = $this->stringValue($tokens[$valueIndex] ?? null);
                if ($code !== null && str_starts_with($tokens[$valueIndex][1] ?? '', self::EVALUATED_TYPE)) {
                    $declaration = $this->edit(self::OPENING_TAG . $code, $compiledFile);
                    if ($declaration['edits'] !== []) {
                        $declarations[$valueIndex] = $declaration;
                    }
                }

                continue;
            }

            if ($token[0] === T_COMMENT && ($marker = SourcePathMarker::decode($token[1])) !== null) {
                $valueIndex = $this->nextToken($tokens, $index + 1);
                if ($this->stringValue($tokens[$valueIndex] ?? null) !== null) {
                    $expression = $this->expression($marker['file'], $compiledFile, !$marker['directory']);
                    if ($expression === null) {
                        throw new RuntimeException('Cannot relocate source path ' . $marker['file']);
                    }

                    $replacements[$index] = '';
                    $replacements[$valueIndex] = $marker['directory'] ? 'dirname(' . $expression . ')' : $expression;
                }

                continue;
            }

            if ($token[1] === '\\Phel') {
                $colon = $this->nextToken($tokens, $index + 1);
                $method = $this->nextToken($tokens, $colon + 1);
                $opening = $this->nextToken($tokens, $method + 1);
                if (($tokens[$colon][0] ?? null) !== T_DOUBLE_COLON || ($tokens[$opening] ?? null) !== '(') {
                    continue;
                }

                $arguments = $this->arguments($tokens, $opening);
                if (($tokens[$method][1] ?? null) === 'location' && isset($arguments[0])) {
                    $this->replacePath($tokens, $arguments[0], $compiledFile, $replacements);
                } elseif (($tokens[$method][1] ?? null) === 'addDefinition'
                    && isset($arguments[0], $arguments[1], $arguments[2])
                    && $this->stringValue($tokens[$arguments[0]] ?? null) === 'phel.core'
                    && $this->stringValue($tokens[$arguments[1]] ?? null) === '*file*'
                ) {
                    $this->replacePath($tokens, $arguments[2], $compiledFile, $replacements);
                }
            }
        }

        $result = '';
        $edits = [];
        $line = 1;
        $column = 0;
        foreach ($tokens as $index => $token) {
            $text = is_array($token) ? $token[1] : $token;
            if (isset($replacements[$index])) {
                $edits[$line][] = ['column' => $column, 'length' => strlen($text), 'replacementLength' => strlen($replacements[$index])];
            }

            if (isset($declarations[$index])) {
                // The compiler writes the body first and puts the `if`, the
                // `eval()` and the `namespace` around it, so its source map has
                // the second line of the declaration in the place of the `if`.
                foreach ($declarations[$index]['edits'] as $innerLine => $innerEdits) {
                    $edits[$line + $innerLine - 3] = $innerEdits;
                }

                $result .= var_export(substr($declarations[$index]['code'], strlen(self::OPENING_TAG)), true);
            } else {
                $result .= $replacements[$index] ?? $text;
            }

            $newLines = substr_count($text, "\n");
            if ($newLines > 0) {
                $line += $newLines;
                $column = strlen($text) - (int) strrpos($text, "\n") - 1;
            } else {
                $column += strlen($text);
            }
        }

        return ['code' => $result, 'edits' => $edits];
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     * @param array<int, string>                   $replacements
     */
    private function replacePath(array $tokens, int $index, string $compiledFile, array &$replacements): void
    {
        $file = $this->stringValue($tokens[$index] ?? null);
        if ($file === null) {
            return;
        }

        $next = $this->nextToken($tokens, $index + 1);
        if (($tokens[$next] ?? null) !== ',' && ($tokens[$next] ?? null) !== ')') {
            return;
        }

        $expression = $this->expression($file, $compiledFile);
        if ($expression !== null) {
            $replacements[$index] = $expression;
        }
    }

    private function copyOf(string $source): ?string
    {
        if (!isset($this->targets[$source]) && $this->loadedFiles instanceof Closure) {
            foreach (($this->loadedFiles)() as $loaded => $compiled) {
                $this->targets[SourceFilePath::normalize($loaded)] ??= SourceMapSiblings::sourceFile(SourceFilePath::normalize($compiled));
            }
        }

        return $this->targets[$source] ?? null;
    }

    private function expression(string $source, string $compiledFile, bool $realFile = false): ?string
    {
        $target = $this->copyOf(SourceFilePath::normalize($source));
        if ($target === null) {
            return null;
        }

        $base = explode('/', str_replace('\\', '/', dirname(SourceFilePath::normalize($compiledFile))));
        $destination = explode('/', str_replace('\\', '/', $target));
        while ($base !== [] && $destination !== [] && $base[0] === $destination[0]) {
            array_shift($base);
            array_shift($destination);
        }

        $relative = str_repeat('../', count($base)) . implode('/', $destination);

        $literal = str_replace(["\r", "\n"], ["' . \"\\r\" . '", "' . \"\\n\" . '"], var_export('/' . $relative, true));

        return '\\' . ArtifactSourcePath::class . '::resolve(__DIR__ . ' . $literal
            . ($realFile ? ', true' : '') . ')';
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     *
     * @return list<int>
     */
    private function arguments(array $tokens, int $opening): array
    {
        $arguments = [$this->nextToken($tokens, $opening + 1)];
        $depth = 0;
        for ($index = $opening; isset($tokens[$index]); ++$index) {
            $token = $tokens[$index];
            if (in_array($token, ['(', '[', '{'], true)) {
                ++$depth;
            } elseif (in_array($token, [')', ']', '}'], true)) {
                --$depth;
                if ($depth === 0) {
                    break;
                }
            } elseif ($token === ',' && $depth === 1) {
                $arguments[] = $this->nextToken($tokens, $index + 1);
            }
        }

        return $arguments;
    }

    /**
     * @param list<array{int, string, int}|string> $tokens
     */
    private function nextToken(array $tokens, int $index): int
    {
        while (isset($tokens[$index]) && is_array($tokens[$index]) && $tokens[$index][0] === T_WHITESPACE) {
            ++$index;
        }

        return $index;
    }

    /**
     * @param array{int, string, int}|string|null $token
     */
    private function stringValue(array|string|null $token): ?string
    {
        if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            return null;
        }

        $value = substr($token[1], 1, -1);

        return $token[1][0] === '"' ? stripcslashes($value) : strtr($value, ['\\\\' => '\\', "\\'" => "'"]);
    }
}
