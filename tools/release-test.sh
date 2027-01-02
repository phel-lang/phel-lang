#!/usr/bin/env bash

# Bashunit tests for release-lib.sh
# Run with: tools/bashunit tools/release-test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(dirname "$SCRIPT_DIR")"

# Source the release library
source "$SCRIPT_DIR/release-lib.sh"

# Test fixtures
TEMP_DIR=""

function set_up() {
    TEMP_DIR=$(mktemp -d)

    # Isolate from the developer's git config: signing each commit is slow and
    # fails when the tests run in parallel.
    printf '[user]\n\tname = Test\n\temail = test@example.com\n[commit]\n\tgpgsign = false\n[init]\n\tdefaultBranch = main\n' \
        > "$TEMP_DIR/gitconfig"
    export GIT_CONFIG_GLOBAL="$TEMP_DIR/gitconfig"
    export GIT_CONFIG_NOSYSTEM=1
}

function tear_down() {
    unset GIT_CONFIG_GLOBAL GIT_CONFIG_NOSYSTEM
    [[ -n "$TEMP_DIR" ]] && rm -rf "$TEMP_DIR"
}

# =============================================================================
# Version Validation Tests
# =============================================================================

function test_validate_semver_valid() {
    assert_successful_code "validate_semver '1.2.3'"
}

function test_validate_semver_valid_with_zeros() {
    assert_successful_code "validate_semver '0.0.0'"
}

function test_validate_semver_valid_large_numbers() {
    assert_successful_code "validate_semver '100.200.300'"
}

function test_validate_semver_invalid_letters() {
    local result=0
    validate_semver 'abc' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_invalid_partial() {
    local result=0
    validate_semver '1.2' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_invalid_extra_parts() {
    local result=0
    validate_semver '1.2.3.4' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_invalid_with_v_prefix() {
    local result=0
    validate_semver 'v1.2.3' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_invalid_empty() {
    local result=0
    validate_semver '' || result=$?
    assert_equals "1" "$result"
}

# =============================================================================
# Version Comparison Tests
# =============================================================================

function test_format_release_notes_maps_highlights() {
    local result
    result=$(format_release_notes "### Highlights")
    assert_same "## ✨ Highlights" "$result"
}

function test_format_release_notes_maps_performance() {
    local result
    result=$(format_release_notes "### Performance")
    assert_same "## ⚡ Performance" "$result"
}

function test_noreply_login_reads_the_login_from_a_noreply_address() {
    assert_same "Chemaclass" "$(echo '5256287+Chemaclass@users.noreply.github.com' | noreply_login)"
    assert_same "dchaudhari7177" "$(echo 'dchaudhari7177@users.noreply.github.com' | noreply_login)"
}

function test_noreply_login_skips_any_other_address() {
    assert_empty "$(echo 'chemaclass@outlook.es' | noreply_login)"
}

function test_format_contributors_dedupes_and_leaves_out_bots() {
    local result
    result=$(printf 'Chemaclass\ndependabot[bot]\njasalt\nChemaclass\n' | format_contributors)
    assert_same "@Chemaclass @jasalt" "$result"
}

function test_version_may_follow_a_stable_release_after_an_rc_of_a_later_core() {
    assert_successful_code "version_may_follow 0.54.0 1.0.0-rc2 0.53.0"
}

function test_version_may_follow_the_release_its_rcs_announce() {
    assert_successful_code "version_may_follow 1.0.0 1.0.0-rc2 0.53.0"
}

function test_version_may_follow_the_next_rc() {
    assert_successful_code "version_may_follow 1.0.0-rc3 1.0.0-rc2 0.54.0"
}

function test_version_may_not_follow_an_earlier_rc_of_the_same_core() {
    local result=0
    version_may_follow 1.0.0-rc1 1.0.0-rc2 0.54.0 || result=$?
    assert_equals "1" "$result"
}

function test_version_may_not_repeat_the_last_release() {
    local result=0
    version_may_follow 0.53.0 1.0.0-rc2 0.53.0 || result=$?
    assert_equals "1" "$result"
}

function test_version_may_follow_compares_with_current_when_there_is_no_tag() {
    assert_successful_code "version_may_follow 0.2.0 0.1.0 ''"

    local result=0
    version_may_follow 0.1.0 0.1.0 '' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_valid_prerelease() {
    assert_successful_code "validate_semver '1.0.0-rc1'"
}

function test_validate_semver_valid_prerelease_dotted() {
    assert_successful_code "validate_semver '1.0.0-rc.2'"
}

function test_validate_semver_invalid_empty_prerelease() {
    local result=0
    validate_semver '1.0.0-' || result=$?
    assert_equals "1" "$result"
}

function test_validate_semver_invalid_build_metadata() {
    local result=0
    validate_semver '1.0.0+build.1' || result=$?
    assert_equals "1" "$result"
}

function test_is_prerelease_true() {
    assert_successful_code "is_prerelease '1.0.0-rc1'"
}

function test_is_prerelease_false() {
    local result=0
    is_prerelease '1.0.0' || result=$?
    assert_equals "1" "$result"
}

function test_version_core_strips_the_suffix() {
    assert_equals "1.0.0" "$(version_core '1.0.0-rc1')"
}

function test_version_prerelease_is_empty_for_a_release() {
    assert_equals "" "$(version_prerelease '1.0.0')"
}

function test_version_gt_prerelease_beats_older_release() {
    assert_successful_code "version_gt '1.0.0-rc1' '0.50.0'"
}

function test_version_gt_release_beats_its_own_prerelease() {
    assert_successful_code "version_gt '1.0.0' '1.0.0-rc1'"
}

function test_version_gt_prerelease_does_not_beat_its_release() {
    local result=0
    version_gt '1.0.0-rc1' '1.0.0' || result=$?
    assert_equals "1" "$result"
}

function test_version_gt_later_rc_beats_earlier_rc() {
    assert_successful_code "version_gt '1.0.0-rc2' '1.0.0-rc1'"
}

function test_version_gt_numeric_prerelease_compares_numerically() {
    assert_successful_code "version_gt '1.0.0-rc.10' '1.0.0-rc.9'"
}

function test_version_gt_longer_prerelease_outranks_its_prefix() {
    assert_successful_code "version_gt '1.0.0-rc.1' '1.0.0-rc'"
}

function test_version_gt_greater() {
    assert_successful_code "version_gt '1.1.0' '1.0.0'"
}

function test_version_gt_equal() {
    local result=0
    version_gt '1.0.0' '1.0.0' || result=$?
    assert_equals "1" "$result"
}

function test_version_gt_less() {
    local result=0
    version_gt '0.9.0' '1.0.0' || result=$?
    assert_equals "1" "$result"
}

function test_version_gt_major_wins() {
    assert_successful_code "version_gt '2.0.0' '1.9.9'"
}

function test_version_gt_minor_wins() {
    assert_successful_code "version_gt '1.2.0' '1.1.9'"
}

function test_version_gt_patch_wins() {
    assert_successful_code "version_gt '1.0.1' '1.0.0'"
}

function test_version_gt_major_less() {
    local result=0
    version_gt '1.9.9' '2.0.0' || result=$?
    assert_equals "1" "$result"
}

function test_version_gt_minor_less() {
    local result=0
    version_gt '1.1.9' '1.2.0' || result=$?
    assert_equals "1" "$result"
}

# =============================================================================
# Minor Version Increment Tests
# =============================================================================

function test_increment_minor_version_basic() {
    local result
    result=$(increment_minor_version "0.28.0")
    assert_equals "0.29.0" "$result"
}

function test_increment_minor_version_resets_patch() {
    local result
    result=$(increment_minor_version "1.5.9")
    assert_equals "1.6.0" "$result"
}

function test_increment_minor_version_large_numbers() {
    local result
    result=$(increment_minor_version "10.99.5")
    assert_equals "10.100.0" "$result"
}

function test_increment_minor_version_zeros() {
    local result
    result=$(increment_minor_version "0.0.0")
    assert_equals "0.1.0" "$result"
}

# =============================================================================
# Latest Tag Version Tests
# =============================================================================

function test_get_latest_tag_version_returns_latest() {
    # Create a test git repo with tags
    local test_repo="$TEMP_DIR/test-repo"
    mkdir -p "$test_repo"
    git -C "$test_repo" init --quiet
    touch "$test_repo/file.txt"
    git -C "$test_repo" add .
    git -C "$test_repo" commit -m "initial" --quiet

    # Create tags in non-sorted order
    git -C "$test_repo" tag v0.1.0
    git -C "$test_repo" tag v0.10.0
    git -C "$test_repo" tag v0.2.0
    git -C "$test_repo" tag v1.0.0

    local result
    result=$(get_latest_tag_version "$test_repo")
    assert_equals "1.0.0" "$result"
}

function test_get_latest_tag_version_ignores_non_semver() {
    local test_repo="$TEMP_DIR/test-repo"
    mkdir -p "$test_repo"
    git -C "$test_repo" init --quiet
    touch "$test_repo/file.txt"
    git -C "$test_repo" add .
    git -C "$test_repo" commit -m "initial" --quiet

    git -C "$test_repo" tag v0.5.0
    git -C "$test_repo" tag latest
    git -C "$test_repo" tag release-candidate

    local result
    result=$(get_latest_tag_version "$test_repo")
    assert_equals "0.5.0" "$result"
}

function test_get_latest_tag_version_leaves_out_prereleases() {
    local test_repo="$TEMP_DIR/test-repo"
    mkdir -p "$test_repo"
    git -C "$test_repo" init --quiet
    touch "$test_repo/file.txt"
    git -C "$test_repo" add .
    git -C "$test_repo" commit -m "initial" --quiet

    git -C "$test_repo" tag v0.53.0
    git -C "$test_repo" tag v1.0.0-rc1
    git -C "$test_repo" tag v1.0.0-rc2
    assert_equals "0.53.0" "$(get_latest_tag_version "$test_repo")"

    git -C "$test_repo" tag v1.0.0
    assert_equals "1.0.0" "$(get_latest_tag_version "$test_repo")"
}

function test_get_latest_tag_version_empty_repo() {
    local test_repo="$TEMP_DIR/test-repo"
    mkdir -p "$test_repo"
    git -C "$test_repo" init --quiet
    touch "$test_repo/file.txt"
    git -C "$test_repo" add .
    git -C "$test_repo" commit -m "initial" --quiet
    # No tags created - should return empty

    local result
    result=$(get_latest_tag_version "$test_repo")
    assert_empty "$result"
}

# =============================================================================
# Version Extraction Tests
# =============================================================================

function test_get_current_version_extracts_version() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'v0.27.0';
}
EOF

    local result
    result=$(get_current_version "$version_file")
    assert_equals "0.27.0" "$result"
}

function test_get_current_version_different_version() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'v1.2.3';
}
EOF

    local result
    result=$(get_current_version "$version_file")
    assert_equals "1.2.3" "$result"
}

function test_get_current_version_reads_back_a_prerelease() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'v1.0.0-rc1';
}
EOF

    local result
    result=$(get_current_version "$version_file")
    assert_equals "1.0.0-rc1" "$result"
}

function test_update_version_finder_replaces_a_prerelease() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'v1.0.0-rc1';
}
EOF

    update_version_finder "1.0.0" "$version_file"

    assert_equals "1.0.0" "$(get_current_version "$version_file")"
}

function test_get_current_version_missing_file() {
    local result=0
    get_current_version "$TEMP_DIR/nonexistent.php" 2>/dev/null || result=$?
    assert_equals "1" "$result"
}

function test_get_current_version_invalid_format() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'invalid';
}
EOF

    local result=0
    get_current_version "$version_file" 2>/dev/null || result=$?
    assert_equals "1" "$result"
}

# =============================================================================
# Argument Parsing Tests
# =============================================================================

function test_parse_args_version_only() {
    parse_args "1.2.3"
    assert_equals "1.2.3" "$NEW_VERSION"
    assert_equals "0" "$DRY_RUN"
    assert_equals "0" "$FORCE"
    assert_equals "0" "$SKIP_PHAR"
}

function test_parse_args_dry_run() {
    parse_args --dry-run "1.2.3"
    assert_equals "1" "$DRY_RUN"
    assert_equals "1.2.3" "$NEW_VERSION"
}

function test_parse_args_force() {
    parse_args --force "1.2.3"
    assert_equals "1" "$FORCE"
    assert_equals "1.2.3" "$NEW_VERSION"
}

function test_parse_args_skip_phar() {
    parse_args --skip-phar "1.2.3"
    assert_equals "1" "$SKIP_PHAR"
    assert_equals "1.2.3" "$NEW_VERSION"
}

function test_parse_args_all_flags() {
    parse_args --dry-run --force --skip-phar "1.2.3"
    assert_equals "1" "$DRY_RUN"
    assert_equals "1" "$FORCE"
    assert_equals "1" "$SKIP_PHAR"
    assert_equals "1.2.3" "$NEW_VERSION"
}

function test_parse_args_auto_detects_version() {
    # Create a test repo with tags to test auto-detection
    local test_repo="$TEMP_DIR/test-repo"
    mkdir -p "$test_repo"
    git -C "$test_repo" init --quiet
    touch "$test_repo/file.txt"
    git -C "$test_repo" add .
    git -C "$test_repo" commit -m "initial" --quiet
    git -C "$test_repo" tag v0.5.0

    # Run parse_args from within the test repo
    pushd "$test_repo" > /dev/null
    parse_args 2>/dev/null
    popd > /dev/null

    assert_equals "0.6.0" "$NEW_VERSION"
}

function test_parse_args_unknown_option() {
    local result=0
    parse_args --unknown 1.2.3 2>/dev/null || result=$?
    assert_equals "1" "$result"
}

function test_parse_args_help_returns_2() {
    local result=0
    parse_args --help || result=$?
    assert_equals "2" "$result"
}

function test_parse_args_several_flags() {
    parse_args --dry-run --force --skip-phar "1.2.3"
    assert_equals "1" "$DRY_RUN"
    assert_equals "1" "$FORCE"
    assert_equals "1" "$SKIP_PHAR"
    assert_equals "1.2.3" "$NEW_VERSION"
}

record_release_request() (
    local gh_result="${4:-0}"

    gh() {
        printf '%s\n' "$@" > "$TEMP_DIR/gh-args"
        cat > "$TEMP_DIR/gh-notes"
        return "$gh_result"
    }

    get_contributors() { printf '%s\n' '@maintainer'; }
    check_claude_installed() { return 1; }

    printf '# Changelog\n\n## [%s]\n\n### Fixed\n\n- Release notes\n\n## [0.54.0]\n' "$1" > "$TEMP_DIR/CHANGELOG.md"
    create_github_release "$1" "$TEMP_DIR/CHANGELOG.md" "$2" "$3" '0.54.0' "$TEMP_DIR" '### Fixed
- Release notes' > "$TEMP_DIR/release-output" 2>&1
)

function test_release_title_is_the_version() {
    record_release_request '1.2.3' "$TEMP_DIR/missing.phar" 0

    local expected
    expected=$(printf '%s\n' release create v1.2.3 --repo phel-lang/phel-lang --title 1.2.3 --notes-file -)
    assert_same "$expected" "$(cat "$TEMP_DIR/gh-args")"
    assert_file_contains "$TEMP_DIR/gh-notes" 'Release notes'
    assert_file_contains "$TEMP_DIR/gh-notes" '@maintainer'
    assert_file_contains "$TEMP_DIR/gh-notes" 'https://github.com/phel-lang/phel-lang/compare/v0.54.0...v1.2.3'
}

function test_prerelease_keeps_the_asset_path_as_one_argument() {
    local phar="$TEMP_DIR/phel release.phar"
    touch "$phar"

    record_release_request '1.2.3-rc1' "$phar" 0

    local expected
    expected=$(printf '%s\n' release create v1.2.3-rc1 --repo phel-lang/phel-lang --title '1.2.3-rc1' --notes-file - --prerelease "$phar")
    assert_same "$expected" "$(cat "$TEMP_DIR/gh-args")"
}

function test_release_can_skip_an_existing_asset() {
    local phar="$TEMP_DIR/phel.phar"
    touch "$phar"

    record_release_request '1.2.3' "$phar" 1

    local expected
    expected=$(printf '%s\n' release create v1.2.3 --repo phel-lang/phel-lang --title '1.2.3' --notes-file -)
    assert_same "$expected" "$(cat "$TEMP_DIR/gh-args")"
}

function test_release_reports_a_failed_github_command() {
    local result=0
    record_release_request '1.2.3' "$TEMP_DIR/missing.phar" 1 7 || result=$?

    assert_same '1' "$result"
    assert_file_contains "$TEMP_DIR/release-output" 'Failed to create GitHub release'
}

# =============================================================================
# Failed Release Tests: the real script in a temporary repository
# =============================================================================

# A repository with its remote, and no way to reach GitHub: gh, curl and claude
# are stubs. Each file named in $TEMP_DIR/fail makes one step fail.
create_release_repo() {
    REPO="$TEMP_DIR/repo"
    mkdir -p "$TEMP_DIR/bin" "$TEMP_DIR/fail" "$REPO/tools" "$REPO/build/out" "$REPO/src/php/Shared" "$REPO/resources/agents"
    printf '#!/bin/sh\nexit 0\n' | tee "$TEMP_DIR/bin/curl" > "$TEMP_DIR/bin/claude"
    printf '#!/bin/sh\n[ "$1" != api ] || echo maintainer\n[ "$1" != release ] || { cat > /dev/null; [ ! -e "%s/fail/github" ]; }\n' "$TEMP_DIR" > "$TEMP_DIR/bin/gh"
    printf '#!/bin/sh\n[ ! -e "%s/fail/build" ] && echo phar > "%s/build/out/phel.phar"\n' "$TEMP_DIR" "$REPO" > "$REPO/build/phar.sh"
    chmod +x "$TEMP_DIR"/bin/* "$REPO/build/phar.sh"

    cp "$SCRIPT_DIR/release.sh" "$SCRIPT_DIR/release-lib.sh" "$REPO/tools/"
    printf "    public const string LATEST_VERSION = 'v1.0.0';\n" > "$REPO/src/php/Shared/VersionFinder.php"
    printf '# Changelog\n\n## Unreleased\n\n### Fixed\n\n- A fix\n\n## [1.0.0] - 2026-01-01\n' > "$REPO/CHANGELOG.md"
    echo '1.0.0' > "$REPO/resources/agents/VERSION"
    printf 'version: 1.0.0\ndate-released: 2026-01-01\n' > "$REPO/CITATION.cff"
    echo 'build/out/' > "$REPO/.gitignore"

    git init -q --bare "$TEMP_DIR/origin.git"
    printf '#!/bin/sh\n[ ! -e "%s/fail/push" ]\n' "$TEMP_DIR" > "$TEMP_DIR/origin.git/hooks/pre-receive"
    chmod +x "$TEMP_DIR/origin.git/hooks/pre-receive"
    git -C "$REPO" init -q
    git -C "$REPO" remote add origin "$TEMP_DIR/origin.git"
    git -C "$REPO" add .
    git -C "$REPO" commit -q -m 'start'
    git -C "$REPO" tag v1.0.0
    git -C "$REPO" push -q origin main v1.0.0
    git -C "$REPO" commit -q --allow-empty -m 'not pushed yet'
    BEFORE=$(git -C "$REPO" rev-parse HEAD)
}

run_release() {
    PATH="$TEMP_DIR/bin:$PATH" "$REPO/tools/release.sh" --force "$@" 1.1.0 > "$TEMP_DIR/output" 2>&1
}

assert_release_undone() {
    assert_same "$BEFORE" "$(git -C "$REPO" rev-parse HEAD)"
    assert_same '' "$(git -C "$REPO" status --porcelain)"
    assert_same 'v1.0.0' "$(git -C "$REPO" tag -l)"
}

function test_a_failed_build_undoes_the_release_and_the_next_run_works() {
    create_release_repo
    touch "$TEMP_DIR/fail/build"

    local rc=0
    run_release --skip-qa || rc=$?
    assert_same '1' "$rc"
    assert_file_contains "$TEMP_DIR/output" 'PHAR build failed'
    assert_release_undone

    rm "$TEMP_DIR/fail/build"
    rc=0
    run_release --skip-qa || rc=$?
    assert_same '0' "$rc"
    assert_same "$(git -C "$REPO" rev-parse HEAD)" "$(git -C "$TEMP_DIR/origin.git" rev-parse 'v1.1.0^{commit}')"
}

function test_a_failed_smoke_test_undoes_the_release() {
    create_release_repo
    # The stub of php fails, and so does each check of the archive.
    printf '#!/bin/sh\nexit 1\n' > "$TEMP_DIR/bin/php"
    chmod +x "$TEMP_DIR/bin/php"

    local rc=0
    run_release || rc=$?
    assert_same '1' "$rc"
    assert_file_contains "$TEMP_DIR/output" 'Aborting release due to QA failures'
    assert_release_undone
}

function test_a_signal_during_the_build_undoes_the_release() {
    create_release_repo
    # TERM, since a test that runs in the background cannot get INT.
    printf '#!/bin/sh\n[ ! -e "%s/fail/build" ] || kill -TERM $PPID\n' "$TEMP_DIR" > "$REPO/build/phar.sh"
    git -C "$REPO" commit -qam 'a build that gets a signal'
    BEFORE=$(git -C "$REPO" rev-parse HEAD)
    touch "$TEMP_DIR/fail/build"

    local rc=0
    run_release --skip-qa || rc=$?
    assert_same '143' "$rc"
    assert_release_undone
}

function test_a_reader_that_goes_away_undoes_the_release() {
    create_release_repo
    printf '#!/bin/sh\nwhile [ ! -e "%s/gone" ]; do sleep 0.1; done\necho phar > "%s/build/out/phel.phar"\n' "$TEMP_DIR" "$REPO" > "$REPO/build/phar.sh"
    git -C "$REPO" commit -qam 'a build that waits'
    BEFORE=$(git -C "$REPO" rev-parse HEAD)

    PATH="$TEMP_DIR/bin:$PATH" "$REPO/tools/release.sh" --force --skip-qa 1.1.0 2>&1 \
        | { sed '/Created release commit/q' > /dev/null; exec <&-; touch "$TEMP_DIR/gone"; } || true
    assert_release_undone
}

function test_a_rejected_push_undoes_the_release() {
    create_release_repo
    touch "$TEMP_DIR/fail/push"

    local rc=0
    run_release --skip-qa || rc=$?
    assert_same '1' "$rc"
    assert_release_undone
}

function test_a_failure_after_the_push_changes_nothing_and_says_how_to_finish() {
    create_release_repo
    touch "$TEMP_DIR/fail/github"

    local rc=0
    run_release --skip-qa || rc=$?
    assert_same '1' "$rc"
    assert_same 'chore(release): v1.1.0' "$(git -C "$REPO" log -1 --format=%s)"
    assert_same '' "$(git -C "$REPO" status --porcelain)"
    assert_same "$(git -C "$REPO" rev-parse HEAD)" "$(git -C "$TEMP_DIR/origin.git" rev-parse main)"
    assert_file_contains "$TEMP_DIR/output" 'git push origin v1.1.0'

    rm "$TEMP_DIR/fail/github"
    local finish
    finish=$(grep "bash -c 'source tools/release-lib.sh" "$TEMP_DIR/output")
    (cd "$REPO" && PATH="$TEMP_DIR/bin:$PATH" bash -c "$finish") > "$TEMP_DIR/output" 2>&1
    assert_file_contains "$TEMP_DIR/output" 'Created GitHub release: 1.1.0'
}

function test_a_commit_made_during_the_release_is_kept() {
    create_release_repo
    printf '#!/bin/sh\ngit -C "%s" commit -q --allow-empty -m other\nexit 1\n' "$REPO" > "$TEMP_DIR/build.sh"
    cp "$TEMP_DIR/build.sh" "$REPO/build/phar.sh"
    git -C "$REPO" commit -qam 'another build'

    run_release --skip-qa || true
    assert_same 'other' "$(git -C "$REPO" log -1 --format=%s)"
    assert_file_contains "$TEMP_DIR/output" 'Nothing was undone'
}

# =============================================================================
# Release Notes Functions Tests
# =============================================================================

function test_check_claude_installed() {
    # This test just verifies the function exists and returns a valid exit code
    local result=0
    check_claude_installed || result=$?
    # Result should be 0 (installed) or 1 (not installed) - both are valid
    assert_matches "^[01]$" "$result"
}

function test_get_unreleased_content() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

### Added
- New feature
- Another feature

### Fixed
- Bug fix

## [0.27.0](link) - 2024-01-01

### Fixed
- Old fix
EOF

    local result
    result=$(get_unreleased_content "$changelog_file")
    assert_contains "New feature" "$result"
    assert_contains "Bug fix" "$result"
    assert_not_contains "Old fix" "$result"
}

function test_get_unreleased_content_empty() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

## [0.27.0](link) - 2024-01-01
EOF

    local result
    result=$(get_unreleased_content "$changelog_file")
    assert_empty "$result"
}

# =============================================================================
# File Update Tests
# =============================================================================

function test_update_version_finder() {
    local version_file="$TEMP_DIR/VersionFinder.php"
    cat > "$version_file" << 'EOF'
<?php
final class VersionFinder {
    public const string LATEST_VERSION = 'v0.27.0';
}
EOF

    update_version_finder "0.28.0" "$version_file"

    local result
    result=$(cat "$version_file")
    assert_contains "v0.28.0" "$result"
    assert_not_contains "v0.27.0" "$result"
}

function test_update_agents_version() {
    local agents_version_file="$TEMP_DIR/VERSION"
    echo "0.27.0" > "$agents_version_file"

    update_agents_version "0.28.0" "$agents_version_file"

    assert_equals "0.28.0" "$(cat "$agents_version_file")"
}

function test_update_citation_sets_version_and_release_date() {
    local citation_file="$TEMP_DIR/CITATION.cff"
    printf 'cff-version: 1.2.0\ntitle: "Phel"\nversion: 0.53.0\ndate-released: 2026-09-01\nlicense: MIT\n' > "$citation_file"

    update_citation "0.54.1" "2026-10-07" "$citation_file"

    assert_file_contains "$citation_file" "version: 0.54.1"
    assert_file_contains "$citation_file" "date-released: 2026-10-07"
    assert_file_contains "$citation_file" "cff-version: 1.2.0"
    assert_file_contains "$citation_file" "license: MIT"
}

function test_update_agents_version_creates_file() {
    local agents_version_file="$TEMP_DIR/VERSION"

    update_agents_version "0.29.0" "$agents_version_file"

    assert_file_exists "$agents_version_file"
    assert_equals "0.29.0" "$(cat "$agents_version_file")"
}

function test_build_release_notes_body_reads_unreleased_for_a_prerelease() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

### Added
- New feature
EOF

    local result
    result=$(build_release_notes_body "1.0.0-rc1" "$changelog_file" "### Added
- New feature")

    assert_same "## 🎉 Added
- New feature" "$result"
}

function test_build_release_notes_body_falls_back_when_empty() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    printf '# Changelog
' > "$changelog_file"

    assert_same "Release v1.0.0-rc1" "$(build_release_notes_body '1.0.0-rc1' "$changelog_file" '')"
}

function test_update_changelog_leaves_unreleased_for_a_prerelease() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

### Added
- New feature

## [0.50.0](https://github.com/phel-lang/phel-lang/compare/v0.49.0...v0.50.0) - 2026-08-14

### Fixed
- Old fix
EOF
    local before
    before=$(cat "$changelog_file")

    update_changelog "1.0.0-rc1" "$changelog_file" "0.50.0"

    assert_equals "$before" "$(cat "$changelog_file")"
}

function test_update_changelog() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

### Added
- New feature

## [0.27.0](https://github.com/phel-lang/phel-lang/compare/v0.26.0...v0.27.0) - 2024-01-01

### Fixed
- Old fix
EOF

    update_changelog "0.28.0" "$changelog_file" "0.27.0"

    local result
    result=$(cat "$changelog_file")
    assert_contains "## Unreleased" "$result"
    assert_contains "## [0.28.0]" "$result"
    assert_contains "v0.27.0...v0.28.0" "$result"
}

function test_extract_release_notes() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

## [0.28.0](https://github.com/phel-lang/phel-lang/compare/v0.27.0...v0.28.0) - 2024-02-01

### Added
- New feature

### Fixed
- Bug fix

## [0.27.0](https://github.com/phel-lang/phel-lang/compare/v0.26.0...v0.27.0) - 2024-01-01

### Fixed
- Old fix
EOF

    local result
    result=$(extract_release_notes "0.28.0" "$changelog_file")
    assert_contains "New feature" "$result"
    assert_contains "Bug fix" "$result"
    assert_not_contains "Old fix" "$result"
    # Verify emoji headers are applied
    assert_contains "## 🎉 Added" "$result"
    assert_contains "## 🐛 Fixed" "$result"
}

function test_release_notes_keep_the_final_bullet_at_end_of_file() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    local ending
    for ending in '' $'\n'; do
        printf '## [1.0.0]\n\n- Only%s' "$ending" > "$changelog_file"
        assert_same "- Only" "$(build_release_notes_body "1.0.0" "$changelog_file")"

        printf '## [1.0.0]\n\n### Fixed\n\n- First\n- Last%s' "$ending" > "$changelog_file"
        assert_same $'## 🐛 Fixed\n\n- First\n- Last' "$(build_release_notes_body "1.0.0" "$changelog_file")"
    done
}

function test_release_notes_fall_back_for_empty_or_missing_sections() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    printf '## [1.0.0]\n\n' > "$changelog_file"
    assert_same "Release v1.0.0" "$(build_release_notes_body "1.0.0" "$changelog_file")"
    assert_same "Release v1.0.1" "$(build_release_notes_body "1.0.1" "$changelog_file")"
}

function test_extract_release_notes_keeps_the_blank_line_before_a_sub_label() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## [0.54.0](https://github.com/phel-lang/phel-lang/compare/v0.53.0...v0.54.0) - 2026-10-04

### Added

Language:

- New form

Tooling:

- New flag

## [0.53.0](https://github.com/phel-lang/phel-lang/compare/v0.52.0...v0.53.0) - 2026-09-24
EOF

    local result
    result=$(extract_release_notes "0.54.0" "$changelog_file")
    assert_same "## 🎉 Added

Language:

- New form

Tooling:

- New flag" "$result"
}

function test_update_changelog_links_a_release_after_rcs_to_the_last_release() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    printf '# Changelog\n\n## Unreleased\n\n### Added\n- New feature\n' > "$changelog_file"

    update_changelog "0.54.0" "$changelog_file" "0.53.0"

    assert_contains "compare/v0.53.0...v0.54.0" "$(cat "$changelog_file")"
}

function test_format_release_notes() {
    local input="### Added
- Feature one
### Changed
- Change one
### Fixed
- Fix one
### Deprecated
- Deprecated item
### Removed
- Removed item
### Security
- Security fix"

    local result
    result=$(format_release_notes "$input")
    assert_contains "## 🎉 Added" "$result"
    assert_contains "## ⚖️ Changed" "$result"
    assert_contains "## 🐛 Fixed" "$result"
    assert_contains "## ⚠️ Deprecated" "$result"
    assert_contains "## 🗑️ Removed" "$result"
    assert_contains "## 🔒 Security" "$result"
    assert_not_contains "### " "$result"
}

function test_extract_release_notes_empty() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## [0.28.0](link) - 2024-02-01

## [0.27.0](link) - 2024-01-01

### Fixed
- Old fix
EOF

    local result
    result=$(extract_release_notes "0.28.0" "$changelog_file")
    assert_empty "$result"
}

# =============================================================================
# Backup & Restore Tests
# =============================================================================

function test_create_backup() {
    local backup_dir="$TEMP_DIR/backup"
    mkdir -p "$backup_dir"

    local version_file="$TEMP_DIR/VersionFinder.php"
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    echo "version content" > "$version_file"
    echo "changelog content" > "$changelog_file"

    create_backup "$backup_dir" "$version_file" "$changelog_file"

    assert_file_exists "$backup_dir/VersionFinder.php"
    assert_file_exists "$backup_dir/CHANGELOG.md"
    assert_equals "version content" "$(cat "$backup_dir/VersionFinder.php")"
    assert_equals "changelog content" "$(cat "$backup_dir/CHANGELOG.md")"
}

function test_create_backup_variadic() {
    local backup_dir="$TEMP_DIR/backup"
    mkdir -p "$backup_dir"

    local version_file="$TEMP_DIR/VersionFinder.php"
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    local agents_version_file="$TEMP_DIR/VERSION"
    echo "version content" > "$version_file"
    echo "changelog content" > "$changelog_file"
    echo "0.27.0" > "$agents_version_file"

    create_backup "$backup_dir" "$version_file" "$changelog_file" "$agents_version_file"

    assert_file_exists "$backup_dir/VersionFinder.php"
    assert_file_exists "$backup_dir/CHANGELOG.md"
    assert_file_exists "$backup_dir/VERSION"
    assert_equals "0.27.0" "$(cat "$backup_dir/VERSION")"
}

function test_restore_backup_variadic() {
    local backup_dir="$TEMP_DIR/backup"
    mkdir -p "$backup_dir"

    local version_file="$TEMP_DIR/VersionFinder.php"
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    local agents_version_file="$TEMP_DIR/VERSION"

    echo "original version" > "$version_file"
    echo "original changelog" > "$changelog_file"
    echo "0.27.0" > "$agents_version_file"

    create_backup "$backup_dir" "$version_file" "$changelog_file" "$agents_version_file"

    echo "modified" > "$version_file"
    echo "modified" > "$changelog_file"
    echo "0.99.0" > "$agents_version_file"

    restore_backup "$backup_dir" "$version_file" "$changelog_file" "$agents_version_file"

    assert_equals "original version" "$(cat "$version_file")"
    assert_equals "original changelog" "$(cat "$changelog_file")"
    assert_equals "0.27.0" "$(cat "$agents_version_file")"
}

function test_restore_backup() {
    local backup_dir="$TEMP_DIR/backup"
    mkdir -p "$backup_dir"

    local version_file="$TEMP_DIR/VersionFinder.php"
    local changelog_file="$TEMP_DIR/CHANGELOG.md"

    # Create original files
    echo "original version" > "$version_file"
    echo "original changelog" > "$changelog_file"

    # Create backup
    create_backup "$backup_dir" "$version_file" "$changelog_file"

    # Modify original files
    echo "modified version" > "$version_file"
    echo "modified changelog" > "$changelog_file"

    # Restore
    restore_backup "$backup_dir" "$version_file" "$changelog_file"

    assert_equals "original version" "$(cat "$version_file")"
    assert_equals "original changelog" "$(cat "$changelog_file")"
}

# =============================================================================
# Changelog Unreleased Check Tests
# =============================================================================

function test_check_changelog_unreleased_has_content() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

### Added
- New feature

## [0.27.0](link) - 2024-01-01
EOF

    assert_successful_code "check_changelog_unreleased '$changelog_file' 2>/dev/null"
}

function test_check_changelog_unreleased_empty() {
    local changelog_file="$TEMP_DIR/CHANGELOG.md"
    cat > "$changelog_file" << 'EOF'
# Changelog

## Unreleased

## [0.27.0](link) - 2024-01-01
EOF

    local result=0
    check_changelog_unreleased "$changelog_file" 2>/dev/null || result=$?
    assert_equals "1" "$result"
}
