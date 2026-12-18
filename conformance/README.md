# Conformance Testing

This directory holds everything the SDK needs to run against the official
[MCP Conformance Suite](https://github.com/modelcontextprotocol/conformance).
The suite validates both server and client behaviour against the published
MCP specification; integrating it here means regressions surface in CI rather
than in user applications.

The no-shortcuts principle applies here more strictly than anywhere else in
the repository — see the section of that name below.

## One pin, every spec revision

The suite runs on a single pinned tool version (`@modelcontextprotocol/conformance`
in [`../package.json`](../package.json)) against a single baseline,
`conformance-baseline.yml`.

Since conformance `0.2.0`, one run of the tool speaks one spec revision's
wire. A run without `--spec-version` covers the latest release
(`2026-07-28`, the stateless lifecycle) plus the extension scenarios;
every earlier revision needs its own run with `--spec-version`. The SDK
speaks every revision from `2024-11-05` through `2026-07-28`, so the
runner drives each side as a **leg matrix**, one run per revision the tool
models:

| Leg          | Server                                   | Client                                   |
| ------------ | ---------------------------------------- | ---------------------------------------- |
| `2026-07-28` | `--suite all` (includes Tasks, Skills, pending) | `--suite all` (includes the auth extension profiles and Skills) |
| `2025-11-25` | `--suite all --spec-version 2025-11-25`  | `--suite all --spec-version 2025-11-25`  |
| `2025-06-18` | `--suite all --spec-version 2025-06-18`  | `--suite all --spec-version 2025-06-18`  |
| `2025-03-26` | `--suite all --spec-version 2025-03-26`  | `--suite all --spec-version 2025-03-26` (the backcompat OAuth scenarios) |

The tool has no `2024-11-05` revision. The `2026-07-28` leg runs without
`--spec-version` on purpose: a dated `--spec-version` leaves out the
extension scenarios, which sit outside the spec timeline. That is only
safe for the default `all` suite (and the client `extensions` suite).
Without a version, the tool runs a suite that has nothing at the latest
release at an older revision instead, so with any other
`CONFORMANCE_*_SUITE` the runner passes `--spec-version 2026-07-28`
explicitly and says that the suite's extension scenarios are left out.
Every leg runs
against the same baseline. The tool reports an entry as stale only when its
scenario or check actually passes, so an entry for a scenario that one leg
doesn't run never trips that leg.

The tool also ships frozen **requirement sets**
(`requirements/<revision>.yaml`): the scenarios each revision requires, as
SEP-1730 tier scoring counts them. `composer conformance-requirements` runs
the `2026-07-28` and `2025-11-25` sets on both sides. That is the same
selection `conformance tier-check --requirements 2025-11-25,2026-07-28`
scores. Only required scenarios decide the exit code; extension and
added-after-release scenarios run and are listed as not scored. This view
runs without the baseline: a baselined failure still counts against a
requirement set, and the tool prints the not-scored breakdown only when no
baseline is given.

### Authorization Server Binding in the client fixture

`everything-client.php` runs the SDK's default Authorization Server
Binding in every scenario: it binds pre-registered credentials to the
`issuer` the tool supplies in the scenario context. The tool does supply it
for `auth/pre-registration` at every revision (since our upstream PR #423).
Four extension scenarios still supply pre-registered credentials **without**
an `issuer`: `auth/client-credentials-jwt`, `auth/client-credentials-basic`,
`auth/enterprise-managed-authorization` and `auth/wif-jwt-bearer`. Under
the default binding the SDK correctly refuses those credentials. For
exactly these scenarios, listed in `UNBOUND_CREDENTIAL_SCENARIOS`, the
fixture opts into the SDK's explicit legacy option
`allowUnboundClientCredentials`, so the grant flows the scenarios are
actually about still get exercised. The gap is reported upstream. If the
tool starts supplying an `issuer` for one of them, the fixture fails that
scenario on purpose, so the entry gets removed and the default binding
takes over.

### What the suite does not cover yet

The Skills extension scenarios (`sep-2640-*`) report as passing without
testing anything. `everything-server.php` does not declare the
`io.modelcontextprotocol/skills` extension, so every server check is
SKIPPED. `everything-client.php` does not implement the client scenarios,
so they emit no checks. They can't be baselined, because the tool counts
them as passes. Read them as "not covered", not as a result. A server
fixture is possible today (see "Extensions That Add Methods" in
[`../docs/server-dev.md`](../docs/server-dev.md)). The client side waits on
the Skills helpers item in [`../ROADMAP.md`](../ROADMAP.md).

The client legs for `2025-06-18` and `2025-03-26` don't test the client
at those wire versions. The SDK client always offers its latest legacy
revision (`2025-11-25`) in `initialize`, and the tool's mock servers
accept it, so those legs run on the `2025-11-25` wire. What they do test
is the behavior of the scenarios introduced at those revisions, such as
the `2025-03-26` OAuth metadata fallback. The client stepping down to an
older version the server answers with is covered by unit tests instead
(`tests/Client/ClientSessionInitializeTest.php`). The server legs have no
such gap: there the tool offers each revision to `everything-server.php`.

## Files

| File                              | Purpose                                                                 |
| --------------------------------- | ----------------------------------------------------------------------- |
| `everything-server.php`           | Example MCP server exposing the full primitive set the suite exercises. The conformance tool is run against it. |
| `everything-client.php`           | Example MCP client driven by the conformance tool via env vars and command-line args. |
| `run-conformance.php`             | PHP driver that runs the leg matrix: starts `everything-server.php` under PHP's built-in web server for each server leg, invokes the official conformance tool, and cleans up. Also handles the client legs and the requirement-set view. |
| `conformance-baseline.yml`        | Expected-failure baseline for every leg. Tests listed here are *known* to fail today, each with a root cause. Regressions outside this list fail CI. |
| `connection-proxy.js`             | Windows only: the connection-level round-robin proxy in front of several single-worker `php -S` backends (PHP's forked `PHP_CLI_SERVER_WORKERS` mode is POSIX-only). |

The tool version is pinned in [`../package.json`](../package.json); the CI
workflow ([`../.github/workflows/conformance.yml`](../.github/workflows/conformance.yml))
installs it from there and drives it through `run-conformance.php`.

## Running locally

From the repository root:

```bash
npm install                        # installs the pinned conformance tool
composer conformance               # server + client, every leg
composer conformance-server        # server, every leg
composer conformance-client        # client, every leg
composer conformance-requirements  # tier view: the frozen 2026-07-28 and 2025-11-25 sets

# one leg only:
CONFORMANCE_SPEC_VERSION=2025-11-25 composer conformance-server

# a single scenario (at the revision the tool picks, or CONFORMANCE_SPEC_VERSION):
php conformance/run-conformance.php server tools-list
php conformance/run-conformance.php client auth/pre-registration
```

With `CONFORMANCE_SPEC_VERSION`, a single scenario runs at exactly that
revision. A scenario that doesn't apply there is reported as SKIPPED
(exit 0, the tool's own rule) rather than run at another revision.
Extension scenarios run at the latest release's wire either way.

The header of [`run-conformance.php`](run-conformance.php) lists every
environment variable (port, suites, client timeout, verbose output).

For the full test-stack context (PHPUnit, PHPStan, Inspector, real-world AI
clients), see [`../docs/testing.md`](../docs/testing.md).

## Interpreting results

The conformance tool uses the baseline to distinguish real regressions from
known limitations:

- **A previously-passing test starts failing** → regression. CI fails. Fix
  the SDK, or — in the rare case the failure is genuinely legitimate — add a
  documented entry to the baseline (see the no-shortcut rule below).
- **A test listed in the baseline starts passing** → the baseline is stale.
  Remove the entry.
- **Any other pass/fail** matches the baseline expectations and CI is happy.

Exit codes from `composer conformance` reflect this: a zero exit means "no
change" relative to the baseline, non-zero means either a new regression or a
stale entry.

## The baseline

[`conformance-baseline.yml`](conformance-baseline.yml) is the only file in
the repository where "this test is expected to fail" is encoded. Every entry
carries a reason comment. Entries name a single check
(`<scenario>:<check-id>`) wherever possible, so the checks a scenario still
passes stay enforced.

As of suite `v0.2.0`, **every scenario a revision requires passes**: the
`2026-07-28` and `2025-11-25` requirement sets are 100% scored on both the
server and the client side. The server list is empty: every server
scenario passes at every leg, including the Tasks extension and the
pending ones. The client list holds only optional extension auth profiles
that the SDK does not implement yet: DPoP (`auth/dpop`, `auth/dpop-nonce`,
SEP-1932) and Workload Identity Federation (`auth/wif-jwt-bearer`,
SEP-1933). Both are tracked in [`../ROADMAP.md`](../ROADMAP.md).

## The no-shortcut rule

The baseline is a safety net, not a hiding place.

Do not add a test to the baseline just to make CI green. The baseline is
acceptable when, and only when, *all* of the following are true:

1. The failure is in an optional or extension feature the SDK does not yet
   implement, or is partially implementing in good faith.
2. The SDK's code paths are *actually exercised* by the test — we have not
   shimmed around the SDK or returned a hard-coded response to look compliant.
3. The root cause is documented in the baseline entry in one or two
   sentences.
4. Fixing it is tracked somewhere (a roadmap item, an issue, or a comment
   that says explicitly "not pursuing").

If a test is failing because the SDK is wrong, the fix is in `src/` — not in
this YAML file. A passing score obtained by routing around the SDK is a lie
the project doesn't tell. If you're uncertain whether a particular fix
qualifies, raise it on the PR before committing it.

## Adding new scenarios

When the upstream conformance tool ships new scenarios:

1. Bump the pinned version in [`../package.json`](../package.json) and run
   `npm install`. CI reads the pin from there.
2. Check the revisions in `SPEC_VERSION_LEGS` and `REQUIREMENT_SETS` at the
   top of [`run-conformance.php`](run-conformance.php) against the new tool
   (`npx conformance list`). Make sure the version-less leg is still keyed
   by the tool's latest release, and add a leg when the tool models a new
   revision.
3. Re-run every leg. Any brand-new failures either get fixed in the SDK
   or, if they meet the four conditions above, go into the baseline with a
   reason.
4. Note the tool-version bump in [`../CHANGELOG.md`](../CHANGELOG.md) under
   `[Unreleased]`.

Bumps should be deliberate, not ad hoc: each one means re-curating the
baseline from real runs.

The tool's `--suite draft` (`--spec-version draft`) holds scenarios for
requirements newer than the latest dated release. It is empty at `0.2.0`,
so the runner has no draft leg. Add one when the next draft revision gets
scenarios.

New scenarios that exercise features we already support but reveal genuine
bugs should result in an SDK fix, not a baseline entry — that's what the
suite is for.

## Troubleshooting

- **Server scenario hangs or a port is busy**: the runner waits up to 30
  seconds for `everything-server.php` to accept connections, and refuses to
  start when port 3000 (and, on Windows, the backend ports above it) is
  taken by something else. Set `CONFORMANCE_PORT` to move the whole block.
  Don't test with a hand-started single-worker `php -S`: the `2026-07-28`
  scenarios that hold a stream open while sending a second request would
  deadlock on it.
- **Client scenarios require env vars**: the conformance tool supplies
  `MCP_CONFORMANCE_SCENARIO`, `MCP_CONFORMANCE_CONTEXT`, and the test server
  URL. If you're driving `everything-client.php` by hand, you must supply
  these yourself.
- **A scenario fails only on your machine**: check PHP extensions
  (`ext-curl`, `ext-json`, `ext-mbstring`), and check `output_buffering` is
  off. A quick `composer check` should also pass — if it doesn't, fix that
  first.

## See also

- [MCP Conformance repo](https://github.com/modelcontextprotocol/conformance)
- [SDK Integration guide](https://github.com/modelcontextprotocol/conformance/blob/main/SDK_INTEGRATION.md)
- [`../CONTRIBUTING.md`](../CONTRIBUTING.md)
- [`../docs/testing.md`](../docs/testing.md)
- [`../ROADMAP.md`](../ROADMAP.md)
