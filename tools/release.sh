#!/usr/bin/env bash
set -euo pipefail

# Phel Release Script - sources release-lib.sh for testable functions

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(dirname "$SCRIPT_DIR")"

# Source the library
source "$SCRIPT_DIR/release-lib.sh"

# File paths
VERSION_FILE="$REPO_ROOT/src/php/Shared/VersionFinder.php"
CHANGELOG_FILE="$REPO_ROOT/CHANGELOG.md"
AGENTS_VERSION_FILE="$REPO_ROOT/resources/agents/VERSION"
CITATION_FILE="$REPO_ROOT/CITATION.cff"
PHAR_SCRIPT="$REPO_ROOT/build/phar.sh"
PHAR_OUTPUT="$REPO_ROOT/build/out/phel.phar"

# Backup directory
BACKUP_DIR=""

# HEAD before the release commit, and how to go on once that commit is public
BASE_COMMIT=""
FINISH_COMMANDS=""

# =============================================================================
# Cleanup & Rollback
# =============================================================================
cleanup_backup() {
    [[ -n "$BACKUP_DIR" ]] && [[ -d "$BACKUP_DIR" ]] && rm -rf "$BACKUP_DIR"
    return 0
}

rollback() {
    [[ -n "$BACKUP_DIR" ]] && [[ -d "$BACKUP_DIR" ]] || return 0

    # A push can arrive at GitHub and still fail here.
    local offline=0
    git -C "$REPO_ROOT" fetch --quiet origin main 2>/dev/null || offline=1

    if release_is_public "$BASE_COMMIT" "$REPO_ROOT"; then
        log_err "The release commit is on GitHub, so nothing was undone. Finish the release with:"
        printf '%s\n' "$FINISH_COMMANDS" >&2
    elif undo_release_commit "$BASE_COMMIT" "$NEW_VERSION" "$REPO_ROOT"; then
        restore_backup "$BACKUP_DIR" "$VERSION_FILE" "$CHANGELOG_FILE" "$AGENTS_VERSION_FILE" "$CITATION_FILE"
        log "[WARN] Rolled back: no commit, tag or changed file is left"
        [[ $offline -eq 0 ]] || log "[WARN] GitHub did not answer. If the push had started, check that main there has no release commit"
    else
        log_err "Nothing was undone: HEAD is not the release commit of this run, or git could not reset it. The run started at $BASE_COMMIT"
    fi
}

trap_handler() {
    local exit_code=$?
    # Nothing may stop the undo: no second signal, no output that fails.
    trap '' HUP INT TERM
    set +e
    # Bash 3.2 keeps text that it could not write and adds it to the next $(...).
    echo > /dev/null
    if [[ $exit_code -ne 0 ]]; then
        rollback
    fi
    cleanup_backup
    exit $exit_code
}

trap trap_handler EXIT
# Without these, a signal reaches the handler above with exit code 0.
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM
# When the reader of `release.sh | tee log` is gone, a write fails and ends the run.
trap '' PIPE

# =============================================================================
# Pre-flight Checks
# =============================================================================
run_preflight_checks() {
    log "\n${BOLD}Pre-flight checks${NC}"
    check_gh_cli
    check_git_state "$REPO_ROOT"
    check_branch "$REPO_ROOT"
    check_required_files "$VERSION_FILE" "$CHANGELOG_FILE" "$PHAR_SCRIPT" "$AGENTS_VERSION_FILE" "$CITATION_FILE"
    check_changelog_unreleased "$CHANGELOG_FILE"
    check_network
    check_tag_exists "$NEW_VERSION" "$REPO_ROOT"
    log_ok "All pre-flight checks passed"
}

# =============================================================================
# Confirmation
# =============================================================================
confirm_release() {
    local version="$1"
    local current_version="$2"

    [[ $FORCE -eq 1 ]] && return 0

    echo ""
    log "${BOLD}Release: v$current_version → v$version${NC}"
    log "Files: VersionFinder.php, CHANGELOG.md, resources/agents/VERSION, CITATION.cff"
    log "Actions: update files, commit, build PHAR, tag, push, create release"
    echo ""

    read -rp "Proceed? [y/N] " response
    case "$response" in
        [yY][eE][sS]|[yY]) return 0 ;;
        *) log "[WARN] Cancelled"; exit 0 ;;
    esac
}

# =============================================================================
# Build PHAR
# =============================================================================
build_phar() {
    log "\n${BOLD}Building PHAR${NC}"

    if [[ $SKIP_PHAR -eq 1 ]]; then
        log "[WARN] Skipping PHAR build (--skip-phar)"
        return
    fi

    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Would: OFFICIAL_RELEASE=true $PHAR_SCRIPT"
        return
    fi

    if ! OFFICIAL_RELEASE=true "$PHAR_SCRIPT"; then
        log_err "PHAR build failed"
        return 1
    fi

    if [[ ! -f "$PHAR_OUTPUT" ]]; then
        log_err "PHAR file not found: $PHAR_OUTPUT"
        return 1
    fi

    log_ok "Built PHAR: $PHAR_OUTPUT"
}

# =============================================================================
# Main
# =============================================================================
main() {
    # Parse arguments
    local parse_result=0
    parse_args "$@" || parse_result=$?

    if [[ $parse_result -eq 2 ]]; then
        show_help
        exit 0
    elif [[ $parse_result -ne 0 ]]; then
        echo ""
        show_help
        exit 1
    fi

    log "\n${BOLD}Phel Release Script${NC}\n"

    if [[ $DRY_RUN -eq 1 ]]; then
        log "${YELLOW}DRY-RUN mode - no changes will be made${NC}\n"
    fi

    # Validate version
    log "${BOLD}Validating version${NC}"
    if ! validate_semver "$NEW_VERSION"; then
        log_err "Invalid version format: $NEW_VERSION (expected X.Y.Z or X.Y.Z-rc1)"
        exit 1
    fi
    if is_prerelease "$NEW_VERSION"; then
        log_ok "Version format valid: $NEW_VERSION (pre-release)"
    else
        log_ok "Version format valid: $NEW_VERSION"
    fi

    # Get current version
    local current_version
    current_version=$(get_current_version "$VERSION_FILE") || exit 1

    # The newest release tag, read before this run tags anything. The compare
    # link, the contributors and the CHANGELOG heading all start here, because
    # the notes cover everything since the last release, RCs included.
    local base_version
    base_version=$(get_latest_tag_version "$REPO_ROOT")

    log "Current: v$current_version → New: v$NEW_VERSION (since v${base_version:-none})"

    if ! version_may_follow "$NEW_VERSION" "$current_version" "$base_version"; then
        log_err "v$NEW_VERSION cannot follow v$current_version (last release v${base_version:-none})"
        exit 1
    fi
    log_ok "Version increment valid"

    # Pre-flight checks
    run_preflight_checks

    # Confirm (unless --force or --dry-run)
    [[ $DRY_RUN -eq 0 ]] && confirm_release "$NEW_VERSION" "$current_version"

    # Capture unreleased content BEFORE updating changelog (needed for TL;DR generation)
    local unreleased_content=""
    unreleased_content=$(get_unreleased_content "$CHANGELOG_FILE")

    # Backup (always create, even in dry-run, so we can restore after showing changes)
    log "\n${BOLD}Creating backup${NC}"
    BASE_COMMIT=$(git -C "$REPO_ROOT" rev-parse HEAD)
    FINISH_COMMANDS=$(finish_commands "$NEW_VERSION" "$base_version" "$SKIP_PHAR")
    BACKUP_DIR=$(mktemp -d)
    create_backup "$BACKUP_DIR" "$VERSION_FILE" "$CHANGELOG_FILE" "$AGENTS_VERSION_FILE" "$CITATION_FILE"
    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Backup created: $BACKUP_DIR"
    else
        log_ok "Backup created: $BACKUP_DIR"
    fi

    # Update files (always update, even in dry-run, to show accurate release notes)
    log "\n${BOLD}Updating files${NC}"
    update_version_finder "$NEW_VERSION" "$VERSION_FILE"
    update_changelog "$NEW_VERSION" "$CHANGELOG_FILE" "$base_version"
    update_agents_version "$NEW_VERSION" "$AGENTS_VERSION_FILE"
    update_citation "$NEW_VERSION" "$(date +%Y-%m-%d)" "$CITATION_FILE"
    local changelog_note="Updated CHANGELOG.md"
    if is_prerelease "$NEW_VERSION"; then
        changelog_note="Left CHANGELOG.md untouched (pre-release keeps ## Unreleased)"
    fi

    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Updated VersionFinder.php to v$NEW_VERSION"
        log "[DRY-RUN] $changelog_note"
        log "[DRY-RUN] Updated resources/agents/VERSION to $NEW_VERSION"
        log "[DRY-RUN] Updated CITATION.cff to $NEW_VERSION"
    else
        log_ok "Updated VersionFinder.php"
        log_ok "$changelog_note"
        log_ok "Updated resources/agents/VERSION"
        log_ok "Updated CITATION.cff"
    fi

    # Git commit
    log "\n${BOLD}Committing changes${NC}"
    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Would: git commit -m 'chore(release): v$NEW_VERSION'"
    else
        git_commit_release "$NEW_VERSION" "$REPO_ROOT" "$VERSION_FILE" "$CHANGELOG_FILE" "$AGENTS_VERSION_FILE" "$CITATION_FILE"
        log_ok "Created release commit"
    fi

    # Build PHAR
    build_phar

    # QA smoke test against built PHAR
    log "\n${BOLD}QA smoke test${NC}"
    if [[ $SKIP_QA -eq 1 ]]; then
        log "[WARN] Skipping QA suite (--skip-qa)"
    elif [[ $SKIP_PHAR -eq 1 ]]; then
        log "[WARN] Skipping QA suite (no PHAR built)"
    elif [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Would: qa_smoke_test_phar $PHAR_OUTPUT $NEW_VERSION"
    else
        if ! qa_smoke_test_phar "$PHAR_OUTPUT" "$NEW_VERSION"; then
            log_err "Aborting release due to QA failures. Pass --skip-qa to override."
            return 1
        fi
    fi

    # Create tag
    log "\n${BOLD}Creating tag${NC}"
    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Would: git tag -a v$NEW_VERSION"
    else
        git_create_tag "$NEW_VERSION" "$REPO_ROOT"
        log_ok "Created tag v$NEW_VERSION"
    fi

    # Push
    log "\n${BOLD}Pushing to remote${NC}"
    if [[ $DRY_RUN -eq 1 ]]; then
        log "[DRY-RUN] Would: git push origin main"
        log "[DRY-RUN] Would: git push origin v$NEW_VERSION"
    else
        git_push "$NEW_VERSION" "$REPO_ROOT"
        log_ok "Pushed commit and tag"
    fi

    # GitHub release
    log "\n${BOLD}Creating GitHub release${NC}"
    if [[ $DRY_RUN -eq 1 ]]; then
        if is_prerelease "$NEW_VERSION"; then
            log "[DRY-RUN] Would: create GitHub pre-release \"$NEW_VERSION\" (tag: v$NEW_VERSION)"
        else
            log "[DRY-RUN] Would: create GitHub release \"$NEW_VERSION\" (tag: v$NEW_VERSION)"
        fi

        # Generate TL;DR if Claude is available (using pre-captured unreleased_content)
        local tldr=""
        if check_claude_installed && [[ -n "$unreleased_content" ]]; then
            log "[DRY-RUN] Generating TL;DR..."
            tldr=$(generate_tldr "$unreleased_content")
        fi

        local notes
        notes=$(build_release_notes_body "$NEW_VERSION" "$CHANGELOG_FILE" "$unreleased_content")
        local contributors
        contributors=$(get_contributors "$base_version" "$(git -C "$REPO_ROOT" rev-parse HEAD)" "$REPO_ROOT")

        # printf, not log(): log() is `echo -e`, which reads `\a` in
        # `bugs.arity\add` as a bell and stops printing at a `\c`.
        log "[DRY-RUN] Release notes:"
        [[ -n "$tldr" ]] && printf '%s\n\n' "$tldr"
        printf '%s\n\n## 👥 Contributors\n%s\n\n**Full Changelog**: https://github.com/%s/compare/v%s...v%s\n' \
            "$notes" "$contributors" "$REPO_NAME" "$base_version" "$NEW_VERSION"
        [[ $SKIP_PHAR -eq 0 ]] && log "[DRY-RUN] Would: attach PHAR"
    else
        create_github_release "$NEW_VERSION" "$CHANGELOG_FILE" "$PHAR_OUTPUT" "$SKIP_PHAR" "$base_version" "$REPO_ROOT" "$unreleased_content"
    fi

    # Done
    echo ""
    if [[ $DRY_RUN -eq 1 ]]; then
        # Restore files in dry-run mode
        restore_backup "$BACKUP_DIR" "$VERSION_FILE" "$CHANGELOG_FILE" "$AGENTS_VERSION_FILE" "$CITATION_FILE"
        cleanup_backup
        log_ok "Dry-run complete - files restored, no changes made"
    else
        cleanup_backup
        log_ok "Release v$NEW_VERSION complete!"
    fi
}

main "$@"
