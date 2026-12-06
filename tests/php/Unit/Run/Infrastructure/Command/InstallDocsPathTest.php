<?php

declare(strict_types=1);

namespace PhelTest\Unit\Run\Infrastructure\Command;

use Phel\Run\Infrastructure\Command\InstallDocsPath;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class InstallDocsPathTest extends TestCase
{
    private const string TEXT = 'The full table is in docs/migration/deprecated-surface.md.';

    public function test_a_checkout_keeps_the_path(): void
    {
        self::assertSame(self::TEXT, InstallDocsPath::rewrite(self::TEXT, '/app', '/app'));
    }

    public function test_a_vendor_install_names_the_path_from_the_project(): void
    {
        self::assertSame(
            'The full table is in vendor/phel-lang/phel-lang/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, '/app', '/app/vendor/phel-lang/phel-lang'),
        );
    }

    public function test_an_install_outside_the_project_is_named_absolutely(): void
    {
        self::assertSame(
            'The full table is in /opt/phel/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, '/app', '/opt/phel'),
        );
    }

    public function test_a_windows_vendor_install_names_the_path_from_the_project(): void
    {
        self::assertSame(
            'The full table is in vendor/phel-lang/phel-lang/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, 'C:\\app', 'C:\\app\\vendor\\phel-lang\\phel-lang', new PathContainment(windows: true)),
        );
    }

    public function test_a_windows_install_in_a_sibling_directory_is_named_absolutely(): void
    {
        self::assertSame(
            'The full table is in C:\\app-other/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, 'C:\\app', 'C:\\app-other', new PathContainment(windows: true)),
        );
    }

    public function test_a_windows_install_path_with_a_digit_after_a_backslash_is_kept_as_written(): void
    {
        self::assertSame(
            'The full table is in C:\\Users\\me\\2026\\app/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, 'C:\\work', 'C:\\Users\\me\\2026\\app', new PathContainment(windows: true)),
        );
    }

    public function test_an_install_path_with_a_dollar_and_a_digit_is_kept_as_written(): void
    {
        self::assertSame(
            'The full table is in /opt/$1/phel/docs/migration/deprecated-surface.md.',
            InstallDocsPath::rewrite(self::TEXT, '/app', '/opt/$1/phel'),
        );
    }

    public function test_the_phar_keeps_the_path(): void
    {
        self::assertSame(self::TEXT, InstallDocsPath::rewrite(self::TEXT, '/app', 'phar:///usr/bin/phel.phar'));
    }

    public function test_only_a_path_that_starts_with_docs_is_rewritten(): void
    {
        self::assertSame(
            'See my-docs/x and https://example.org/docs/y.',
            InstallDocsPath::rewrite('See my-docs/x and https://example.org/docs/y.', '/app', '/opt/phel'),
        );
    }
}
