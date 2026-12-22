<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Compile;

use Phel\Build\Domain\Compile\ArtifactWriter;
use Phel\Build\Domain\Compile\CompiledSecondaryStore;
use Phel\Build\Domain\Compile\CompiledTargetPathResolver;
use Phel\Build\Domain\Compile\SecondaryFileHarvester;
use Phel\Build\Infrastructure\IO\SystemFileIo;
use Phel\Shared\Facade\CompilerFacadeInterface;
use Phel\Shared\NamespaceInformation;
use PhelTest\Support\RemoveDirTrait;
use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

final class SecondaryFileHarvesterTest extends TestCase
{
    use RemoveDirTrait;

    private string $tempDir;

    private string $sourceFile;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phel-harvester-' . uniqid();
        $this->sourceFile = $this->tempDir . '/src/phel/core/meta.phel';
        mkdir(dirname($this->sourceFile), 0755, true);
        file_put_contents($this->sourceFile, '(in-ns phel\\core\\meta)');
    }

    protected function tearDown(): void
    {
        $this->removeDirNowAndAtShutdown($this->tempDir);
    }

    public function test_it_writes_what_the_build_ran(): void
    {
        $store = new CompiledSecondaryStore();
        $store->open();
        $store->put(dirname($this->sourceFile) . '/../core//meta.phel', "<?php\n\$compiledSecondary = true;");

        self::assertStringContainsString('$compiledSecondary = true;', (string) file_get_contents($this->harvest($store)));
    }

    public function test_it_keeps_nothing_outside_a_build(): void
    {
        $store = new CompiledSecondaryStore();
        $store->put($this->sourceFile, '<?php // a program ran it');
        self::assertNull($store->get($this->sourceFile));

        $store->open();
        $store->put($this->sourceFile, '<?php // a build ran it');
        $store->close();
        self::assertNull($store->get($this->sourceFile));
    }

    public function test_it_writes_nothing_for_a_part_that_did_not_run(): void
    {
        self::assertFileDoesNotExist($this->harvest(new CompiledSecondaryStore()));
    }

    private function harvest(CompiledSecondaryStore $store): string
    {
        $harvester = new SecondaryFileHarvester(
            new CompiledTargetPathResolver($this->createStub(CompilerFacadeInterface::class)),
            new SystemFileIo(),
            $store,
            new ArtifactWriter(new SystemFileIo()),
        );
        $harvester->harvest(
            new NamespaceInformation($this->sourceFile, 'phel\\core\\meta', [], isPrimaryDefinition: false),
            $this->tempDir . '/out',
            [$this->tempDir . '/src'],
        );

        return $this->tempDir . '/out/phel/core/meta.php';
    }
}
