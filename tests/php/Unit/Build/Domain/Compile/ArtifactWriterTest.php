<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel;
use Phel\Build\Domain\Compile\Artifact;
use Phel\Build\Domain\Compile\ArtifactSourcePaths;
use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Compile\CompiledCode;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function clearstatcache;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function mkdir;
use function random_bytes;
use function realpath;
use function sprintf;
use function sys_get_temp_dir;
use function touch;

final class ArtifactWriterTest extends TestCase
{
    use RemoveDirTrait;

    private const string NOTE_THAT_IT_RAN = '$GLOBALS["phel_artifact_ran"][] = __DIR__;';

    private string $directory;

    protected function setUp(): void
    {
        // As `__DIR__` names it: on macOS the path goes through a link.
        $this->directory = realpath(sys_get_temp_dir()) . '/phel-artifact-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/app', 0o755, true);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['phel_artifact_ran']);
        $this->removeDir($this->directory);
    }

    public function test_a_file_comes_with_its_source_and_its_source_map(): void
    {
        $writer = new ArtifactWriter(new SystemFileIo());
        $writer->write(new Artifact($this->directory . '/app/main.php', '(ns app.main)', true), new CompiledCode('$x = 1;', 'AAAA'));

        self::assertStringEndsWith("\n\$x = 1;", $this->content('app/main.php'));
        self::assertSame('(ns app.main)', $this->content('app/main.phel'));
        self::assertSame('AAAA', $this->content('app/main.php.map'));

        $writer->write(new Artifact($this->directory . '/app/main.php', '(ns app.main)', false), new CompiledCode('$x = 1;', 'AAAA'));
        self::assertFileDoesNotExist($this->directory . '/app/main.php.map');
    }

    public function test_a_file_with_the_same_content_is_left_alone(): void
    {
        $writer = new ArtifactWriter(new SystemFileIo());
        $target = $this->directory . '/app/main.php';
        $writer->write(new Artifact($target, '(ns app.main)', false), new CompiledCode('$x = 1;', ''));
        touch($target, 1);

        $writer->write(new Artifact($target, '(ns app.main)', false), new CompiledCode('$x = 1;', ''));
        clearstatcache();
        self::assertSame(1, filemtime($target));

        $writer->write(new Artifact($target, '(ns app.main)', false), new CompiledCode('$x = 2;', ''));
        clearstatcache();
        self::assertNotSame(1, filemtime($target));
    }

    public function test_what_only_an_earlier_build_wrote_is_removed(): void
    {
        $this->build('app/main.php', 'app/old.php', 'app/edited.php');
        file_put_contents($this->directory . '/app/edited.php', '<?php // somebody put a file of their own there');
        file_put_contents($this->directory . '/app/theirs.php', '<?php');

        $this->build('app/main.php');

        self::assertFileExists($this->directory . '/app/main.php');
        self::assertFileDoesNotExist($this->directory . '/app/old.php');
        self::assertFileDoesNotExist($this->directory . '/app/old.phel');
        self::assertFileDoesNotExist($this->directory . '/app/old.php.map');
        self::assertFileExists($this->directory . '/app/edited.php');
        self::assertFileExists($this->directory . '/app/theirs.php');
    }

    public function test_the_marker_files_of_older_versions_are_removed(): void
    {
        file_put_contents($this->directory . '/.phel-optimization-level', '2');

        $this->build('app/main.php');

        self::assertFileDoesNotExist($this->directory . '/.phel-optimization-level');
    }

    /**
     * The files after it come with a `require_once` for it.
     */
    public function test_a_file_that_was_just_compiled_does_not_run_again(): void
    {
        $target = $this->directory . '/app/main.php';

        new ArtifactWriter(new SystemFileIo())->writeAndLoad(new Artifact($target, '(ns app.main)', false), new CompiledCode(self::NOTE_THAT_IT_RAN, ''), isLoaded: true);
        require_once $target;

        self::assertArrayNotHasKey('phel_artifact_ran', $GLOBALS);
        self::assertStringContainsString('phel_artifact_ran', $this->content('app/main.php'));
    }

    public function test_a_file_from_the_cache_runs_once(): void
    {
        $target = $this->directory . '/app/main.php';

        new ArtifactWriter(new SystemFileIo())->writeAndLoad(new Artifact($target, '(ns app.main)', false), new CompiledCode(self::NOTE_THAT_IT_RAN, ''), isLoaded: false);
        require_once $target;

        self::assertSame([$this->directory . '/app'], $GLOBALS['phel_artifact_ran']);
    }

    /**
     * What is compiled after it reads in the meta what is a macro.
     */
    public function test_a_stripped_file_runs_with_its_meta(): void
    {
        $target = $this->directory . '/app/main.php';
        $code = sprintf(
            '%1$s::addDefinition("artifact.writer", "stripped", 1, static fn() => %1$s::locationMeta(%1$s::map(), %1$s::map(), %1$s::keyword("macro"), true));',
            '\\' . Phel::class,
        );
        $writer = new ArtifactWriter(new SystemFileIo(), stripSymbolMeta: true);

        $writer->writeAndLoad(new Artifact($target, '(ns app.main)', true), new CompiledCode($code, 'AAAA'), isLoaded: false);

        self::assertTrue(Phel::getDefinitionMetaData('artifact.writer', 'stripped')?->find(Phel::keyword('macro')));
        self::assertStringNotContainsString('locationMeta', $this->content('app/main.php'));
        self::assertFileDoesNotExist($target . '.map');
    }

    public function test_a_file_that_ran_and_has_the_same_content_keeps_its_time(): void
    {
        $target = $this->directory . '/app/main.php';
        $writer = new ArtifactWriter(new SystemFileIo());
        $writer->write(new Artifact($target, '(ns app.main)', false), new CompiledCode(self::NOTE_THAT_IT_RAN, ''));
        touch($target, 1);
        clearstatcache();

        $writer->writeAndLoad(new Artifact($target, '(ns app.main)', false), new CompiledCode(self::NOTE_THAT_IT_RAN, ''), isLoaded: true);

        clearstatcache();
        self::assertSame(1, filemtime($target));
    }

    private function build(string ...$files): void
    {
        $writer = new ArtifactWriter(new SystemFileIo());
        $writer->start(new ArtifactSourcePaths([]));
        foreach ($files as $file) {
            $writer->write(new Artifact($this->directory . '/' . $file, '(ns x)', true), new CompiledCode('$x = 1;', 'AAAA'));
        }

        $writer->removeWhatTheLastBuildLeft($this->directory);
        $writer->finish();
    }

    private function content(string $file): string
    {
        return (string) file_get_contents($this->directory . '/' . $file);
    }
}
