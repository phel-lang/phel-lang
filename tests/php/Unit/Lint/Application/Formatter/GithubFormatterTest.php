<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Formatter;

use Phel\Lint\Application\Formatter\GithubFormatter;
use Phel\Lint\Transfer\LintResult;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\PathContainment;
use PHPUnit\Framework\TestCase;

final class GithubFormatterTest extends TestCase
{
    public function test_it_emits_github_annotation_command_per_diagnostic(): void
    {
        $formatter = new GithubFormatter();
        $result = new LintResult([
            new Diagnostic('phel/a', Diagnostic::SEVERITY_ERROR, 'boom', '/f.phel', 7, 3, 7, 9),
        ]);

        $out = $formatter->format($result);

        self::assertStringStartsWith('::error ', $out);
        self::assertStringContainsString('file=/f.phel', $out);
        self::assertStringContainsString('line=7', $out);
        self::assertStringContainsString('col=3', $out);
        self::assertStringContainsString('title=phel/a', $out);
        self::assertStringContainsString('::boom', $out);
    }

    public function test_it_prints_a_file_under_the_working_directory_relative_to_it(): void
    {
        $formatter = new GithubFormatter('/project');
        $result = new LintResult([
            new Diagnostic('phel/a', Diagnostic::SEVERITY_ERROR, 'boom', '/project/src/f.phel', 7, 3, 7, 9),
        ]);

        self::assertStringContainsString('file=src/f.phel,', $formatter->format($result));
    }

    public function test_it_keeps_a_file_outside_the_working_directory_absolute(): void
    {
        $formatter = new GithubFormatter('/project');
        $result = new LintResult([
            new Diagnostic('phel/a', Diagnostic::SEVERITY_ERROR, 'boom', '/project-other/f.phel', 7, 3, 7, 9),
        ]);

        self::assertStringContainsString('file=/project-other/f.phel,', $formatter->format($result));
    }

    public function test_it_prints_a_windows_file_under_the_working_directory_relative_to_it(): void
    {
        $formatter = new GithubFormatter('C:\\project', new PathContainment(windows: true));
        $result = new LintResult([
            new Diagnostic('phel/a', Diagnostic::SEVERITY_ERROR, 'boom', 'C:\\project\\src\\f.phel', 7, 3, 7, 9),
            new Diagnostic('phel/a', Diagnostic::SEVERITY_ERROR, 'boom', 'C:\\project-other\\f.phel', 7, 3, 7, 9),
        ]);

        $out = $formatter->format($result);

        self::assertStringContainsString('file=src/f.phel,', $out);
        self::assertStringContainsString('file=C%3A\\project-other\\f.phel,', $out);
    }

    public function test_it_maps_warning_severity_to_warning_level(): void
    {
        $formatter = new GithubFormatter();
        $result = new LintResult([
            new Diagnostic('phel/b', Diagnostic::SEVERITY_WARNING, 'x', 'f.phel', 1, 1, 1, 2),
        ]);

        self::assertStringStartsWith('::warning ', $formatter->format($result));
    }

    public function test_it_maps_info_severity_to_notice_level(): void
    {
        $formatter = new GithubFormatter();
        $result = new LintResult([
            new Diagnostic('phel/c', Diagnostic::SEVERITY_INFO, 'x', 'f.phel', 1, 1, 1, 2),
        ]);

        self::assertStringStartsWith('::notice ', $formatter->format($result));
    }

    public function test_it_encodes_special_characters_in_messages(): void
    {
        $formatter = new GithubFormatter();
        $result = new LintResult([
            new Diagnostic('phel/d', Diagnostic::SEVERITY_WARNING, "one\ntwo%", 'f.phel', 1, 1, 1, 2),
        ]);

        $out = $formatter->format($result);

        self::assertStringContainsString('one%0Atwo%25', $out);
    }
}
