<?php

declare(strict_types=1);

namespace PhelTest\Integration\Watch;

use Phel;
use Phel\Build\BuildFacade;
use Phel\Compiler\Infrastructure\GlobalEnvironmentSingleton;
use Phel\Run\RunFacade;
use Phel\Watch\Application\NamespaceResolver;
use Phel\Watch\Application\NullReloadEventPublisher;
use Phel\Watch\Application\ReloadOrchestrator;
use Phel\Watch\Domain\ProjectReindexerInterface;
use Phel\Watch\Transfer\WatchEvent;
use PHPUnit\Framework\TestCase;

final class WatchRepeatEvaluationTest extends TestCase
{
    public function test_reloading_previous_file_contents_repeats_the_top_level_effect(): void
    {
        Phel::bootstrap(__DIR__);
        GlobalEnvironmentSingleton::initializeNew();
        $directory = sys_get_temp_dir() . '/phel-watch-repeat-' . bin2hex(random_bytes(6));
        mkdir($directory, 0o700);
        $source = $directory . '/watched.phel';
        $result = $directory . '/result.txt';

        try {
            $watch = new ReloadOrchestrator(
                new NamespaceResolver(),
                new RunFacade(),
                new BuildFacade(),
                $this->createStub(ProjectReindexerInterface::class),
                new NullReloadEventPublisher(),
            );
            $event = new WatchEvent($source);
            $path = json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            foreach ([1, 2, 1] as $value) {
                file_put_contents($source, "(ns watched) (php/file_put_contents {$path} \"{$value}\")");
                self::assertSame(['watched'], $watch->handleChanges([$event], [$directory]));
                self::assertSame((string) $value, file_get_contents($result));
            }
        } finally {
            if (is_file($result)) {
                unlink($result);
            }

            if (is_file($source)) {
                unlink($source);
            }

            rmdir($directory);
        }
    }
}
