# Architecture Decision Records

Why the repository is shaped this way. Code says what, `../internals/` says how.

A **decision** is immutable: changing one means a new ADR superseding the old.
The prose around it is not. Correcting a fact a record asserts about the code (a
renamed test, a count, a moved path) is an edit, not a new record: minting an ADR
for a rename is a cost nobody pays, and the records that went stale here went
stale exactly that way. See [Editing](#editing).

## Index

| # | Title | Status |
|---|---|---|
| [0001](0001-record-architecture-decisions.md) | Record architecture decisions | Accepted |
| [0002](0002-compile-to-php-source.md) | Compile to PHP source, not a bytecode VM | Accepted |
| [0003](0003-modules-talk-through-facades.md) | Modules talk to each other through facades only | Accepted |
| [0004](0004-accept-four-module-cycles.md) | Accept four module cycles and pin them | Accepted |
| [0005](0005-public-php-api-by-rule-and-snapshot.md) | Define the public PHP API by rule, gate it by snapshot | Superseded by 0021 |
| [0006](0006-one-opt-in-deprecation-channel.md) | One opt-in channel for compiler deprecations | Amended by 0014, 0017 |
| [0007](0007-clojure-style-interop-is-the-source-spelling.md) | Clojure-style interop is the source spelling | Amended by 0018 |
| [0008](0008-dot-namespace-separator.md) | The namespace separator is `.`, and `\` still parses | Accepted |
| [0009](0009-stdlib-in-phel-precompiled-in-the-phar.md) | Write the standard library in Phel, ship it precompiled | Accepted |
| [0010](0010-static-analysis-covers-src-only.md) | Static analysis covers `src/` only | Accepted |
| [0011](0011-persistent-collections-in-php.md) | Persistent collections implemented in PHP | Accepted |
| [0012](0012-non-hygienic-macros-with-auto-gensym.md) | Non-hygienic macros with auto-gensym | Accepted |
| [0013](0013-static-property-spelling.md) | A static property is `$prop` to read and a plain name to assign | Accepted |
| [0014](0014-announce-the-separator-deprecation.md) | The `\` separator deprecation announces by default | Accepted |
| [0015](0015-a-php-class-is-named-with-dots.md) | A PHP class is named with dots and no leading marker | Accepted |
| [0016](0016-a-bare-all-caps-host-name-reads-by-position.md) | A bare all-caps host name reads by position, not by probing | Accepted |
| [0017](0017-a-diagnostic-renders-itself-on-stderr.md) | A compiler diagnostic renders itself on stderr | Accepted |
| [0018](0018-superseded-forms-are-rejected-as-source.md) | A superseded form is rejected as source and kept as the target | Accepted |
| [0019](0019-with-meta-returns-a-copy.md) | `withMeta` returns a copy | Accepted |
| [0020](0020-build-artifacts-require-the-generating-version.md) | Build artifacts require the generating Phel version | Accepted |
| [0021](0021-public-embedding-types-and-internal-tooling.md) | Expose embedding types and exclude internal tooling | Accepted |
| [0022](0022-the-cli-machine-surface-is-under-semver.md) | The CLI's machine surface is under semver, its human text is not | Accepted |
| [0023](0023-build-source-paths-follow-the-artifact.md) | Build source paths follow the artifact | Accepted |
| [0024](0024-mcp-evaluates-in-a-child-process-and-keeps-no-session.md) | The MCP server evaluates in a child process and keeps no session | Accepted |
| [0025](0025-a-regex-is-a-string-until-2.0.md) | A regex is a string in 1.x and gets a type of its own in 2.0 | Accepted |
| [0026](0026-phel-format-keeps-its-layout-until-2.0.md) | `phel format` keeps its layout in 1.x and indents bodies like Clojure in 2.0 | Accepted |

Statuses: **Proposed**, **Accepted**, **Amended by NNNN** (in force, narrowed by a
later record), **Superseded by NNNN**, **Deprecated** (in force, being unwound).

## When to write one

All three must hold:

1. Somebody will ask "why is it like this?" in a year and the code does not say.
2. Reversing it costs more than a pull request.
3. A reasonable contributor would otherwise "fix" it.

Not an ADR: bug fixes, behaviour-preserving refactors, conventions (those live in
`.agnostic-ai/rules/`), anything a failing test explains.

## Writing one

`cp docs/adr/template.md docs/adr/00NN-short-kebab-title.md`. Next free number,
never reused. Title is a claim. Add the index row. Ship it in the pull request that
makes the decision.

Records marked **recorded retroactively** predate this process and cite the pull
request or issue where the argument happened.

## Superseding

New ADR carries `Supersedes: NNNN`. Old one gets `Superseded by NNNN` and a link.
Update the index.

## Amending

A record that **narrows** an earlier one rather than replacing it carries
`Amends: NNNN`, and the earlier one gets `Amended by NNNN` with a link. Both stay
in force, so a reader of the earlier record cannot come away with a rule that no
longer holds: ADR 0006 says a user who never passes `--warn-deprecations` sees no
deprecation, which stopped being true when 0014 made one announce by default.

## Editing

Three edits an accepted record takes, and nothing else:

1. The `Superseded by` / `Amended by` line above.
2. A fact about the code it asserts and the code no longer honours: a test that
   was renamed or moved, a count, a path. Fix it in place and say what it is now.
   The decision and its reasoning stay untouched; if those are what changed, it
   is a new record.
3. A broken link.

Rewriting the argument, softening a consequence, or adding a rationale the
decision did not have at the time is not an edit. That is a new record.

## See also

[Stability policy](../stability.md) · [Spec](../spec/README.md) ·
[Internals](../internals/README.md) · `.agnostic-ai/rules/module-<name>.md`
