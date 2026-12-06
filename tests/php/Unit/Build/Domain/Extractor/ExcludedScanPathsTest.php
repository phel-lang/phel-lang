<?php

declare(strict_types=1);

namespace PhelTest\Unit\Build\Domain\Extractor;

use Phel\Build\Domain\Extractor\ExcludedScanPaths;
use PhelTest\Support\Paths;
use PHPUnit\Framework\TestCase;

final class ExcludedScanPathsTest extends TestCase
{
    public function test_none_excludes_nothing(): void
    {
        $paths = ExcludedScanPaths::none();

        self::assertFalse($paths->contains(Paths::native('/repo/src/foo.phel'), Paths::native('/repo/src')));
    }

    public function test_dest_dir_basename_is_pruned_relative_to_scan_root(): void
    {
        $paths = new ExcludedScanPaths(destDirBasename: 'out');

        self::assertTrue($paths->contains(Paths::native('/repo/out/phel/core.phel'), Paths::native('/repo')));
        self::assertFalse($paths->contains(Paths::native('/repo/src/phel/core.phel'), Paths::native('/repo')));
    }

    public function test_dest_dir_basename_does_not_match_sibling_scan_root(): void
    {
        $paths = new ExcludedScanPaths(destDirBasename: 'out');

        self::assertFalse($paths->contains(Paths::native('/other/out/phel/core.phel'), Paths::native('/repo')));
    }

    public function test_a_custom_vendor_dir_is_pruned_below_the_scan_root_only(): void
    {
        $paths = new ExcludedScanPaths(vendorDirBasename: 'deps');

        self::assertTrue($paths->shouldPruneDirectory('deps', Paths::native('/project/deps'), Paths::native('/project')));
        self::assertFalse($paths->contains(Paths::native('/project/deps/acme/lib/src/lib.phel'), Paths::native('/project/deps/acme/lib/src')));
    }

    public function test_absolute_excluded_directory_is_matched_regardless_of_scan_root(): void
    {
        $dir = sys_get_temp_dir() . '/phel-excluded-' . uniqid();
        mkdir($dir, 0777, true);
        $real = realpath($dir);

        try {
            $paths = new ExcludedScanPaths(excludedDirectories: [$dir]);

            self::assertTrue($paths->contains(Paths::native($real . '/nested.phel'), Paths::native('/any/scan/root')));
            self::assertFalse($paths->contains(Paths::native('/elsewhere/file.phel'), Paths::native('/any/scan/root')));
        } finally {
            rmdir($dir);
        }
    }

    public function test_empty_excluded_directory_strings_are_skipped(): void
    {
        $paths = new ExcludedScanPaths(excludedDirectories: ['']);

        self::assertFalse($paths->contains(Paths::native('/anything.phel'), Paths::native('/scan')));
    }

    public function test_worktrees_subtree_is_always_pruned(): void
    {
        $paths = ExcludedScanPaths::none();

        self::assertTrue($paths->contains(
            Paths::native('/repo/.claude/worktrees/agent-xyz/src/phel/http-client.phel'),
            Paths::native('/repo/src/phel'),
        ));
        self::assertTrue($paths->contains(
            Paths::native('/repo/.codex/worktrees/run-1/src/phel/http-client.phel'),
            Paths::native('/repo/src/phel'),
        ));
        self::assertFalse($paths->contains(
            Paths::native('/repo/src/phel/http-client.phel'),
            Paths::native('/repo/src/phel'),
        ));
    }

    public function test_bundled_agent_examples_subtree_is_pruned_when_outside_scan_root(): void
    {
        $paths = ExcludedScanPaths::none();

        self::assertTrue($paths->contains(
            Paths::native('/repo/resources/agents/examples/todo-app/tests/phel/handlers_test.phel'),
            Paths::native('/repo/tests/phel'),
        ));
        self::assertTrue($paths->contains(
            Paths::native('/repo/.agents/skills/repo-helper/scripts/probe.phel'),
            Paths::native('/repo/src/phel'),
        ));
        self::assertFalse($paths->contains(
            Paths::native('/repo/tests/phel/core/handlers_test.phel'),
            Paths::native('/repo/tests/phel'),
        ));
    }

    public function test_bundled_agent_examples_not_pruned_when_scan_root_already_inside_it(): void
    {
        $paths = ExcludedScanPaths::none();

        self::assertFalse($paths->contains(
            Paths::native('/repo/resources/agents/examples/todo-app/src/phel/store.phel'),
            Paths::native('/repo/resources/agents/examples/todo-app/src/phel'),
        ));
    }

    public function test_unresolvable_excluded_directory_still_prunes_by_literal_prefix(): void
    {
        // Configured output dirs may not exist yet (e.g. before first build);
        // the literal path is still used as a prefix so the subtree is pruned
        // once it materialises.
        $paths = new ExcludedScanPaths(excludedDirectories: [Paths::native('/not/yet/built')]);

        self::assertTrue($paths->contains(Paths::native('/not/yet/built/phel/core.phel'), Paths::native('/scan')));
    }

    public function test_phel_own_php_sources_are_pruned_at_descent(): void
    {
        $phelSrc = (string) realpath(__DIR__ . '/../../../../../../src');

        self::assertTrue(ExcludedScanPaths::none()->shouldPruneDirectory('php', Paths::native($phelSrc . '/php'), $phelSrc));
    }

    public function test_a_user_php_directory_is_not_pruned(): void
    {
        self::assertFalse(ExcludedScanPaths::none()->shouldPruneDirectory('php', Paths::native('/repo/src/php'), Paths::native('/repo/src')));
    }

    public function test_is_always_excluded_matches_worktree_paths(): void
    {
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(
            Paths::native('/repo/.claude/worktrees/agent-xyz/src/phel/http-client.phel'),
        ));
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(
            Paths::native('/repo/worktrees/foo/src/phel/util.phel'),
        ));
    }

    public function test_is_always_excluded_matches_vendor_and_dot_dirs(): void
    {
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/vendor/phel/core.phel')));
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/.git/objects/foo')));
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/node_modules/x/y.phel')));
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/.agents/x/y.phel')));
        self::assertTrue(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/resources/agents/todo/src/phel/x.phel')));
    }

    public function test_is_always_excluded_returns_false_for_normal_paths(): void
    {
        self::assertFalse(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/src/phel/core.phel')));
        self::assertFalse(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/tests/phel/foo.phel')));
        self::assertFalse(ExcludedScanPaths::isAlwaysExcluded(Paths::native('/repo/resources/repl/startup.phel')));
    }
}
