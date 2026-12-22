#!/usr/bin/env bash
set -euo pipefail

# Build Phel PHAR archive
# Optional environment variables:
#   OFFICIAL_RELEASE=1  - Build an official release (no beta flag)
#   SKIP_CACHE=1        - Skip vendor cache and rebuild dependencies fresh
#   SOURCE_DATE_EPOCH   - Archive timestamp (defaults to the HEAD commit time)
# Usage: OFFICIAL_RELEASE=true build/phar.sh

# ============================================================================
# Configuration
# ============================================================================
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(dirname "$SCRIPT_DIR")"
WORK_DIR="$SCRIPT_DIR/workdir"
CACHE_DIR="$SCRIPT_DIR/.phar-cache"
VENDOR_CACHE_DIR="$CACHE_DIR/vendor"
LOCK_FILE_CACHE="$CACHE_DIR/composer.lock"
ROOT_VERSION_CACHE="$CACHE_DIR/root-version"
OUTPUT_DIR="$SCRIPT_DIR/out"
PHAR_FILE="$OUTPUT_DIR/phel.phar"
BUILD_SCRIPT="$SCRIPT_DIR/build-phar.php"

# Environment variable defaults
SKIP_CACHE="${SKIP_CACHE:-0}"
OFFICIAL_RELEASE="${OFFICIAL_RELEASE:-}"

# ============================================================================
# Error Handling
# ============================================================================
error() {
    # shellcheck disable=SC2145
    echo "Error: $@" >&2
    exit 1
}

# ============================================================================
# Validation Functions
# ============================================================================
check_command() {
    local cmd="$1"
    if ! command -v "$cmd" &>/dev/null; then
        error "Required command '$cmd' not found. Please install it and try again."
    fi
}

check_file() {
    local file="$1"
    if [[ ! -f "$file" ]]; then
        error "Required file not found: $file"
    fi
}

check_dir() {
    local dir="$1"
    if [[ ! -d "$dir" ]]; then
        error "Required directory not found: $dir"
    fi
}

# ============================================================================
# Cleanup & Error Handling
# ============================================================================
cleanup() {
    local exit_code=$?
    if [[ $exit_code -ne 0 ]] && [[ -d "$WORK_DIR" ]]; then
        printf 'Removing PHAR workdir: %s\n' "$WORK_DIR"
        rm -rf "$WORK_DIR"
    fi
}

trap cleanup EXIT

# ============================================================================
# Prerequisites Check
# ============================================================================
check_command "php"
check_command "composer"
check_command "rsync"
check_command "git"
check_file "$BUILD_SCRIPT"
check_dir "$REPO_ROOT"

# Validate PHP version against the project minimum declared in composer.json
php_version=$(php -r 'echo version_compare(PHP_VERSION, "8.6", ">=") ? "OK" : "FAIL";')
if [[ "$php_version" != "OK" ]]; then
    error "PHP 8.6 or higher is required"
fi

# ============================================================================
# Cleanup & Setup
# ============================================================================
SOURCE_DATE_EPOCH="${SOURCE_DATE_EPOCH:-$(git -C "$REPO_ROOT" log -1 --format=%ct)}"
export SOURCE_DATE_EPOCH

# Composer otherwise reads the root package version and commit from git, so the
# root entry of vendor/composer/installed.php would differ between a branch, a
# tag checkout and a detached HEAD of the same commit. A release pins it, which
# also writes `'reference' => null`. Other builds keep the git commit, which
# `--version` prints as the `-beta#<hash>` suffix.
ROOT_VERSION=""
case "$(printf '%s' "$OFFICIAL_RELEASE" | tr '[:upper:]' '[:lower:]')" in
    1|true|yes)
        VERSION_FINDER="$REPO_ROOT/src/php/Shared/VersionFinder.php"
        check_file "$VERSION_FINDER"
        ROOT_VERSION=$(php -r 'require $argv[1]; echo Phel\Shared\VersionFinder::LATEST_VERSION;' "$VERSION_FINDER") \
            || error "Cannot read VersionFinder::LATEST_VERSION"
        export COMPOSER_ROOT_VERSION="$ROOT_VERSION"
        ;;
esac

if [[ -d "$WORK_DIR" ]]; then
    printf 'Removing PHAR workdir: %s\n' "$WORK_DIR"
    rm -rf "$WORK_DIR"
fi
[[ -f "$PHAR_FILE" ]] && rm -f "$PHAR_FILE"

mkdir -p "$WORK_DIR" "$CACHE_DIR" "$OUTPUT_DIR"

# ============================================================================
# Sync Project Files
# ============================================================================
git -C "$REPO_ROOT" ls-files -z | rsync -a --files-from=- --from0 "$REPO_ROOT/" "$WORK_DIR/" \
  --include='resources/' \
  --include='resources/agents/' \
  --exclude='resources/agents/examples/*/vendor/' \
  --exclude='resources/agents/examples/*/.phel/' \
  --include='resources/agents/***' \
  --exclude='.git' \
  --exclude='.github' \
  --exclude='.idea' \
  --exclude='.vscode' \
  --exclude='.claude' \
  --exclude='.codex' \
  --exclude='.agents' \
  --exclude='.phpbench' \
  --exclude='.phpunit.cache' \
  --exclude='/.phel/' \
  --exclude='/.phel-cache' \
  --exclude='docs' \
  --exclude='tests' \
  --exclude='docker' \
  --exclude='data' \
  --exclude='vendor' \
  --exclude='build' \
  --exclude='tools' \
  --exclude='examples' \
  --exclude='fixtures' \
  --exclude='out' \
  --exclude='local' \
  --exclude='node_modules' \
  --exclude='var' \
  --delete

# ============================================================================
# Dependency Management with Caching
# ============================================================================
pushd "$WORK_DIR" >/dev/null

# Composer must index the same dependency files that go into the archive.
php "$BUILD_SCRIPT" "$REPO_ROOT" --composer-config > composer.json

VENDOR_CACHE_VALID=0
if [[ $SKIP_CACHE -eq 0 ]] && [[ -d "$VENDOR_CACHE_DIR" ]] && [[ -f "$LOCK_FILE_CACHE" ]]; then
    # installed.php in the cache records the root version, so a version bump
    # must refill the cache even when composer.lock is unchanged.
    if cmp -s composer.lock "$LOCK_FILE_CACHE" 2>/dev/null \
        && [[ "$(cat "$ROOT_VERSION_CACHE" 2>/dev/null)" == "$ROOT_VERSION" ]]; then
        cp -a "$VENDOR_CACHE_DIR" ./vendor
        VENDOR_CACHE_VALID=1
    fi
fi

if [[ $VENDOR_CACHE_VALID -eq 0 ]]; then
    if ! composer install \
        --no-dev \
        --no-interaction \
        --prefer-dist \
        --no-progress \
        --classmap-authoritative \
        --no-scripts; then
        error "Composer install failed"
    fi

    printf 'Removing PHAR vendor cache: %s\n' "$VENDOR_CACHE_DIR"
    rm -rf "$VENDOR_CACHE_DIR"
    rm -f "$ROOT_VERSION_CACHE"
    cp -a ./vendor "$VENDOR_CACHE_DIR"
    cp composer.lock "$LOCK_FILE_CACHE"
    printf '%s' "$ROOT_VERSION" > "$ROOT_VERSION_CACHE"
else
    # Vendor cache is keyed on composer.lock only, but the classmap-authoritative
    # autoloader indexes project sources too. Regenerate the autoloader so new or
    # renamed classes under src/ are picked up even when dependencies are cached.
    if ! composer dump-autoload \
        --no-dev \
        --no-interaction \
        --classmap-authoritative \
        --no-scripts; then
        error "Composer dump-autoload failed"
    fi
fi

if [[ ! -d "./vendor" ]]; then
    error "Vendor directory not found after dependency installation"
fi

# ============================================================================
# Build PHAR Archive
# ============================================================================
PHAR_COMPOSER_VERSION=$(composer --version --no-ansi | sed -n 's/^Composer version \([^ ]*\).*/\1/p')
export OFFICIAL_RELEASE SCRIPT_DIR PHAR_COMPOSER_VERSION

if ! php -d phar.readonly=0 "$BUILD_SCRIPT" "$WORK_DIR"; then
    error "PHAR build failed"
fi

if [[ ! -f "$WORK_DIR/phel.phar" ]]; then
    error "PHAR file was not created by build script"
fi

popd >/dev/null

mv "$WORK_DIR/phel.phar" "$PHAR_FILE"
printf 'Removing PHAR workdir: %s\n' "$WORK_DIR"
rm -rf "$WORK_DIR"

if [[ ! -x "$PHAR_FILE" ]]; then
    error "PHAR file is not executable"
fi

echo ""
echo "📍  Final Location:   $PHAR_FILE"
