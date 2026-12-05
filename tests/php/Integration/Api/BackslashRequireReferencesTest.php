<?php

declare(strict_types=1);

namespace PhelTest\Integration\Api;

use Phel;
use Phel\Api\ApiFacade;
use Phel\Shared\Api\Location;
use PHPUnit\Framework\TestCase;

use function array_map;
use function bin2hex;
use function file_put_contents;
use function mkdir;
use function random_bytes;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

final class BackslashRequireReferencesTest extends TestCase
{
    public function test_a_require_in_backslash_spelling_counts_as_a_reference_in_either_spelling(): void
    {
        Phel::bootstrap(__DIR__);
        $dir = sys_get_temp_dir() . '/phel-backslash-refs-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/user_repository.phel', "(ns app.user-repository)\n\n(defn find-user [id]\n  id)\n");
        file_put_contents($dir . '/main.phel', "(ns app.main\n  (:require app\\user-repository :as repo))\n\n(defn load [id]\n  (repo/find-user id))\n");

        try {
            $api = new ApiFacade();
            $index = $api->indexProject([$dir]);
            $main = realpath($dir) . '/main.phel';
            $uses = static fn(array $locations): array => array_map(
                static fn(Location $location): string => $location->uri . ':' . $location->line,
                $locations,
            );

            self::assertContains($main . ':5', $uses($api->findReferences($index, 'app.user-repository', 'find-user')));
            self::assertContains($main . ':5', $uses($api->findReferences($index, 'app\\user-repository', 'find-user')));
        } finally {
            unlink($dir . '/user_repository.phel');
            unlink($dir . '/main.phel');
            rmdir($dir);
        }
    }
}
