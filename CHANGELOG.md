# Changelog

All notable changes to this project are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).
Patch releases (`v2.0.X`) carry non-breaking bug fixes and minor features;
minor releases (`v2.X`) carry breaking changes, major features, and expanded
MCP protocol version support; a major release (`v3`) will align with a
corresponding `v3` in the wider MCP SDK ecosystem. See
[CONTRIBUTING.md](CONTRIBUTING.md) for the full versioning policy.

This file was introduced during the v1.7.x series. Structured entries below cover
**v1.6.0 and later**; earlier releases can be reviewed via the
[Git tag history](https://github.com/logiscape/mcp-sdk-php/tags).

## [Unreleased]

## [2.0.7]

### Security

- **`HttpServerRunner` no longer hands one client's session to the next**
  ([GHSA-qw5q-vqx9-2p99](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-qw5q-vqx9-2p99)).
  When a single runner served several requests (FrankenPHP, RoadRunner,
  Swoole, or a custom loop around `handleRequest()`), a legacy client's
  `initialize` reused the MCP session object of the previous client,
  including its pending elicitation and sampling requests. The new client
  could answer them and receive the previous client's tool result. A request
  without saved session state now always starts a new session.
  `McpServer::runHttp()` builds a runner per request and was not affected.
- **The legacy OAuth fallback no longer trusts the endpoints next to a
  claimed issuer**
  ([GHSA-qvpc-qhxj-7hc6](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-qvpc-qhxj-7hc6)).
  With `enableLegacyOAuthFallback` on (it is off by default), the
  authorization server metadata comes from the MCP server's own origin. A
  malicious MCP server could name a genuine issuer next to its own
  `token_endpoint`. It then passed the issuer binding check and received the
  secret of pre-registered credentials, or, for clients using a client ID
  metadata document or dynamic registration, the authorization code and PKCE
  verifier. When the metadata names an issuer outside the MCP server's
  origin, the endpoints are now read from that issuer's own metadata, and
  the flow stops if that fails.
  - Compatibility: a legacy server that runs its own OAuth endpoints but
    names an external issuer no longer works through the fallback. Servers
    whose issuer is on their own origin, and servers that publish no
    metadata, are unaffected.
- **A token refresh no longer crosses to another issuer.** When a legacy
  server's metadata changed to name a different issuer, the first refresh
  was refused, but a second one in the same process used the cached metadata
  without checking its issuer, and sent the refresh token and client
  credentials to the endpoints in it. The same could happen on a first
  refresh when one `OAuthClient` served several resources and an earlier
  legacy login had failed. Every refresh now checks the issuer. Only clients
  with `enableLegacyOAuthFallback` on were affected.

Both advisories reported, with fixes, by Iefken.

## [2.0.6]

### Changed

- Static analysis moves to PHPStan 2: the `phpstan/phpstan` development
  dependency goes from `^1.10` to `^2.4`, since the 1.12 line no longer
  receives fixes. `phpstan.neon` adds `treatPhpDocTypesAsCertain: false`.
  The SDK checks its inputs at runtime (an `@param Tool[]` array is still
  validated element by element), and PHPStan 2 would otherwise report those
  checks as redundant. PHPStan 2 also found 18 checks in `src/` that really
  were redundant: null checks on values that cannot be null, a nullsafe
  `?->` on the left of `??`, duplicated conditions, and an unreachable
  `throw` in the stdio client transport. They are removed with no change in
  behavior. The analysis level stays at 6. This is a development dependency
  only, so nothing changes for applications that install the SDK.
- Conformance testing moves to the stable conformance tool `0.2.0`
  (published 2026-12-17), which merges the upstream stable and draft
  tracks. One pin replaces the `0.1.16` stable pin and the
  `0.2.0-alpha.12` draft alias, and one baseline
  (`conformance/conformance-baseline.yml`) replaces the two per-track
  baselines. One run of the `0.2.0` tool speaks one spec revision's wire,
  so `composer conformance` now runs the server and client suites once per
  revision: `2026-07-28` (including the Tasks, Skills and auth extension
  scenarios), `2025-11-25`, `2025-06-18` and `2025-03-26`. The client
  legs below `2025-11-25` still run on the `2025-11-25` wire, because the
  SDK client always offers its latest legacy revision. They test those
  revisions' scenarios, not the older wire (see `conformance/README.md`).
  `CONFORMANCE_SPEC_VERSION` selects one revision. The new
  `composer conformance-requirements` runs the tool's frozen `2026-07-28`
  and `2025-11-25` requirement sets, the scenarios SEP-1730 tier scoring
  counts; both are 100% scored on the server and client side. The
  `conformance-draft*` composer scripts are removed: the tool's draft
  suite is empty at `0.2.0`. CI runs every revision through the project
  runner.
- Conformance baseline: the server list stays empty. The client list holds
  per-check entries for the DPoP (`auth/dpop`, `auth/dpop-nonce`,
  SEP-1932) and Workload Identity Federation (`auth/wif-jwt-bearer`,
  SEP-1933) extension scenarios, which run for the first time and which
  the SDK does not implement (tracked in ROADMAP.md).
- Conformance harness: `conformance/everything-client.php` handles the
  scenario renamed in `0.2.0` (`auth/cross-app-access-complete-flow` is now
  `auth/enterprise-managed-authorization`). It now runs the SDK's default
  Authorization Server Binding in every scenario. The `--track` switch is
  gone, and `allowUnboundClientCredentials` is opted into only for the four
  extension scenarios whose context still carries no `issuer`. The fixture
  fails such a scenario on purpose once the tool starts supplying one.
  `conformance/everything-server.php` adds the `test_reconnection` tool
  that `server-sse-polling` (SEP-1699) calls. That scenario now runs, since
  the server legs use the `all` suite, and the SDK delivers the result on
  the originating SSE stream.

### Fixed

- HTTP client, legacy sessions: `connect()` now waits briefly for the
  server to answer the standalone GET SSE stream before it returns: up to
  2 seconds, or the connection timeout if that is shorter. Before, the
  first request after `connect()` could reach the server before the GET
  did. A server may send server-initiated requests (such as
  `elicitation/create`) on that stream as soon as that request arrives,
  and a server without an event store drops anything sent before the
  stream exists. The request was then lost and the call waited until it
  timed out. The answer is the server's final response headers: a
  proxy's tunnel (`CONNECT`) response does not count, and a decline such
  as `405` is recognised as soon as its headers arrive. An
  authentication challenge (`401`, or `407` from a proxy) is left for
  cURL to retry with any configured credentials first. If the server
  does not answer in time, `connect()` carries on as before. This was
  the cause of the intermittent
  `elicitation-sep1034-client-defaults` conformance failure on CI, where
  19 client scenarios run in parallel.

## [2.0.5]

### Added

- Server: a handler registered with `Server::registerHandler()` for a
  method outside the protocol's built-in set, such as an extension method,
  is now called, on both protocol eras. Before, the session answered every
  such request with `-32601 Method not found` before looking for a
  handler, so a server could not implement an extension that adds methods,
  like the Skills extension's `skills/list` and `skills/get` (SEP-2640)
  ([#69](https://github.com/logiscape/mcp-sdk-php/issues/69)). The handler
  receives the request's params with every field (`$params->uri`) and
  returns a `Result` with the fields it sets. A method with no registered
  handler is still answered with `-32601`. Notification handlers registered
  with `registerNotificationHandler()` for extension notifications are
  called the same way. See "Extensions That Add Methods" in
  `docs/server-dev.md`.

### Fixed

- Server: a notification with an unknown method, missing params or a field
  of the wrong type (an array `progressToken`) no longer ends the server.
  The exception from building it escaped the session, so one such
  notification from a client (for example from an extension, or from a
  newer revision) ended a stdio server. JSON-RPC never answers a
  notification, so it is now dropped with a logged warning. A request
  with a field of the wrong type (a `tools/call` whose `name` is not a
  string) is now answered with `-32602 Invalid params`; its `TypeError`
  also ended a stdio server.
- Client: a server notification the client cannot build or validate (an
  unknown method, missing params, a field of the wrong type) no longer
  throws from the call the application is waiting on; it is dropped. On a
  legacy session, a server request with an unknown method is now answered
  with `-32601 Method not found`, and one with invalid params with
  `-32602`, instead of throwing from the pending call. An exception from
  the application's own `onRequest()`/`onNotification()` handler still
  reaches the application as before.
- Client: a `2026-07-28` client no longer answers server requests. In that
  revision servers do not send JSON-RPC requests (server-to-client
  interactions come back inside the result as input requests), and a
  client must not send JSON-RPC responses. A request arriving anyway on a
  modern session, or while the `server/discover` probe is waiting, is now
  dropped with a logged warning. Before, the client answered it: a `ping`
  with `{}`, a request with an `onRequest()`, `onElicit()`, `onSampling()`
  or `onListRoots()` handler with that handler's result. Legacy sessions
  answer server requests as before.
- Client: the stdio transport now receives a server message that arrives
  in several reads. It reads the server's stdout without blocking, so
  `fgets()` also returns the part of a line that has arrived so far;
  `receive()` dropped that part between calls and decoded whatever ended
  with `}` or `]`, so a large response (a tool result of 500 KB or more in
  a local run) failed with a `JsonException`. Messages are now split on
  the newline, as the stdio transport defines them.
- Client: a stdio server line that is JSON but not an object (`null`,
  `42`), an `id` that is not a string or an integer, a `method` that is
  not a string, a response or error without an `id`, an `error` that is
  not an object with an integer `code` and a string `message`, and
  `params` that is a string, number or boolean are now refused with an
  `InvalidArgumentException` from `receive()`. They ended the client with
  a `TypeError`.
- Server: `StdioServerTransport` now waits for the newline of a message
  that arrives in several reads. stdin is non-blocking, so `fgets()`
  returns whatever has arrived; a message larger than the pipe buffer
  (for example a tool call with a large argument) was decoded in parts,
  and the parse error of the first part ended the server process. A last
  message without a trailing newline is still read at EOF.
- Server: a line on stdin that is not a valid JSON-RPC message no longer
  ends the server; it reads on. `StdioServerTransport::readMessage()` used
  to throw `McpError` or a `TypeError`, which nothing in the stdio session
  loop caught, so one bad line from the client ended the server. An
  invalid request is answered with a JSON-RPC error: `-32700` when the
  line is not JSON, otherwise `-32600` with the request's `id` when it has
  one. That covers an `id` that is not a string or an integer, a `method`
  that is not a string or is empty, and a field of the wrong type such as
  a non-object `_meta`; valid JSON that failed validation used to get
  `-32700`. A response or notification that is invalid (for example an
  error with a `null` id or a string `code`) is dropped without an
  answer, as JSON-RPC never answers either. Blank lines are skipped.
- Client: `LoopbackCallbackHandler` with an auto-selected port (the
  default) now puts its port in the authorization URL. `OAuthClient`
  encodes the `{PORT}` placeholder of the redirect URI as `%7BPORT%7D`,
  which the handler did not match, so the authorization request carried
  the placeholder, unlike the token request. A handler used for a second
  authorization (for example a retry after a timeout) also named the
  first attempt's port while listening on a new one: its
  `getRedirectUri()` now always returns the placeholder in auto-port
  mode, and `getActualRedirectUri()` gives the port of the last
  attempt. The handler's `timeout` now
  also bounds the whole wait for the callback: on Windows the wait for
  the browser's connection never ended, and on every platform a
  connection that sent its request slowly, a byte at a time, kept the
  handler waiting past the timeout.
- Server: a token without the required scope (`required_scope`) now gets
  `403` with the `insufficient_scope` challenge when the server runs
  under a web server (`McpServer::run()`/`runHttp()` with the default
  `NativePhpIo`). PHP's `header()` sets the status to `401` whenever a
  `WWW-Authenticate` header is sent, and `HttpServerRunner` set the status
  before the headers, so the client received `401` and could not tell
  that it needed more scope, not a new token. The runner now sends the
  status last.

## [2.0.4]

### Security

- **The web client refuses cross-site browser requests, and no longer follows
  or links non-web URLs from an MCP server**
  ([GHSA-7j7g-rmhv-mp4w](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-7j7g-rmhv-mp4w)).
  - Any web page the developer visited while the web client (`webclient/`)
    was running could make their browser POST to `api/connect.php` and start
    a stdio command of its choosing as the PHP user: a `text/plain` request
    needs no CORS preflight, and no session was required. The JSON endpoints
    (`api/connect.php`, `api/execute.php`, `api/complete.php`) now answer
    `403` to a browser request sent on behalf of another site
    (`Sec-Fetch-Site` other than `same-origin` or `none`, or, for browsers
    without it, an `Origin` whose scheme, host or port differs from the
    request's; the scheme honours `X-Forwarded-Proto` from a TLS-terminating
    proxy). The web client's own pages and non-browser clients, which send
    neither header, are unaffected.
  - A malicious MCP server could set its `authorization_endpoint` to a
    `javascript:` URL, which the web client navigated to, running script in
    its page. 2.0.3 already rejects such metadata during discovery
    ([GHSA-jgrx-28x5-cw94](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-jgrx-28x5-cw94));
    `OAuthClient` now also refuses to build an authorization URL from an
    `authorization_endpoint` that is not an absolute http(s) URL, throwing an
    `OAuthException` before any callback handler sees it, and the web client
    only navigates to, or links, `http`/`https` URLs from a server (the OAuth
    redirect and the URL-mode elicitation link).

Reported, with fixes, by Iefken.

## [2.0.3]

### Security

- **`JwtTokenValidator` no longer re-fetches the JWKS without end for an
  unknown `kid`**
  ([GHSA-c22h-r2qm-v786](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-c22h-r2qm-v786)).
  With RS256 and `jwksUri`, a token whose `kid` was not in the key set made
  the validator refresh the JWKS and retry indefinitely. The lookup runs
  before the signature check, so any unauthenticated request could keep a
  PHP worker fetching the JWKS until a limit stopped it. A `kid` missing
  from a cached set now causes one refresh (key rotation still works); a
  `kid` missing from a set fetched in the same call causes none.
- **`required_scope` is now enforced by exact scope match**
  ([GHSA-378r-535v-xrp7](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-378r-535v-xrp7)).
  The HTTP server checked the token's `scope` claim with a substring
  search, so a token scoped `admin:read`, `readonly-admin`, `notadmin` or
  `sysadmin` satisfied `required_scope: 'admin'`. Scopes are now compared as
  whole space-delimited tokens (array-valued `scope` claims are also
  accepted), and a `required_scope` listing several space-separated scopes
  — or given as an array of strings — requires all of them. Any other
  `required_scope` value (for example `true`, a number, or an array with a
  non-string entry) is now rejected with an `InvalidArgumentException` when
  the transport is configured, instead of being interpreted as a substring.
- **The OAuth client only follows and opens `http`/`https` URLs**
  ([GHSA-jgrx-28x5-cw94](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-jgrx-28x5-cw94)).
  Authorization-server metadata from a malicious MCP server or
  authorization server could set `authorization_endpoint` to an `ssh:`,
  `smb:`, `file:` or custom-scheme URI, which `LoopbackCallbackHandler`
  handed to `open`/`xdg-open`, launching that scheme's handler. Discovery
  now requires the authorization-server issuer to be an absolute http(s)
  URL before deriving any metadata URL from it, and rejects metadata whose
  `issuer`, `authorization_endpoint`,
  `token_endpoint`, `registration_endpoint`, `revocation_endpoint` or
  `introspection_endpoint` is not an absolute http(s) URL; the metadata
  fetcher refuses non-http(s) URLs (including server-supplied
  `resource_metadata` and `authorization_servers` locations); both callback
  handlers refuse a non-http(s) authorization URL; and every OAuth cURL
  request is restricted to the HTTP and HTTPS protocols.
- **`FileSessionStore` rejects session ids that are not safe file names**
  ([GHSA-fxwf-7gvm-jfhp](https://github.com/logiscape/mcp-sdk-php/security/advisories/GHSA-fxwf-7gvm-jfhp)).
  The raw `Mcp-Session-Id` header was embedded in the session file path
  before authorization; on Windows, an unauthenticated request could load a
  `*.json` file outside the session directory as a session and delete it
  if it parsed as expired. Ids must now match `[A-Za-z0-9_-]{1,128}` (the
  SDK issues 64-character hex ids); any other id is an unknown session.

GHSA-378r-535v-xrp7, GHSA-jgrx-28x5-cw94 and GHSA-fxwf-7gvm-jfhp were
reported by Mohammed Arief, and GHSA-c22h-r2qm-v786 by Iefken. Upgrading to
this release is the fix; the `v1` line is end of life and will not be
patched.

### Fixed

- `LoopbackCallbackHandler` now opens the browser on Windows. It ran
  `start "<url>"`, which treats the quoted URL as a console window title,
  and `escapeshellarg()` replaced every `%` and `!` with a space; the URL
  is now passed unmodified to `rundll32 url.dll,FileProtocolHandler`
  without a shell.

### Changed

- The `v1` line (`1.x` branch, final release `v1.7.5`) has reached end of
  life and no longer receives fixes, including security fixes. `v2` is the
  only supported line; it interoperates with every MCP spec revision `v1`
  supported, and the [v1 → v2 migration guide](docs/migration-v2.md) covers
  the upgrade. The support table in [SECURITY.md](SECURITY.md) is updated
  accordingly.

## [2.0.2]

### Changed

- Draft conformance tool pin bumped `0.2.0-alpha.11` → `0.2.0-alpha.12`
  (published 2026-10-01) and the draft baseline re-curated from real
  runs: **both lists are now empty**. The eight SEP-2663 Tasks
  `wire-schema-valid` entries retired because alpha.12 ships upstream
  #468 (fixes modelcontextprotocol/conformance#424), which validates
  extension result envelopes such as `CreateTaskResult` instead of
  forcing them through the core `CallToolResult` schema; and
  `auth/pre-registration` retired because alpha.12 ships our upstream PR
  #423 (fixes conformance#422), so the scenario now supplies the
  authorization server's `issuer` and `conformance/everything-client.php`
  binds its pre-registered credentials to it on the draft track — the
  SDK's default strict `2026-07-28` Authorization Server Binding passes
  14/14 without `allowUnboundClientCredentials`. alpha.12 also adds a
  deterministic `tools/list` ordering check, the 2025-11-25+ tool-name
  SHOULD rules, a number-typed `x-mcp-header` negative fixture, exact
  RFC 8707 `resource`-matches-PRM checks, and per-scenario server
  timeouts; the SDK passes all of them unchanged (draft server 103/103 +
  nine runnable Tasks scenarios, draft client 168/168). No SDK code
  change; the stable pin stays `0.1.16`.
- [ROADMAP.md](ROADMAP.md): added an ongoing gradual internal-refactoring
  initiative (decomposing the `HttpServerTransport` and `McpServer`
  facades behind unchanged public API, with an explicit
  protected-extension-point policy and a per-path PHPStan ratchet for
  newly extracted classes) and three PHP-ecosystem integration items to
  the post-v2 batteries — attribute/docblock-driven tool schema
  generation, an optional PSR-7 boundary converter, and optional PSR-11
  container resolution for handler references — plus the sequencing
  between the refactor and those batteries. Documentation only; no code
  change.

### Fixed

- Client: the standalone GET SSE helper is no longer forked under web
  SAPIs (`fpm-fcgi`, `apache2handler`, `cli-server`, ...). A forked copy
  of a PHP-FPM worker inherits the request's FastCGI connection, and
  whenever the GET ended promptly — a server declining the stream with
  405 (which the spec allows), a connection error, or the SSE idle
  timeout — the child's normal `exit()` ran PHP's request shutdown and
  finished the parent's HTTP response; the rest of the parent's output
  was silently discarded. `SseConnection` now forks only under
  `cli`/`phpdbg` and uses the in-process non-blocking stream everywhere
  else. Where the helper is used it ends with a hard kill (no shutdown
  functions, destructors, or output-buffer flush run in the child),
  reports a declined stream to the parent so `wasDeclinedByServer()` and
  `getResponseStatus()` work in background mode too, and the parent
  drains the IPC pipe (buffering partial frames) before treating the
  helper as gone. `start()` also resets per-attempt state, so a
  `stop()`/`start()` cycle on the same instance no longer inherits an
  earlier decline or reaped-helper flag.
  ([#65](https://github.com/logiscape/mcp-sdk-php/issues/65))

## [2.0.1]

### Changed

- Draft conformance tool pin bumped `0.2.0-alpha.10` → `0.2.0-alpha.11`
  (published 2026-08-07) and the draft baseline re-curated from real
  runs. alpha.11 validates every JSON-RPC message against the
  per-version core spec JSON schema (upstream #399/#421); that validator
  has no branch for the Tasks extension's `CreateTaskResult`, so eight
  SEP-2663 scenarios each gain exactly one expected `wire-schema-valid`
  failure while all substantive Tasks checks keep passing — tracked
  upstream as modelcontextprotocol/conformance#424, and the entries
  retire when a release ships the `resultType:"task"` branch. The
  `--suite draft` legs are otherwise clean on alpha.11 (server 103/103,
  client 167/167 including the reworked session-teardown behavior of
  upstream #316), and `auth/pre-registration` keeps its unchanged,
  documented root cause (our approved upstream PR #423 is not in
  alpha.11). No SDK code change; the stable pin stays `0.1.16`.

### Added

- Conformance harness: the `json_schema_2020_12_tool` fixture in
  `conformance/everything-server.php` now declares the full schema the
  `json-schema-2020-12` scenario documents — `$anchor` inside `$defs`,
  `allOf`/`anyOf` composition, and `if`/`then`/`else` conditionals — so
  the scenario's SEP-2106 checks, which are only scored on the
  `2026-07-28` wire, pass 8/8 there (they are SKIPPED on legacy wires,
  which had masked the fixture gap). Verified the SDK itself preserves
  every keyword end-to-end via `ToolInputSchema`'s extra-fields
  passthrough; no SDK code change.
- Conformance harness: `conformance/everything-client.php` implements the
  upstream `json-schema-2020-12-preservation` client scenario by
  round-tripping the focal tool's parsed `inputSchema` through the mock's
  echo tool — demonstrating that the client preserves the full JSON Schema
  2020-12 vocabulary (SEP-1613/SEP-2106).
- **Per-tool pre-task input mode for the Tasks extension** — a new
  `taskInputMode:` argument on `McpServer::tool()` (constants in
  `Mcp\Server\TaskInputMode`) lets a task-capable tool choose how it
  composes with SEP-2322 multi-round-trip input:
  - `IN_TASK` (default, unchanged behavior): the task handle is minted
    first and input is gathered in-task via `tasks/get` `inputRequests`
    answered through `tasks/update`.
  - `PRE_TASK`: input is resolved through plain `input_required` rounds
    while **no task record exists**; the final round mints the task —
    already terminal — and returns the `CreateTaskResult`. This is the
    composition the ext-tasks specification recommends ("resolve all
    MRTR exchanges synchronously before responding with a
    CreateTaskResult") and clears the `tasks-mrtr-composition`
    conformance scenario (draft baseline down to one entry). A protocol
    error during a pre-task round surfaces as a JSON-RPC error rather
    than a `failed` task, and `TaskContext::defer()` remains unavailable
    until the task exists — deferring tools should keep the in-task
    default. See [docs/tasks.md](docs/tasks.md).

## [2.0.0]

The v2 release of the SDK, adding day-one support for the
MCP `2026-07-28` "stateless core" spec revision alongside the legacy
`2024-11-05` … `2025-11-25` support. Contains breaking API changes relative to v1; see
[docs/migration-v2.md](docs/migration-v2.md) for the v1 → v2 migration
guide covering every breaking and behavioral change.

### Added

- **MCP `2026-07-28` protocol support** (SEP-2575 stateless core):
  - `server/discover` answered on stdio and HTTP without any prior
    handshake, fully sessionless on HTTP (no `Mcp-Session-Id` minted or
    echoed, responses are plain JSON); client-side probing via
    `ClientSession::discover()`. The new `MetaKeys` class holds the keys of
    the per-request `_meta` envelope (protocol version, client info, client
    capabilities).
  - Dual-era negotiation. Server side: the era is detected per request — a
    modern `_meta` envelope (or modern `MCP-Protocol-Version` header)
    selects stateless `2026-07-28` semantics on a fresh ephemeral context,
    while a legacy `initialize` is served unchanged. Methods removed by the
    stateless revision (`initialize`, `ping`, `logging/setLevel`,
    `resources/subscribe`/`unsubscribe`) answer `-32601` on the modern
    path. Client side:
    `Client::connect()` probes `server/discover` first and falls back to
    the legacy handshake per the spec's rules; it gains `protocolMode`
    (`auto`/`legacy`/`modern`), `protocolVersion`, and `probeTimeout`
    options, and modern sessions stamp the `_meta` envelope on every
    request with the `MCP-Protocol-Version` header mirrored from it.
  - Caching hints (SEP-2549): `ttlMs`/`cacheScope` on the six cacheable
    result types via the new `CacheableResult` interface/trait, plus the
    `resultType` discriminator on every result — stamped with conservative
    defaults for `2026-07-28` clients and stripped for legacy clients.
  - JSON Schema 2020-12 in tool schemas (SEP-2106): composition,
    conditionals, and `$ref` are passed through without dereferencing, and
    `structuredContent` may be any JSON value — including an explicit
    `null` — when an `outputSchema` is declared, with adaptation for
    legacy clients.
  - W3C Trace Context pass-through (SEP-414): the reserved
    `traceparent`/`tracestate`/`baggage` keys in `_meta` with a new
    `TraceContext` accessor class; no OpenTelemetry dependency.
  - Request-metadata headers (SEP-2243): servers validate `Mcp-Method`,
    `Mcp-Name`, and a consistent `MCP-Protocol-Version` on modern HTTP
    requests (mismatches rejected with `-32020 HeaderMismatch`).
    Designated tool parameters (`x-mcp-header` schema annotations on
    string/integer/boolean properties) are validated server-side against
    the request's `Mcp-Param-*` headers and mirrored client-side from
    cached `tools/list` schemas, with strict exact-lowercase
    `=?base64?…?=` sentinel encoding for unsafe values. Shared rules live
    in `Mcp\Shared\McpHeaders`; stdio is exempt (headers are HTTP-only).
  - Subscription streams (SEP-2575): `subscriptions/listen` implemented on
    HTTP and stdio — the acknowledgement is the stream's first message,
    every frame carries the `io.modelcontextprotocol/subscriptionId`
    `_meta` key (preserving the listen id's original wire type), the
    `SubscriptionFilter` is strictly contained, and the new
    `SubscriptionsListenResult` is sent as a closing frame when the server
    ends a subscription on its own initiative. Event fan-out crosses
    processes through the new `SubscriptionBusInterface`
    (`FileSubscriptionBus` for typical PHP hosting,
    `InMemorySubscriptionBus` for tests and long-running runtimes) with
    `McpServer` publish helpers (`publishToolsListChanged()` etc.).
  - Multi-round-trip input (SEP-2322): on the modern path, `tools/call`
    and `prompts/get` answer `InputRequiredResult` (`resultType:
    "input_required"`, `inputRequests`, signed `requestState`) instead of
    server-initiated sampling/elicitation/roots requests.
    `ElicitationContext`/`SamplingContext` resolve from the round's
    `inputResponses` or suspend, and the new `InputContext` batches mixed
    elicitation + sampling + roots requests into a single round. The new
    `RequestStateCodec` HMAC-signs `requestState` and binds it to the
    authenticated principal, so tampering, expiry, and cross-user replay
    are rejected. Clients service `inputRequests` through `onElicit`, the
    new `onSampling`, and roots handlers, retrying with key-matched
    `inputResponses`, verbatim `requestState` echo, and a 16-round cap.
- **Tasks extension (SEP-2663), declared via the new SEP-2133 `extensions`
  capability.** A clean, breaking redesign of the pre-release experimental
  Tasks surface to the `2026-07-28` stateless model (see Removed):
  - Methods are `tasks/get` / `tasks/update` / `tasks/cancel`. A
    `tools/call` the server augments as a task returns a flat
    `CreateTaskResult` (discriminated by `resultType: "task"`); `tasks/get`
    returns a flat `DetailedTask` that inlines `result` (completed),
    `error` (failed), or `inputRequests` (input_required) by status;
    `tasks/update` and `tasks/cancel` return empty acks. Task fields are
    named `ttlMs` (always emitted, `null` = unlimited) and
    `pollIntervalMs`.
  - Server: `McpServer::enableTasks()` registers the task methods and
    declares the extension; a tool opts into task augmentation via
    `tool(..., taskSupport: …)` with the new `Mcp\Server\TaskSupport`
    (`FORBIDDEN` default / `OPTIONAL` / `REQUIRED`). The file-based
    `TaskManager` implements the SEP-2663 state machine (working ⇄
    input_required → terminal, `ttlMs` expiry, idempotent cancel). Every
    `tasks/*` method requires the client to have declared the extension
    (rejected `-32021` otherwise). Execution is synchronous-capture for
    shared-hosting compatibility; genuine async tasks are driven by the
    application via `McpServer::getTaskManager()`. In-task input reuses
    the SEP-2322 machinery: a task tool that elicits parks as
    `input_required`, surfaces its `inputRequests` via `tasks/get`, and
    resumes on `tasks/update`.
  - Client: `ClientSession::getTask()` / `updateTask()` / `cancelTask()`
    (and `Client` wrappers); `ClientSession::declareExtension()` declares
    extensions in the per-request capability envelope.
  - The SEP-2133 framework itself: a new `extensions` field on
    `ServerCapabilities`/`ClientCapabilities` and the
    `Mcp\Types\ExtensionIds` constants. A malformed (non-object) extension
    value is ignored, so it can never unlock a feature.
- **Application-driven task deferral (`TaskContext::defer()`).** A
  task-augmented tool can now hand its work to an out-of-band worker (a
  queue consumer, cron job, or another process) instead of finishing
  synchronously — the in-band entry point to the application-driven model
  the Tasks guide describes. The tool type-hints the new injectable
  `Mcp\Server\Tasks\TaskContext` (always injected non-null and stripped
  from the tool's input schema; inert on plain synchronous calls, with
  `isTask()`/`taskId()` for branching), hands the taskId to its worker,
  and calls `defer(?statusMessage)`: the task stays `working`, the client
  receives the flat `CreateTaskResult` handle and polls `tasks/get`, and
  the worker settles the record through the existing
  `McpServer::getTaskManager()` API. Deferral is race-safe against fast
  workers — anything the worker writes before `defer()` unwinds wins (an
  earlier progress message is kept, and a task the worker already settled
  is returned settled on the create response). Calling `defer()` outside a
  task round is a `-32603` programming error. `TaskManager` gains the
  `working → working` self-transition so workers can refresh progress
  (the documented worker call previously threw), and a transition to
  `working` sheds stale `inputRequests`/`requestState` so a resumed tool
  that defers surfaces handle-only. Documented in the Tasks guide
  ("Deferring to a background worker"); `examples/tasks_server.php`
  demonstrates the full flow with a `queue-batch` tool and a `--worker`
  mode that settles queued tasks.
- **MCP Apps extension (SEP-1865, ext-apps revision `2026-01-26`).**
  Server-side support for host-rendered tool UIs — capability declaration
  plus `_meta` plumbing; the extension adds no new RPC method:
  - The new `McpServer::ui(tool, uri, name, html, …)` helper attaches a
    `ui://` template resource to a registered tool in one call: it
    registers the resource with MIME `text/html;profile=mcp-app`
    (`McpServer::UI_MIME_TYPE`), links the tool through
    `_meta.ui.resourceUri` (dual-writing the deprecated flat key for host
    back-compat), and declares the extension. Optional host hints:
    `visibility`, `csp`, `permissions`, `domain`, and `prefersBorder`; the
    HTML may be a string or a callback invoked lazily at read time.
  - Declared through the new generic `Server::declareExtension()`,
    advertised in both `initialize` and `server/discover`. Graceful
    degradation is automatic: a host that cannot render the UI ignores
    `_meta.ui` and the tool still returns its ordinary `content`.
- Added a MCP Apps for PHP skill for AI coding agents.
- **Ahead-of-time validation for MCP Apps host hints.** The new public
  static `McpServer::validateUiHints(?visibility, ?csp, ?permissions)`
  applies exactly the checks `ui()` applies at registration (both delegate
  to the same internal validators), so deployments that author hints into
  stored configuration can reject an invalid hint at config-write time
  instead of throwing on every request during per-request server
  construction. The closed sets themselves are now public constants
  (`McpServer::UI_VISIBILITY`, `UI_CSP_KEYS`, `UI_PERMISSIONS`) for
  configuration UIs to enumerate. Registration behavior is unchanged.
- **Tool annotations on `McpServer::tool()`.** New trailing `annotations:`
  parameter (an array or a `Mcp\Types\ToolAnnotations`, normalized via the
  new `ToolAnnotations::parse()`) emitting the spec's `ToolAnnotations`
  behavioral hints (`readOnlyHint`/`destructiveHint`/`idempotentHint`/
  `openWorldHint`/`title`, spec revision `2025-03-26`) on listed tools;
  stripped automatically for clients that negotiated `2024-11-05`.
- **Feature-lifecycle deprecations (SEP-2596/SEP-2577).** The spec's
  deprecated-features registry is mirrored as
  `Mcp\Shared\FeatureLifecycle` (Roots, Sampling, Logging, and Dynamic
  Client Registration deprecated at `2026-07-28`; the `includeContext`
  sampling values at `2025-11-25`). There is no wire-level deprecation
  signal and wire behavior is unchanged — deprecated features keep
  working. The SDK emits one PSR-3 warning per feature per session when a
  deprecated feature is exercised on a session whose negotiated revision
  deprecates it, and the affected `Types/` classes, capability slots, and
  feature APIs carry `@deprecated` docblocks.
- **Client authorization hardening.** SEP-2468 `iss` validation per RFC
  9207 (error params never acted on when `iss` fails; new
  `AuthorizationCallbackResult`, backward compatible with string-returning
  handlers); SEP-837 `application_type` on dynamic registration; SEP-2352
  authorization-server migration — the PRM is re-fetched on 401 and on 403
  `insufficient_scope`, tokens and credentials are never reused across
  issuers, and pre-registered credentials are issuer-bound via the new
  `ClientCredentials::$issuer`, required by default (the explicit
  `OAuthConfiguration::$allowUnboundClientCredentials` flag restores the
  published-spec behavior of pinning to the first validated issuer for the
  process lifetime); SEP-2207 `offline_access` gating on
  `scopes_supported`; the `client_credentials` grant (private_key_jwt with
  ES256/RS256 assertions and client_secret_basic); and the SEP-990
  cross-app-access flow (RFC 8693 token exchange + RFC 7523 jwt-bearer).
- **`TaskManager::sweep()` — a bounded, resumable task-store sweep.**
  `cleanup()` examines every task record in one call, which cannot fit a
  fixed cron budget once a file store has grown large (and task filenames
  are hashed, so callers cannot bound the work externally). The new
  `sweep(?int $maxFiles = null, ?string $cursor = null)` examines at most
  `maxFiles` records per call in stable filename order and returns
  `{examined, deleted, cursor}` — persist the cursor and pass it back to
  resume the pass on the next cron run (`null` = pass completed; orphaned
  lock sidecars are swept only on a completing call). The bound covers
  the per-record work (locked reads, expiry checks, deletions) — the
  filename enumeration itself still spans the store each call, cheap by
  comparison but not constant. `cleanup()` now delegates to an unbounded
  `sweep()`, with behavior unchanged.
- **`Mcp\Server\Tasks\TaskTransitionRejectedException`** — the dedicated
  type `TaskManager` now throws when an illegal task state transition is
  rejected (typically the documented settlement race: the task went
  terminal first because a `tasks/cancel` or a concurrent settlement won),
  carrying the observed store status (`$fromStatus`) and the rejected
  target (`$toStatus`). Out-of-band workers can catch this precise type
  instead of the overbroad `\InvalidArgumentException` the rejection
  previously threw bare — which could silently misclassify a genuine
  programming error as a benign lost race. Fully backward compatible: the
  new type extends `\InvalidArgumentException` with a byte-identical
  message, so existing catches keep working. The Tasks guide's
  "Cancellation races" advice now names the precise type.
- New typed exceptions `Mcp\Shared\UnknownMethodException`,
  `Mcp\Client\Transport\ReadTimeoutException`, and
  `Mcp\Server\Transport\TransportClosedException`, replacing
  exception-message string matching (messages unchanged for backward
  compatibility).
- `Client::onSampling()` — a pre-connect registration wrapper mirroring
  `onElicit()`/`onListRoots()`, so a sampling handler can be registered
  through the public `Client::connect()` flow (session-level
  `ClientSession::onSampling()` must run before initialization, which
  `connect()` performs; without the wrapper the capability could not be
  advertised). Applied on both `connect()` and `resumeHttpSession()`.
- Pagination cursors on the client list methods, and the new
  `ClientSession::listResourceTemplates()`. `listTools()`, `listPrompts()`,
  `listResources()`, and `listResourceTemplates()` accept an optional
  opaque cursor (a previous page's `nextCursor`), so paginated catalogs
  can be walked entirely through the convenience API — matching the
  Python and TypeScript SDKs — where pagination previously required
  dropping to `sendRequest()` with the typed `List…Request` classes.
  Calls without a cursor are wire-identical to before. On the modern HTTP
  path, a continuation page merges into the SEP-2243 annotation caches
  instead of resetting them, so paginating never drops an earlier page's
  `Mcp-Param-*` hints or rejection guards; a fresh (cursor-free) listing
  still resets both caches as before.
- New examples, one per major v2 feature — `stateless_server.php`,
  `client_negotiation.php`, `tasks_server.php` / `tasks_client.php`,
  `elicitation_server.php` / `elicitation_client.php`, and
  `examples/apps_server/` — plus a new `examples/README.md` index. Every
  runnable example was executed end-to-end over both stdio and HTTP.
- Dual-track conformance testing for the `2026-07-28` RC window: the
  stable conformance tool pin remains the legacy regression gate
  (`composer conformance` — its baseline is now empty, 100% of stable
  scenarios pass), and a second pin on the upstream RC-validation line
  runs the draft-spec suite (`composer conformance-draft`) against
  `conformance/conformance-draft-baseline.yml`, with a CI job for each
  track. See [conformance/README.md](conformance/README.md).
- A working plan for v2 development (`docs/v2-development-plan.md`) and a
  v1 → v2 API audit (`docs/api-audit-v2.md`) that guided development
  through the betas; both were retired at release preparation once the
  migration guide and roadmap superseded them (see Removed).
- The v2 documentation set: a v1 → v2 **migration guide**
  ([docs/migration-v2.md](docs/migration-v2.md)) covering every breaking
  and behavioral change with executed before/after code and the
  deprecated-features registry; **extension guides** for Tasks
  ([docs/tasks.md](docs/tasks.md)) and MCP Apps
  ([docs/apps.md](docs/apps.md)); a documentation **index**
  ([docs/README.md](docs/README.md)) labeling every document's audience;
  and a README rewritten as the v2 front door. The
  [server](docs/server-dev.md) and [client](docs/client-dev.md)
  development guides were overhauled to teach the `2026-07-28` model as
  the default with legacy-only behavior explicitly marked — covering the
  stateless lifecycle, `server/discover`, dual-era negotiation, caching
  hints, `subscriptions/listen` publishing, SEP-2243 designated
  parameters, multi-round-trip input, the Tasks client API, and the
  OAuth additions. Every code snippet in the new and overhauled
  documents was extracted verbatim and executed (or, for fragments,
  syntax-checked) against the SDK. AGENTS.md, CONTRIBUTING.md,
  docs/testing.md (now the canonical test-stack reference),
  docs/compatibility.md, tests/README.md, ROADMAP.md, and SUPPORT.md
  were swept for v1-era drift in the same change set.

### Changed

- Spec PR #3002 absorbed (final `2026-07-28` wire revision, merged
  upstream 2026-07-16): `io.modelcontextprotocol/clientInfo` in the
  modern request `_meta` envelope is now a SHOULD — identity-less
  requests are served (a present-but-malformed value is still rejected
  `-32602`), and `ServerSession::getClientParams()->clientInfo` is
  nullable on the modern path. Server identity moved into result
  `_meta["io.modelcontextprotocol/serverInfo"]`: every modern response is
  stamped (handler-authored values win; legacy responses are never
  stamped), the top-level `DiscoverResult::$serverInfo` field is
  **removed** (read identity via `DiscoverResult::getServerInfo()`), and
  the client reads identity from `_meta` only — new
  `ClientSession::getServerInfo(): ?Implementation` returns null for
  servers that do not identify themselves (`InitializeResult::$serverInfo`
  is now nullable; the legacy handshake still requires it on the wire,
  and the forced-modern `unknown@0.0.0` placeholder is gone). The value
  is self-reported and display-only per the spec.
- The `initialize` handshake now caps at the new
  `Version::LATEST_LEGACY_PROTOCOL_VERSION` (`2025-11-25`) — the handshake
  itself is removed in `2026-07-28` (SEP-2575), so the stateless revision
  is only selectable via the per-request `_meta` envelope. The client's
  `initialize()` now requests the latest legacy revision.
- The new `2026-07-28` error codes follow the draft allocation policy:
  `HeaderMismatch` `-32020`, `MissingRequiredClientCapability` `-32021`,
  and `UnsupportedProtocolVersion` `-32022` (constants on
  `Mcp\Shared\McpError`). Legacy (`2025-11-25` and earlier) behavior is
  unchanged.
- SEP-2164: a missing resource is reported as `-32602` (Invalid params) to
  `2026-07-28` clients while legacy revisions keep `-32002`; both shapes
  now carry the requested `uri` in `error.data`, and a missing resource is
  always an error, never an empty `contents` array.
- HTTP client error handling brought to parity with stdio: JSON-RPC error
  responses now surface to callers as typed `Mcp\Shared\McpError` with
  code and data intact, where the HTTP transport previously threw an
  opaque `RuntimeException("Critical MCP error: …")`. A configured client
  `readTimeout` is now also enforced against a peer that sends nothing at
  all. Both are wire-compatible behavior fixes; the `McpError` change is
  API-visible to v1 code that caught `RuntimeException` from HTTP calls.
- `McpServer`'s tools/call wrapper now propagates SDK-raised `McpError`s
  as JSON-RPC protocol errors (matching the existing `McpServerException`
  handling) instead of converting them into `isError` tool results — an
  API-visible change for tool handlers that deliberately throw `McpError`.
- `ClientSession::callTool()` now returns `CallToolResult|CreateTaskResult`
  — it surfaces a task handle when the server augments the call as a task.
- `Server::getCapabilities()` derives the `resources.subscribe` capability
  from actual `resources/subscribe` handler registration instead of
  hardcoding `false`, so the advertisement matches what the server really
  serves.
- `examples/server_auth/` modernized onto the fluent `McpServer` API with
  `withAuth()` (same filename and endpoints), and its `test-client.html`
  now exercises both protocol eras.
- ROADMAP.md updated: `v2` confirmed as the release vehicle for
  `2026-07-28` day-one support, and the MCP Apps extension (SEP-1865)
  promoted to a committed v2 release feature.
- ROADMAP.md: two items added to the post-v2 embedding batteries, drawn
  from production embedding feedback on the v2 beta — a **handler
  call-interceptor seam** on `McpServer` (generic decoration of
  tool/prompt handlers — cross-cutting error translation, metering,
  audit — without disturbing reflection-driven parameter matching) and a
  **client-side HTTP exchange seam** (the mirror of the server's
  `HttpIoInterface`, enabling in-process client+server testing and
  non-cURL environments; to be designed together with the already-planned
  outbound endpoint/redirect policy seam).
- ROADMAP.md rewritten now that v2 is feature-complete and in testing:
  day-one support for each MCP spec release is codified as the project's
  standing top priority, the immediate items narrow to what remains for
  the `2026-07-28` release gates, and a post-v2 direction is laid out —
  dependency-free embedding and web-integration batteries, with framework
  bridge packages documented as a possible future. See
  [ROADMAP.md](ROADMAP.md) for the plan.
- Draft conformance tool pin bumped `0.2.0-alpha.9` → `0.2.0-alpha.10`
  (published 2026-07-27 from the merge of this project's upstream PR
  modelcontextprotocol/conformance#383) and the draft baseline
  re-curated from real runs, 4 entries → 2: `server-stateless` now
  passes 28/28 (upstream #403 aligned the tool with spec PR #3002, and
  #383 lets the eliciting streaming fixture be exercised under
  capability enforcement) and `json-schema-ref-no-deref` passes
  (upstream #398 fixed the scenario mock), leaving
  `tasks-mrtr-composition` and `auth/pre-registration` with unchanged,
  documented root causes. No SDK code change; the stable pin stays
  `0.1.16`. On Windows dev machines — where the built-in server's
  fork-based `PHP_CLI_SERVER_WORKERS` mode does not exist — the runner
  now serves the SDK through several single-worker backends behind a
  connection-level least-connections proxy
  (`conformance/connection-proxy.js`; Node is already required by the
  conformance tool), the same shared-nothing multi-process topology as
  production PHP-FPM. The concurrent-stream checks are therefore
  genuinely exercised on Windows too: `server-stateless` passes 30/30
  with no warnings and both tracks run green locally, matching the
  ubuntu CI jobs.

### Removed

- The v2 working documents `docs/v2-development-plan.md` (the development
  plan, which doubled as the per-workstream development record) and
  `docs/api-audit-v2.md` (the v1 → v2 API audit that fed the migration
  guide), retired at release preparation with all references swept.
  [docs/migration-v2.md](docs/migration-v2.md) is now the authoritative
  v1 → v2 API inventory and [ROADMAP.md](ROADMAP.md) carries direction;
  both retired documents remain available in the repository's git history.
- The pre-release experimental Tasks API, replaced by the SEP-2663
  extension without deprecation shims: the `tasks` capability slot and
  `TaskCapability` type; the `tasks/list` and `tasks/result` methods (now
  answered `-32601`; the completed result is inlined in the `tasks/get`
  response) with their `TaskListRequest`/`TaskListResult`,
  `TaskResultRequest`, and `TaskStatusNotification` types;
  `ClientSession::listTasks()` and `getTaskResult()`; the
  `io.modelcontextprotocol/related-task` `_meta` key; and the previously
  stubbed `$task` parameter on
  `ElicitationContext::form()`/`url()`/`requiresForm()`.

### Fixed

- `FileSessionStore` is now safe for concurrent cross-process access to
  the same legacy session: `save()` previously published records with a
  bare `file_put_contents()`, which truncates in place, so a parallel
  request on the same session — multi-worker dev servers, production
  PHP-FPM — could catch a torn or empty record, fail to decode it, and
  answer 404 for a live session. Surfaced by the stable track's
  `server-sse-multiple-streams` (three concurrent POSTs, intermittent
  `404, 200, 200`) once the Windows conformance harness gained real
  concurrency; single-worker serving had serialized the requests and
  hidden the race everywhere it had previously run. Writes now follow
  the same IO discipline as `TaskManager`'s record store — open
  non-truncating (`'c'`), truncate only after `flock` `LOCK_EX` is
  held — reads take `LOCK_SH` and degrade empty/torn/vanished records
  to null without warnings, and `delete()` tolerates losing an unlink
  race. Covered by the new `FileSessionStoreTest`.
- Tool-annotation stripping for pre-`2025-03-26` clients now removes only
  `annotations` and preserves every other tool field — `title`, `icons`,
  `outputSchema`, `execution`, and extra fields such as the Apps
  `_meta.ui` link (the strip path previously rebuilt the tool with only
  name/inputSchema/description) — and `tools/list` results are now walked
  per-tool (the adaptation previously matched only a bare `Tool` result
  and never fired on the list path).
- An empty `ToolAnnotations` now serializes as the spec's object shape
  (`{}`) instead of PHP's default `[]` for an empty array, matching the
  SDK's established empty-object handling (`Meta`,
  `ExperimentalCapabilities`, …) — previously a parsed
  `"annotations": {}` re-emitted as a JSON array on round-trip.
- The stdio server now detects EOF on stdin and shuts down cleanly instead
  of busy-waiting forever
  ([#61](https://github.com/logiscape/mcp-sdk-php/issues/61)):
  `StdioServerTransport::readMessage()` throws the new
  `TransportClosedException` at EOF, which `ServerSession` treats as a
  clean shutdown signal, and handler-wrapping catch blocks rethrow it so a
  tool blocked on a stdio elicitation/sampling round-trip cannot swallow
  the shutdown into an error response aimed at a dead stream.
- `ClientSession::negotiate()` performs the spec's select-and-continue
  corrective retry after `-32022 UnsupportedProtocolVersion` exactly once,
  with the advertised version permitted to equal the one just rejected; a
  second `-32022` propagates instead of looping.
- HTTP session detach/resume now restores the modern (`2026-07-28`) era:
  `ClientSession::createRestored()` and `Client::resumeHttpSession()`
  accept a new optional `$modernWireVersion` parameter and auto-detect
  modern mode when the persisted negotiated version is a modern revision,
  so resumed sessions stamp the per-request `_meta` envelope again and
  skip the legacy-only resume steps. Legacy resumes are byte-identical to
  before. The webclient reference persists and passes through the wire
  version.
- `HttpServerRunner` no longer leaks the ephemeral modern session into a
  later legacy request on a reused runner instance (long-running runtimes,
  embedding, tests): the modern session is installed only for the duration
  of its own dispatch and the previous session is restored on every exit
  path.
- The SEP-2352 issuer-migration guard is durable across PHP processes
  (enforced through issuer-bound credentials rather than mutable migration
  state — see the authorization-hardening entry under Added) and also runs
  on the 403 `insufficient_scope` path, so a step-up flow cannot carry
  credentials to a new issuer unchecked. The webclient reference collects
  and persists the issuer alongside pre-registered credentials and gates
  the legacy unbound mode behind an explicit checkbox.
- `RequestStateCodec::withFileSecret()` hardened for multi-tenant hosts:
  the per-installation signing secret initializes race-safely under an
  exclusive lock (reclaiming stubs left by crashed writers), locks its
  permissions to 0600 before any secret byte is written, and refuses
  symlinks and foreign-owned or other-readable files at the predictable
  default shared-temp path (POSIX).
- Resource-content `_meta` now round-trips: `ResourceContents` no longer
  leaks the trait's internal extra-field storage as a literal wire key on
  serialize, and `TextResourceContents`/`BlobResourceContents` preserve
  extra fields on parse — so a client retains the SEP-1865 `_meta.ui`
  hints on `resources/read` content. `ExtraFieldsTrait` gains
  `setExtraField()`/`getExtraField()` accessors.
- `HttpServerSession::toArray()` deep-normalizes `clientParams`, so
  declared client capabilities (e.g. a bare `elicitation: {}`) survive
  cross-request restoration on session stores that keep PHP values in
  memory.
- `ServerSession::adaptResponseForClient()` adapts a shallow clone instead
  of mutating the handler's `Result` in place — a handler-cached result
  served to a legacy client no longer loses its `ttlMs`/`cacheScope` for
  subsequent modern clients, and modern stamping no longer leaks SDK
  defaults into handler state.
- `initialize` requests carrying `_meta` (e.g. SEP-414 trace context) no
  longer crash typed request construction with a `TypeError`.
- `TaskManager`'s file store is now safe for concurrent cross-process
  mutation — load-bearing for the deferred-worker flow, where a worker,
  `tasks/get`, and `tasks/cancel` race across processes. Every state
  transition runs its complete read-validate-write under a per-record
  advisory lock (a `.lock` sidecar file, `flock` `LOCK_EX`, removed with
  the record and swept by `cleanup()` when orphaned), closing the
  lost-update interleaving where a stale read could overwrite a newer
  transition and resurrect a cancelled or completed task back to
  `working`. Reads take `LOCK_SH`, and writes open non-truncating (`'c'`)
  and truncate only after the exclusive lock is held —
  `file_put_contents(..., LOCK_EX)` truncates before acquiring the lock,
  so a reader could observe an empty record and treat a live task as
  missing. `cleanup()`, which previously read without a lock and deleted
  any record that failed to decode, reads under `LOCK_SH` too, so it can
  no longer delete a live task caught mid-write. The locks are advisory
  and assume a local filesystem, like the file store itself.
- `ToolInputSchema::jsonSerialize()` no longer relies on a dead guard around
  `properties`: the serializer used `!empty()` on the `ToolInputProperties`
  object intending to omit the key when no properties are declared, but
  `empty()` on an object is always false in PHP, so the omit branch could
  never fire and `"properties": {}` was always emitted. Always emitting the
  explicit empty object is now the deliberate, test-pinned behavior — the
  spec marks `properties` optional on every supported revision and an empty
  object is semantically equivalent to omitting it, and the reference
  TypeScript and Python SDKs both emit `"properties": {}` — so the wire
  output is byte-identical to before; only the misleading dead code and its
  comment were removed.
- Injected context parameters no longer leak into advertised metadata:
  `buildSchemaFromCallback()` now strips an `InputContext` parameter from
  the reflection-built tool `inputSchema` like the other four injectable
  contexts (an `InputContext`-hinted tool previously advertised a bogus
  required string property — per the `2026-07-28` spec, `inputSchema`
  describes only the client-supplied `tools/call` arguments, and SEP-2322
  input gathering is out-of-band), and prompt registration applies the
  same stripping so a context-hinted prompt callback no longer advertises
  a phantom required argument in `prompts/list`. Dispatch was already
  correct; only the advertised schemas change.

## [1.7.3]

### Added

- URI template matching engine that decides whether a concrete URI matches a
  registered URI template and extracts the variable values.
- Implements resources templates as an API that aligns with the rest of the SDK.
- Server-side completions API
- Server and client doc additions

### Removed

- Old examples that used low-level functions instead of the modern MCP API wrapper

## [1.7.2]

### Added

- Published a day-one support roadmap for the MCP `2026-07-28` "stateless core"
  spec revision (RC locked 2026-05-21). Adoption is additive and
  version-negotiated — the new stateless paths run only for clients that
  negotiate `2026-07-28`, leaving `2024-11-05`…`2025-11-25` core flows untouched.
  The experimental Tasks primitive will be replaced cleanly with the SEP-2663
  extension. See [ROADMAP.md](ROADMAP.md). No protocol changes ship in this entry;
  this records the planned direction only.
- Client side documentation guide
- `ClientSession::onListRoots()` and `Client::onListRoots()` register a
  `roots/list` handler and advertise the `roots` capability in the
  initialization handshake (`listChanged: true` by default; pass
  `listChanged: false` for a static root set). Call before `connect()` /
  `initialize()`.
- `ClientSession::onElicit()` and `Client::onElicit()` accept a new
  `supportsUrlMode` parameter (default `false`) that opts the client into
  advertising the `url` sub-capability for elicitation, alongside `form`.
  Without this flag spec-compliant servers will only send form-mode
  elicitation/create requests; the dispatch path for URL mode requests was
  already in place but unreachable in practice.

### Changed
- Updated CI GitHub action for Node.js 24
- ElicitationCompleteNotification moved to the correct union type
- Expand server side documentation guide
- CancelledNotification now serializes requestId and optional reason under
  params, matching the MCP spec.

### Fixed

- Notifications carrying a `_meta` object no longer throw a `TypeError` while
  parsing. `_meta` is a typed `?Meta` property on `NotificationParams`, but the
  factory methods forwarded leftover wire fields with a direct assignment that
  bypassed the extra-field path and fataled against the typed slot. A spec-valid
  `notifications/cancelled` such as `{requestId, _meta: {...}}` now parses, as do
  `notifications/progress`, `notifications/message`, `notifications/tasks/status`,
  and `notifications/resources/updated`, which shared the same defect. `_meta` is
  now normalized into a `Meta` object via the new
  `NotificationParams::applyWireFields()` helper.
- The client now declares the `roots` capability during initialization when a
  roots handler is registered via `onListRoots()`, satisfying the MCP spec MUST
  for clients that support roots. Previously there was no high-level way to
  advertise `roots`, so a spec-compliant server never called `roots/list` and
  any `notifications/roots/list_changed` the client sent used an un-negotiated
  capability.
- `ClientSession` now responds to server-initiated `ping` requests with an
  empty result, satisfying the MCP spec MUST. Previously the request was
  dispatched into the session but no handler replied, so a server probing
  client liveness would see the ping time out and could consider the
  connection stale. A new public `RequestResponder::hasResponded()` accessor
  lets user-registered `onRequest` handlers coexist with the built-in
  responder.

## [1.7.1]

### Added

- Repository-level governance and process documentation: CONTRIBUTING,
  CODE_OF_CONDUCT, SECURITY, SUPPORT, GOVERNANCE, ROADMAP, CHANGELOG.
- Issue and pull request templates under `.github/`.
- Expanded documentation under `docs/` (compatibility, dependency policy,
  labels, testing) and `conformance/README.md`.
- GitHub action for official MCP conformance tests
- GitHub action for unit tests and PHPStan
- PHP 8.1 compatibility fix for SSE emitter test

### Removed

- Removed Chinese language README, it was a community contribution and we
  cannot currently verify an updated translation would be accurate.

## [1.7.0]

Targets MCP spec revision `2025-11-25`. Expands client-side auth back-compat,
adds server-initiated sampling, and broadens SSE streaming support on both sides
of the wire. Conformance: 100% of applicable required tests pass against suite
`v0.1.16`; three known failures remain in optional MCP Extensions (see
[`conformance/conformance-baseline.yml`](conformance/conformance-baseline.yml)).

### Added

- Full MCP conformance test suite integration (`composer conformance`,
  `composer conformance-server`, `composer conformance-client`) with a
  pinned tool version in `package.json`.
- Server-initiated sampling.
- Server-side SSE elicitation and progress notifications.
- Client-side elicitation handler groundwork and elicitation defaults.
- Client-side SSE retry and improved cURL failure tolerance.
- Client-side back-compat for the `2025-03-26` auth flow.
- Optional `inputSchema` parameter for tool registration.
- DNS rebinding protection on the HTTP server transport.
- Alignment with SEP-1699 on the client.
- Preservation of tool-call metadata to support future progress-notification
  plumbing.
- Additional client-side auth conformance coverage.

### Changed

- HTTP server transport streaming and protocol handling refined.
- Webclient example updated to align with the current SDK client, and the
  automatic GET SSE stream is now disabled by default inside the webclient
  wrapper for broader shared-hosting compatibility.

### Fixed

- HTTP client SSE behavior on PHP 8.1.
- Cross-feature result carry-over across HTTP suspend/resume transitions.
- Unit test output noise.
- Correct sample field name for the `elicitation-sep1330-enums` scenario.
- SSE streaming parser bug.
- HTTP origin allowlist normalization.

## [1.6.1]

### Fixed

- `ElicitationCreateResult` return type corrected.

### Changed

- README and `AGENTS.md` refreshed.

## [1.6.0]

### Added

- Elicitation support
- Ability to set the MCP server version explicitly
  ([#58](https://github.com/logiscape/mcp-sdk-php/pull/58), contributed by
  [@vjik](https://github.com/vjik)).

### Changed

- Server developer documentation updated to cover elicitation.
- Removed the unnecessary `enableElicitation` gate method.

### Fixed

- Experimental task features no longer interfere with elicitation requests.
- `_elicitationResults` is now correctly forwarded on HTTP resume.

### Removed

- Dead code cleanup.

## Earlier versions

Release notes for `v1.0.x` through `v1.5.x` were not captured in this file.
Those tags remain in the repository and their commit history is authoritative.
See [https://github.com/logiscape/mcp-sdk-php/tags](https://github.com/logiscape/mcp-sdk-php/tags).
