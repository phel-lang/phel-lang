<?php

declare(strict_types=1);

namespace PhelTest\Unit\Lint\Application\Config;

use Phel\Lint\Application\Config\RuleSettings;
use Phel\Shared\Api\Diagnostic;
use Phel\Shared\LintRuleCodes;
use PHPUnit\Framework\TestCase;

final class RuleSettingsTest extends TestCase
{
    public function test_it_builds_from_a_severity_map_and_drops_invalid_entries(): void
    {
        $settings = RuleSettings::fromMap([
            LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING,
            LintRuleCodes::ARITY_MISMATCH => 'bogus-severity',
        ]);

        self::assertTrue($settings->isEnabled(LintRuleCodes::UNUSED_BINDING));
        self::assertFalse($settings->isEnabled(LintRuleCodes::ARITY_MISMATCH));
    }

    public function test_it_merges_overrides_and_off_disables_a_rule(): void
    {
        $base = RuleSettings::fromMap([
            LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING,
        ]);

        $merged = $base->withOverrides(
            [LintRuleCodes::UNUSED_BINDING => RuleSettings::SEVERITY_OFF],
            [],
        );

        self::assertFalse($merged->isEnabled(LintRuleCodes::UNUSED_BINDING));
    }

    public function test_it_matches_path_glob_exclusion(): void
    {
        $settings = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
            excludeGlobs: [LintRuleCodes::UNUSED_BINDING => ['src/phel/*.phel']],
        );

        self::assertTrue($settings->isExcluded(
            LintRuleCodes::UNUSED_BINDING,
            'src/phel/local.phel',
            'phel\\local',
        ));
    }

    public function test_a_path_glob_matches_a_windows_path(): void
    {
        $globs = [LintRuleCodes::UNUSED_BINDING => ['*/src/gen/*']];
        $path = 'C:\\app\\src\\gen\\data.phel';

        self::assertTrue(new RuleSettings([], $globs, windows: true)->isExcluded(LintRuleCodes::UNUSED_BINDING, $path, 'app.gen'));
        self::assertTrue(new RuleSettings([], [], windows: true)->withOverrides([], $globs)->isExcluded(LintRuleCodes::UNUSED_BINDING, $path, 'app.gen'));
        self::assertFalse(new RuleSettings([], $globs, windows: false)->isExcluded(LintRuleCodes::UNUSED_BINDING, $path, 'app.gen'));
    }

    public function test_it_matches_namespace_glob_exclusion(): void
    {
        $settings = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
            excludeGlobs: [LintRuleCodes::UNUSED_BINDING => ['phel\\experimental*']],
        );

        self::assertTrue($settings->isExcluded(
            LintRuleCodes::UNUSED_BINDING,
            '/tmp/foo.phel',
            'phel\\experimental\\sub',
        ));
    }

    public function test_it_falls_back_to_off_for_unknown_rule_code(): void
    {
        $settings = RuleSettings::fromMap([]);

        self::assertSame(RuleSettings::SEVERITY_OFF, $settings->severityFor('phel/nope'));
        self::assertFalse($settings->isEnabled('phel/nope'));
    }

    public function test_fingerprint_is_stable_for_identical_settings(): void
    {
        $a = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
            excludeGlobs: [LintRuleCodes::UNUSED_BINDING => ['src/*.phel']],
        );
        $b = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
            excludeGlobs: [LintRuleCodes::UNUSED_BINDING => ['src/*.phel']],
        );

        self::assertSame($a->fingerprint(), $b->fingerprint());
    }

    public function test_fingerprint_changes_when_severity_changes(): void
    {
        $base = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
        );
        $changed = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => RuleSettings::SEVERITY_OFF],
        );

        self::assertNotSame($base->fingerprint(), $changed->fingerprint());
    }

    public function test_fingerprint_changes_when_exclude_pattern_added(): void
    {
        $base = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
        );
        $withExclude = new RuleSettings(
            severities: [LintRuleCodes::UNUSED_BINDING => Diagnostic::SEVERITY_WARNING],
            excludeGlobs: [LintRuleCodes::UNUSED_BINDING => ['src/*.phel']],
        );

        self::assertNotSame($base->fingerprint(), $withExclude->fingerprint());
    }
}
