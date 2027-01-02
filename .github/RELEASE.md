# Release

Guide to creating a new release for Phel.

## Quick Start

Run the release script from the repository root:

```bash
./tools/release.sh          # Auto-increments the minor version (0.49.0 -> 0.50.0)
./tools/release.sh 0.50.0   # Or specify an explicit version
```

That's it. The script handles everything: version bumps, changelog updates, PHAR
build, QA smoke test, git tag, and GitHub release creation. Publishing the release
fires `announce-release.yml`.

For the thread that people read, see `.agnostic-ai/skills/announce/SKILL.md`:
short posts with one image each, drawn by `scripts/make-cards.mjs`.

**Always release with the script.** Doing it by hand misses steps: it is what
updates `resources/agents/VERSION` and `CITATION.cff`, moves the `## Unreleased` section itself (so
leave that section populated and never pre-convert it), and smoke-tests the PHAR
before anything is pushed. Run `--dry-run` first; the real run pushes to `main`
and publishes publicly.

## Prerequisites

Before releasing, ensure you have:

- GitHub CLI (`gh`) installed and authenticated: `gh auth login`
- Clean git working directory (no uncommitted changes)
- On the `main` branch
- Content in the "Unreleased" section of CHANGELOG.md

## Release Script Options

```bash
# Standard release
./tools/release.sh 0.50.0

# Preview everything, restore the files, no side effects
./tools/release.sh --dry-run 0.50.0

# Skip the confirmation prompt (CI automation)
./tools/release.sh --force 0.50.0

# Skip the PHAR build (also skips the QA smoke test that runs against it)
./tools/release.sh --skip-phar 0.50.0

# Build the PHAR but skip the QA suite
./tools/release.sh --skip-qa 0.50.0
```

### When It Fails

- Before the push: the script takes its commit and tag back and restores the
  files. Fix the fault and run the same command again.
- After the push: it changes nothing and prints the commands that finish the
  release.

### What the Script Does

1. Validates version format (`X.Y.Z`, or `X.Y.Z-rc1` for a pre-release) and
   ensures it outranks the last release tag (pre-release tags left out), and
   any pre-release of the same version in `VersionFinder`. So `0.54.0` may
   follow `1.0.0-rc2`, while `1.0.0-rc1` may not follow `1.0.0-rc2`
2. Runs pre-flight checks (gh CLI, on `main`, in sync with `origin/main`, clean
   tree, `## Unreleased` still populated, tag absent, network)
3. Updates `LATEST_VERSION` in [VersionFinder.php](../src/php/Shared/VersionFinder.php)
4. Updates [CHANGELOG.md](../CHANGELOG.md) (moves Unreleased to a versioned
   section and opens a fresh empty one)
5. Updates [resources/agents/VERSION](../resources/agents/VERSION) (targeted
   phel-lang release for agent docs/tests) and the `version` and
   `date-released` of [CITATION.cff](../CITATION.cff)
6. Commits changes with `chore(release): vX.Y.Z`
7. Builds the PHAR with `OFFICIAL_RELEASE=true` and QA-smoke-tests it
8. Creates the git tag
9. Pushes commit and tag to `main`
10. Creates the GitHub release with notes, contributors and the PHAR attached,
    which fires `announce-release.yml`. The compare link, the contributor
    list (GitHub logins from the compare API) and the CHANGELOG heading all
    start at the last release tag, because the notes cover every change since
    then, RCs included

Publishing also starts `attest-release.yml`. It rebuilds the PHAR from the tag,
with the Composer that the released one names, and signs the released one when
both hold the same. A red run names the files that differ. Once it is green,
`gh attestation verify phel.phar -R phel-lang/phel-lang` accepts the download.

A pre-release (`tools/release.sh 1.0.0-rc1`) differs in three ways: step 4 is
skipped so `## Unreleased` stays where it is, the notes come from that section
as it stands, and step 10 publishes with `--prerelease` and skips the
announcement draft.

---

## What the script does not do at a major

No tooling updates the normative docs. Before tagging `X.0.0`, do both by hand:

| Document | Step |
|---|---|
| Any doc with a `RELEASE-STEP(X.0.0)` marker | Do what the marker says. `grep -rn 'RELEASE-STEP(' docs/` finds every marker. |
| The upgrade guide for the major in [docs/migration/](../docs/migration/) | Check the release range it claims to cover still matches the releases that exist. |

For `1.0.0` both were done in #4005: `docs/stability.md` lost its "target" paragraph, and no marker is left.

---

## Ecosystem

Packagist serves tags, not branches, so a library is only usable on a new
release once it is tagged. Background: [#3535](https://github.com/phel-lang/phel-lang/issues/3535).

### Before an RC or a stable major

- [ ] VS Code extension column fix released: [phel-vs-code-extension#153](https://github.com/phel-lang/phel-vs-code-extension/issues/153). Since [#3625](https://github.com/phel-lang/phel-lang/pull/3625) the CLI reports 1-based columns.
- [ ] Site fixes merged in [phel-lang.org](https://github.com/phel-lang/phel-lang.org): error reference entries, RC version parsing, RC lock display (list in #3535).

### For an RC (`1.0.0-rc3`)

- [ ] Release with `tools/release.sh`.
- [ ] The `attest-release` run is green, and `gh attestation verify` accepts the released PHAR.
- [ ] `tools/upgrade-ecosystem.sh --dry-run --version=1.0.0-rc3`, then the same with `--yes`. The constraint becomes `^1.0.0-rc3`.
- [ ] Each PR branch passes on the RC. Any `minimum-stability: RC` stays on the PR branch only.
- [ ] Leave the PRs open. Do not tag libraries on an RC.

### For a stable major (`1.0.0`)

- [ ] Hand edits from "What the script does not do at a major", then `tools/release.sh`.
- [ ] The `attest-release` run is green, and `gh attestation verify` accepts the released PHAR.
- [ ] Once Packagist lists the release: `tools/upgrade-ecosystem.sh --version=1.0.0 --yes`. The constraint becomes `^1.0`, with no stability keys.
- [ ] Merge each PR once green, and tag each library within the hour:

| Library | How to tag |
|---|---|
| phel-log, phel-sql, phel-pdo | `./release.sh --dry-run <version>`, then without `--dry-run`. Pass the version: phel-sql bumps the minor by default, phel-pdo the patch. |
| cli-skeleton, web-skeleton | No script. Tag `v1.0.0` and publish a GitHub release by hand, so `composer create-project` works without a stability flag. web-skeleton has a lock file: run `composer update phel-lang/phel-lang -W` first, or new projects start on the version before. |
| setup-phel-action | Only when the PHP minimum rose: change the default, tag it, and move `v1` to that tag. |

- [ ] For every library, `composer require phel-lang/phel-lang:^1.0 phel-lang/<lib>` resolves the new tag in an empty project.
- [ ] `composer create-project phel-lang/<skeleton> x` exits 0 and installs 1.0.0, for cli-skeleton and web-skeleton.
- [ ] IntelliJ plugin: refresh the completion registry (`update-registry` command in [phel-intellij-plugin](https://github.com/phel-lang/phel-intellij-plugin)).
- [ ] VS Code extension: regenerate the bundled core docs (`scripts/regen-core-docs.cjs`).
- [ ] Site at 1.0.0: flip the pre-1.0 copy in `content/_index.md`, the FAQ, the stability page and `PRODUCT.md`, and add a `## 1.0` section to the upgrading page.
- [ ] nixpkgs: the update bot bumps `phel` after the tag. Check `nix run nixpkgs#phel -- --version` once nixpkgs-unstable has it.

---

## Manual Release

Only when the script itself is broken. It is the supported path, and every step
below is a step the script already performs.

### Step 1: Update Version Files

Update the constant in [VersionFinder.php](../src/php/Shared/VersionFinder.php).
Note the `v` prefix:

```php
public const string LATEST_VERSION = 'v0.50.0';
```

### Step 2: Update Changelog

In [CHANGELOG.md](../CHANGELOG.md), rename the "Unreleased" section to the new version with today's date:

```markdown
## [0.50.0] - 2026-08-01
```

Add a new empty "Unreleased" section at the top.

### Step 3: Update resources/agents/VERSION

```bash
echo "0.50.0" > resources/agents/VERSION
```

Tracked by `composer test-agents`, which runs the bundled example projects
against that release. Set `version: 0.50.0` and `date-released` to today in
`CITATION.cff` as well.

### Step 4: Commit and Push

```bash
git add src/php/Shared/VersionFinder.php CHANGELOG.md resources/agents/VERSION CITATION.cff
git commit -m "chore(release): v0.50.0"
git push origin main
```

### Step 5: Build the PHAR

Build the PHAR with the official release flag:

```bash
OFFICIAL_RELEASE=true ./build/phar.sh
```

This creates `build/out/phel.phar`.

### Step 6: Create GitHub Release

1. Go to [Releases > New Release](https://github.com/phel-lang/phel-lang/releases/new)
2. Click "Choose a tag" and create a new tag `v0.50.0` from `main`
3. Set the release title (e.g., "v0.50.0")
4. Copy the changelog section for this version into the description
5. Attach the `build/out/phel.phar` file
6. Click "Publish release"
