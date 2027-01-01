<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel;
use Phel\Build\Domain\Cache\SourceFilePath;
use Phel\Build\Domain\Compile\ArtifactSourcePath;
use Phel\Build\Domain\Compile\ArtifactSourcePaths;
use Phel\Shared\SourceMap\SourcePathMarker;
use PHPUnit\Framework\TestCase;

final class ArtifactSourcePathsTest extends TestCase
{
    public function test_relocation_preserves_identical_user_strings_and_maps_foreign_locations(): void
    {
        $paths = new ArtifactSourcePaths([
            '/build/src/main.phel' => '/deploy/out/app/main.php',
            '/build/vendor/library.phel' => '/deploy/out/vendor/library.php',
        ]);
        $code = <<<'PHP'
            <?php
            $user = "/build/src/main.phel";
            \Phel::location("/build/src/main.phel", 4, 2);
            \Phel::location("/build/vendor/library.phel", 7, 1);
            \Phel::addDefinition("phel.core", "*file*", "/build/src/main.phel");
            PHP;

        $rewritten = $paths->rewrite($code, '/deploy/out/app/main.php');

        self::assertStringContainsString('$user = "/build/src/main.phel";', $rewritten);
        self::assertSame(1, substr_count($rewritten, '/build/src/main.phel'));
        self::assertStringNotContainsString('/build/vendor/library.phel', $rewritten);
        self::assertStringContainsString("__DIR__ . '/main.phel'", $rewritten);
        self::assertStringContainsString("__DIR__ . '/../vendor/library.phel'", $rewritten);
        self::assertSame(substr_count($code, "\n"), substr_count($rewritten, "\n"));
        self::assertSame($rewritten, $paths->rewrite($rewritten, '/deploy/out/app/main.php'));
    }

    public function test_magic_path_markers_do_not_rewrite_ordinary_values(): void
    {
        $paths = new ArtifactSourcePaths(['/build/src/main.phel' => '/deploy/out/app/main.php']);
        $marker = SourcePathMarker::encode('/build/src/main.phel', true);
        $code = '<?php $user = "/build/src"; $magic = ' . $marker . '"/build/src";';

        $rewritten = $paths->rewrite($code, '/deploy/out/app/main.php');

        self::assertStringContainsString('$user = "/build/src";', $rewritten);
        self::assertSame(1, substr_count($rewritten, '/build/src'));
        self::assertStringContainsString('dirname(\\' . ArtifactSourcePath::class . '::resolve(', $rewritten);
        self::assertStringNotContainsString('phel-source-directory', $rewritten);
    }

    public function test_paths_in_the_evaluated_declaration_of_a_type_are_rewritten(): void
    {
        $paths = new ArtifactSourcePaths(['/build/src/main.phel' => '/deploy/out/app/main.php']);
        $inner = "namespace app;\nfinal class inner {\n  public const A = 'it\\'s';\n  function m() { return " . SourcePathMarker::encode('/build/src/main.phel', true) . '"/build/src"; }' . "\n}";
        $outer = "namespace app;\nfinal class outer {\n  function m() { eval(" . var_export($inner, true) . '); }' . "\n}";
        $code = "<?php\neval(" . var_export($outer, true) . ");\n\$after = 1;";

        $rewritten = $paths->rewrite($code, '/deploy/out/app/main.php');

        self::assertStringNotContainsString('/build/src', $rewritten);
        self::assertStringNotContainsString('phel-source-directory', $rewritten);
        self::assertSame(substr_count($code, "\n"), substr_count($rewritten, "\n"));
        self::assertSame($rewritten, $paths->rewrite($rewritten, '/deploy/out/app/main.php'));
        token_get_all($rewritten, TOKEN_PARSE);
    }

    public function test_code_that_a_program_evaluates_itself_stays_as_it_is(): void
    {
        $paths = new ArtifactSourcePaths(['/build/src/main.phel' => '/deploy/out/app/main.php']);
        $codes = [
            '<?php eval(\'\\' . Phel::class . '::location("/build/src/main.phel", 1, 2);\');',
            '<?php eval("namespace Foo;\n\Phel::location(\'/build/src/main.phel\', 1, 2);\nconst RED = \'\e[31m\';");',
        ];

        foreach ($codes as $code) {
            self::assertSame($code, $paths->rewrite($code, '/deploy/out/app/main.php'));
        }
    }

    public function test_build_context_uses_original_paths_then_restores_deployed_paths(): void
    {
        $paths = new ArtifactSourcePaths(['/build/src/main.phel' => '/deploy/out/app/main.php']);
        $previous = ArtifactSourcePath::setOriginalSources($paths->originalSources());
        try {
            self::assertSame(SourceFilePath::normalize('/build/src/main.phel'), ArtifactSourcePath::resolve('/deploy/out/app/main.phel'));
        } finally {
            ArtifactSourcePath::setOriginalSources($previous);
        }

        self::assertStringEndsWith('/deploy/out/app/main.phel', str_replace('\\', '/', ArtifactSourcePath::resolve('/deploy/out/app/main.phel')));
    }

    /**
     * They are not known before the file with the `ns` form runs.
     */
    public function test_a_file_that_was_loaded_later_has_its_place_too(): void
    {
        $loaded = [];
        $paths = new ArtifactSourcePaths(
            ['/build/src/main.phel' => '/deploy/out/app/main.php'],
            static function () use (&$loaded): array {
                return $loaded;
            },
        );
        $code = '<?php \\' . Phel::class . "::location('/build/src/main/part.phel', 1, 2);";
        self::assertSame($code, $paths->rewrite($code, '/deploy/out/app/main.php'));

        $loaded = ['/build/src/main/part.phel' => '/deploy/out/app/main/part.php'];

        self::assertStringContainsString("resolve(__DIR__ . '/main/part.phel')", $paths->rewrite($code, '/deploy/out/app/main.php'));
    }
}
