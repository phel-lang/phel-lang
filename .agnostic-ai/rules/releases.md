---
name: releases
description: How a Phel release is cut, and what needs a human go.
# Claude only: these root files cannot be nested for Codex, which would load this in every session. workflow.md points Codex here.
targets: [claude]
globs:
  - CHANGELOG.md
  - tools/release*
  - .github/RELEASE.md
  - .github/workflows/announce-release.yml
  - .github/workflows/attest-release.yml
  - build/compare-phars.php
  - src/php/Shared/VersionFinder.php
  - resources/agents/VERSION
  - CITATION.cff
  - docs/stability.md
  - docs/migration/**
---

# Releases

Cut a release only with `tools/release.sh`, or the `/release` skill that wraps it. It bumps `VersionFinder.php`, `resources/agents/VERSION`, `CITATION.cff` and the CHANGELOG heading, commits `chore(release): vX.Y.Z`, builds and smoke-tests the PHAR, tags, pushes and publishes the GitHub release. Doing any of that by hand misses a step.

- Leave `## Unreleased` populated. The script moves it. Never pre-convert it to a versioned heading.
- `--dry-run` first. It previews everything and restores the files.
- The real run pushes to `main` and publishes a public release. Get an explicit human go.
- Publishing starts `attest-release.yml`, which rebuilds the PHAR from the tag and signs the released one when both hold the same. The release is done when that run is green. A red run names the files that differ.
- Name: 1-3 words about the content, `--name "Floor Raised"`. Without a terminal pass `--name`, or the script prompts.
- A pre-release (`1.0.0-rc1`) keeps `## Unreleased` and publishes as a GitHub pre-release.
- At a major (`X.0.0`), edit docs by hand first: do what each `RELEASE-STEP(X.0.0)` marker says (`grep -rn 'RELEASE-STEP(' docs/`), and check that the major's upgrade guide in `docs/migration/` covers the releases that exist. For `1.0.0` this is done.
- After a minor that is a multiple of ten (`0.60.0`) or a major ships, archive the older changelog sections in a follow-up PR, per the archive rule in `.agnostic-ai/rules/changelog.md`.

Full guide: `.github/RELEASE.md`.
