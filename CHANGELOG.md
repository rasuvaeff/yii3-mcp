# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 6.2.0 — 2026-12-29

- **Changed:** requires `rasuvaeff/mcp-openapi` `^0.2` (#97). An allow-listed operation whose
  required request body has no `application/json` (a form, multipart, a stream) is refused
  with `InvalidSpecException` when the server is built: before, the tool had no `body`
  argument and every call was sent without the body. Remove such an operation from
  `openapi.operations` or expose a custom tool.
- **Added:** OpenAPI 3.2 documents in the OpenAPI bridge, with streams (`itemSchema`) and
  multipart bodies read by position. An operation with an `in: querystring` parameter is
  refused.
- **Fixed:** a response stream (JSON lines, `json-seq`, server-sent events) is always
  returned as text; a stream of one JSON line was decoded before.

## 6.1.1 — 2026-11-25

- **Changed:** the params are interpreted by `rasuvaeff/mcp` and `rasuvaeff/mcp-openapi`.
  Keys, defaults, messages and DI bindings are unchanged.

## 6.1.0 — 2026-11-24

- **Fixed:** `mcp:doctor` passes the `endpoint_secret` check when `oauth` is configured
  instead of a secret (#89).
- **Added:** `external_auth` param: declares that the endpoint is protected outside the
  package, so `mcp:doctor` skips the check instead of failing it. It guards nothing (#89).

## 6.0.0 — 2026-11-24

- **Changed (breaking):** the runtime moved to `rasuvaeff/mcp`
  (`Rasuvaeff\Mcp`) and the OpenAPI bridge to `rasuvaeff/mcp-openapi`
  (`Rasuvaeff\Mcp\OpenApi`); `Doctor\*` and `McpDoctorCommand` stay here.
  No aliases — see `UPGRADE.md` (#86).
- **Changed (breaking):** OpenAPI documents are compiled by
  `rasuvaeff/openapi-contract`; what is bridged and refused differently is listed in
  the `rasuvaeff/mcp-openapi` changelog.
- **Fixed:** interleaved requests of one process (Fibers, Swoole) no longer lose
  or exchange client ids on calls without a session owner.
- **Removed (breaking):** Markdown prompts — `Prompts\*`
  (`MarkdownPromptsConfigurator`, `InvalidPromptFileException`), the
  `prompts_path` and `limits.prompt_result_bytes` params, and the
  `symfony/yaml` dependency. Attribute prompts (`#[McpPrompt]`) and
  prompts registered by a `ServerConfiguratorInterface` are unaffected. A
  non-empty `prompts_path` now fails the server build.

## 5.0.1 — 2026-11-22

- **Changed:** PHP 8.6 is supported: the `php` constraint is widened to
  `8.3 - 8.6` (#83). CI runs PHP 8.6 as a regular matrix entry; the
  backward-compatibility job runs on PHP 8.5.

## 5.0.0 — 2026-11-11

Moves to `mcp/sdk` `~0.10.0`: 0.8.x is affected by
[GHSA-f4rf-6ghj-mhr6](https://github.com/modelcontextprotocol/php-sdk/security/advisories/GHSA-f4rf-6ghj-mhr6)
(the SDK's OAuth middleware endpoints bypassed request body limits), and 0.9
and 0.10 are breaking minors (#81). Composer's security blocking already
refuses to install 0.8.x, so 4.x no longer installs without ignoring the
advisory. Upgrade steps: `UPGRADE.md`.

### Breaking

- Requires `mcp/sdk` `~0.10.0`. The SDK moved its classes, so applications
  update their imports: `Mcp\Server` → `Mcp\Server\Server`,
  `Mcp\Capability\*` → `Mcp\Server\Capability\*` (`#[McpTool]`,
  `#[McpResource]`, …), `Mcp\Exception\*` → `Mcp\Server\Exception\*`
  (`ToolCallException`, `PromptGetException`, `ResourceReadException`, …),
  `Mcp\Server\Stateless\RequestMeta` → `Mcp\Schema\RequestMeta`.
- `result_json` defaults to `'compact'`. Since 0.10 the SDK itself encodes
  array/object tool results without indentation, so `compact` is the SDK's
  own output and `pretty` is now the package's: `CompactToolResultFormatter`
  (@internal) became `ToolResultTextFormatter` and mirrors the SDK's
  `CallToolHandler` again (a null or scalar structured value is carried as its
  JSON text, SEP-2106). Set `'result_json' => 'pretty'` to keep the 4.x text.
- `McpServerFactory`'s `compactToolResults` defaults to `true`; it gained the
  optional `previousRequestStateKeys`, `bindRequestState` and `fiberContext`
  arguments.
- A result decorator that builds a new `CallToolResult` must pass
  `StructuredContent::Absent` for a result without structured content: since
  0.10 an explicit `null` is sent as `"structuredContent": null`.
- `Testing\McpTester` speaks `ProtocolVersion::latestHandshake()` by default
  (the SDK's `MessageInterface::PROTOCOL_VERSION` is the stateless 2026-07-28
  since 0.9) and addresses `http://localhost/mcp`: the SDK now refuses a
  request without an allowed `Host`.
- The resolved client id is handed to the SDK as the session principal
  (`StreamableHttpTransport::PRINCIPAL_ATTRIBUTE`); the SDK answers 404 to a
  session opened before the upgrade, once.
- `request_state.bind` is on by default: a `requestState` minted before the
  upgrade does not verify (a multi round-trip call in flight restarts).
- Psalm 7 (`vimeo/psalm` `^7.0`, dev only).

### Added

- OAuth 2.1 resource server: `OAuth\BearerTokenMiddleware` over the SDK's
  `AuthorizationMiddleware`. Route `[BearerTokenMiddleware, McpAction]` and
  serve the SDK's `ProtectedResourceMetadataHandler` at
  `/.well-known/oauth-protected-resource/<path>`; configured by the new
  `oauth` params block (resource, authorization servers, issuer, audience,
  algorithms, token type, leeway, scope claim, scopes per request / method /
  tool with a hierarchy, identity, own validator, PSR-6 cache). JWT tokens are
  validated through the issuer's discovery document and JWKS
  (`firebase/php-jwt`, suggested); the token's principal, `client_id` or
  `subject` becomes the client id, so session ownership, visibility, the
  budget and the result cache work unchanged. A token without that claim gets
  401 `invalid_token`. `psr/cache` is now required.
- `request_state.previous_keys`: keys that still verify a `requestState` but
  no longer sign one — the signing key rotates without failing calls in
  flight.
- `request_state.bind` (default `true`): a state is tied to its originating
  request (the SDK's `OriginatingRequestBinder`: method, tool, argument
  digest, OAuth principal) and to the resolved client id, which the SDK binder
  does not know behind `SharedSecretMiddleware`; a state replayed by another
  client or for other arguments does not verify.
- `notifications.bus` `'psr6'`: the SDK's `Psr6NotificationBus` over the
  container's `CacheItemPoolInterface`; `mcp:doctor` requires the pool then.
- A container binding of `Mcp\Server\Fiber\FiberContextInterface` is
  autowired into `McpServerFactory` and handed to `Builder::setFiberContext()`
  (e.g. the OpenTelemetry context inside handler fibers).

### Fixed

- `ArgumentMasker` masks inside `\stdClass`: SDK 0.10 keeps nested JSON
  objects of tool arguments as objects, and a secret one level down an object
  would have reached a log unmasked. The result-cache key orders object keys
  too, so `{"a":1,"b":2}` and `{"b":2,"a":1}` share an entry.
- `GuardedRegistry` forwards the SDK's new `publishesListChanges()`.

### Internal

- Mutation testing (`composer mutation`) now counts code that no test is
  attributed to (`--with-uncovered`; Infection runs the `Unit` suite only).
  Overall MSI 82% -> 98% against the unchanged `minMsi` of 97. New tests
  cover `OperationRequestBuilder`, `OperationResponseDecoder`, `RequestEra`,
  the session-ownership edge cases of `McpAction`, `McpTester` pagination
  against a misbehaving peer, `McpDoctor` failure paths and the bounded
  stream readers; `#[Covers]` was added where tests already ran the code.
  Two behaviour-neutral source edits: signatures with defaults are laid out
  one parameter per line, and the dry-run flag and the cache-key digest are
  read into a local variable.

## 4.1.1 — 2026-10-10

- Stateless SSE streams (`subscriptions/listen`) are sent frame by frame
  under PHP-FPM (#74). `mcp/sdk` 0.8.1 writes each frame with `flush()` only,
  which leaves it in PHP's `output_buffering` buffer (4096 in both shipped
  php.ini files), so the client got the whole stream when it closed — a
  notification arrived up to `subscription_lifetime` late. `McpAction` now
  wraps a `text/event-stream` body in `OutputBufferReleasingStream`
  (@internal), which ends PHP's output buffers before the SDK writes.
  Fixed upstream in modelcontextprotocol/php-sdk#520 (not released yet); the
  wrapper goes once the `mcp/sdk` pin includes it.

## 4.1.0 — 2026-10-09

- Tool-result decorators (#71): `Interceptor\ToolResultDecoratorInterface`
  gets the formatted `CallToolResult` of every successful `tools/call` after
  the whole interceptor chain and returns it with added content (a
  `ResourceLink` per item, an image) — no re-implementation of result
  formatting or of the per-revision `structuredContent` rule. Configured by
  the new `result_decorators` params key (a class not implementing the
  interface fails the build) or `McpServerFactory::create(resultDecorators:)`.
  Decorators run on cache hits too, never see an `input_required` ask or a
  `ToolCallException`, and their output is not counted by
  `limits.tool_result_bytes`. In `pretty` mode the package builds the result
  the way the SDK does, only when a decorator is configured; without one
  nothing changes.

## 4.0.1 — 2026-10-08

- `clientInfo()` keeps the name of a client that sends no `version` (an
  `Implementation` with an empty version); 4.0.0 returned `null`, while 3.x
  `getClientInfo()` still exposed the name (#69).
- Docs: 3.x is not maintained as a separate line (the `3.x` branch announced
  in 4.0.0 was dropped); fixes land in 4.x. `llms.txt` named the old
  `mcp/sdk` pin.

## 4.0.0 — 2026-10-08

Serves the MCP revision `2026-07-28` — the stateless era — next to the
handshake era on one endpoint. Upgrade steps: `UPGRADE.md`. The 3.x line
stays on `mcp/sdk` `~0.7.0`.

### Breaking

- Requires `mcp/sdk` `~0.8.1`.
- The stateless era is served by default (`modern_era`, default `true`;
  `McpServerFactory(modernEra:)`). `header_validation` (default `true`)
  rejects stateless requests whose standard headers contradict the body.
- `initialize` negotiates the revision (SDK 0.8) instead of always answering
  2025-11-25; `protocol_version` pins a handshake revision only — `2026-07-28`
  there fails at config load.
- `Interceptor\SessionBudgetInterceptor` is now
  `Interceptor\ToolCallBudgetInterceptor`, and `session.budget` is
  `tool_call_budget.calls` (+ `.window`); the old key fails the build. On the
  stateless era — which hands every request a throwaway session, so a session
  counter never ran out — the budget counts per client id over a fixed window
  in the container's PSR-16 cache (required then; anonymous callers share one
  budget; a cache outage rejects the call).
- `ToolCallContext`, `PromptGetContext` and `ResourceReadContext` replace
  `getClientInfo(): array` with `clientInfo(): ?Mcp\Schema\Implementation`,
  reading `initialize` (handshake) or the request's `_meta` (stateless) — on
  the stateless era the old method returned `[]` silently.
- `Resource\ResourceUpdateNotifier::notify()` is
  `notify(string $uri, ?RequestContext $context = null): void`: it publishes to
  the notification bus (new `notifications.bus`: `''` | `psr16` | `memory`;
  `notifications.subscription_lifetime`), reaching every stateless
  `subscriptions/listen` stream whose filter names the URI from any process,
  and still notifies a subscribed calling handshake session.
- A tool hidden by `ToolVisibilityInterface` answers the same JSON-RPC error as
  a missing one (`-32602`, `Tool not found: "…"`), checked before argument
  validation — it was a tool-error result, and an invalid call revealed the
  hidden schema. A hidden prompt or resource ref in `completion/complete`
  answers `-32602` too: it answered `-32002`, which SDK 0.8 no longer uses for
  a missing ref, so the code told hidden from missing.
- `Testing\McpTester` throws `Testing\McpErrorException` (a
  `RuntimeException`, same message) carrying `errorCode`, `errorMessage` and
  `errorData`.

### Added

- Multi round-trip calls on the stateless era: a handler's `elicit()` ends the
  request with `input_required` and runs again on the retry;
  `request_state.key`/`ttl` (`McpServerFactory(requestStateKey:,
  requestStateTtl:)`) sign the state carrying earlier answers. Every round
  counts against the tool-call budget.
- Interceptor contexts carry `?RequestContext $requestContext`: an interceptor
  can ask the user before the call (`getClientGateway()->elicit()`,
  OpenAPI-bridged tools included) and read the caller's W3C trace context.
- Interceptor contexts expose `isStateless()`: on the stateless era the
  session is a per-request throwaway, so its id must not be logged as a
  session and nothing kept there survives.
- `cache_policy` params (`McpServerFactory(cachePolicy:)`): SEP-2549 caching
  hints on stateless answers, validated at config load; `public` on a list or
  read a visibility filter makes per caller fails the build.
- `Testing\McpTester` takes a protocol revision (fifth argument;
  `ProtocolVersion::V2026_07_28` speaks the stateless era with the SDK's own
  client envelope and headers) and `ClientCapabilities` (sixth).
- `mcp:doctor`: a `protocol_eras` check (shared stateless budget under a single
  secret, missing bus or request-state key, too-short key); the stateless
  budget and the `psr16` bus require a PSR-16 cache.

### Fixed

- `allowed_hosts` no longer adds `ProtocolVersionMiddleware` to the transport
  stack, which rejected every stateless request.
- `result_json: compact` takes `structuredContent` from the SDK's extraction
  for the request's revision: a list is no longer sent as `structuredContent`
  to pre-2026-07-28 clients (strict clients rejected the whole call).
- `CachingToolCallInterceptor` never stores an `input_required` ask and never
  serves a later round of a multi round-trip call.

## 3.1.1 — 2026-10-07

- `executor: psr15` fills the nested request's query params from its URL
  (`getQueryParams()`); the PSR-17 factory only set the URI, so applications
  reading arguments from the parsed query (every Yii/Symfony/Laravel action)
  saw none of the tool's query arguments, and array parameters in particular
  never arrived.

## 3.1.0 — 2026-10-07

- The OpenAPI bridge supports array-typed query parameters (#58): a
  `type: array` parameter in `in: query` with scalar items is advertised as an
  array argument (`items`, `enum`, `minItems`, `maxItems` preserved) and
  re-validated by the executor before the request is built, so a direct caller
  cannot bypass the SDK's schema check. Both executors share the logic
  (`OperationRequestBuilder`). Wire format: new `openapi.array_query_style`
  (`repeat` | `brackets` | `comma`, empty = per parameter from its declared
  `explode`) and `openapi.array_query_params`
  (`operationId => parameter => style`); `OpenApiBridgeFactory::create()` takes
  `arrayQueryStyle` and `arrayQueryParams`. Arrays outside a query parameter,
  object or nested-array items, `style` other than `form` and
  `allowReserved: true` still fail the server build. An unknown style fails the
  build too. Previously any array query parameter failed with "must use a scalar
  schema". Backward compatible: nothing changes for operations without
  array parameters.

## 3.0.1 — 2026-10-07

- Fixed the `psr15` executor still requiring a PSR-18 `ClientInterface` (and
  the outbound PSR-17 request factory) in the container: the component
  resolver resolved both unconditionally, so a psr15-only application failed
  the server build with a `NotFoundException` — contradicting the mode's
  no-network-I/O contract while `mcp:doctor` reported the handler as
  available. Both services are now resolved only for `http` execution or a
  URL `spec_path`; `OpenApiBridgeFactory::create()` accepts `null` for them
  in `psr15` mode (a URL spec still needs the client and rejects `null` with
  an explicit message).

## 3.0.0 — 2026-10-07

- Intentional compatibility boundary: `OpenApiServerConfigurator::__construct()`
  now accepts the executor as the new `OpenApi\OperationExecutorInterface`
  (HTTP or in-process) instead of the concrete `HttpOperationExecutor`. Every
  previously valid construction keeps working unchanged — the old class
  implements the interface — but widening an `@api` constructor parameter is
  a major under SemVer, so the boundary is declared here deliberately rather
  than suppressed. No manual upgrade steps: see `UPGRADE.md`.

- `mcp:serve`, `mcp:list` and `mcp:doctor` are registered through the
  package's `yiisoft/yii-console` params, so the commands appear in
  `./yii list` right after `composer require` with no application-side
  configuration. An application's own commands map merges recursively and
  wins on a name conflict; applications not using `yiisoft/config` can still
  list the three classes manually.

- New `result_json` server param (`'pretty'` default, `'compact'` opt-in):
  array/object tool results are encoded into the text content without
  indentation (`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, ~3x fewer
  context tokens) while `structuredContent` keeps being produced for array
  results. Interceptors, the tool-result cache and
  `limits.tool_result_bytes` keep seeing the raw handler result — the
  conversion happens after the interceptor chain, right before the SDK's own
  formatter would run. Anything but `'pretty'`/`'compact'` fails at config
  load.

- The OpenAPI bridge gained an in-process executor for bridging the
  application's own API: `openapi.executor => 'psr15'` with
  `openapi.handler` (a `Psr\Http\Server\RequestHandlerInterface` FQCN)
  builds the same request the HTTP executor would send — method, URI,
  headers, delegated headers, JSON body — and calls the handler in-process:
  no network I/O, one FPM worker instead of two under php-fpm. Optional
  `openapi.request_attributes`
  (`OpenApi\ExecutionRequestAttributesInterface`) maps the resolved
  `ExecutionIdentity` to request attributes on the nested request, and
  optional `openapi.in_process_scope` (`OpenApi\InProcessScopeInterface`)
  gets `enter()`/`leave()` calls around the nested `handle()` — `leave()`
  runs even when the nested call throws — so the application can reset the
  request-scoped state the outer MCP request left behind. Response size
  cap, error mapping, `opaque_errors` and dry-run previews are identical to
  HTTP mode; request assembly and response decoding live in shared
  `OperationRequestBuilder`/`OperationResponseDecoder` so the two
  transports cannot drift. `mcp:doctor` requires the PSR-17 server-request
  factory and the configured handler instead of the PSR-18 client in this
  mode.

## 2.3.0 — 2026-09-08

- `OpenApi\Exception\InvalidToolArgumentException` is thrown by every guard on
  a bridged call's arguments, and `BridgedToolHandler` now converts only it and
  `OperationFailedException` into a caller-visible tool error. The previous
  `InvalidArgumentException` catch was wide enough to include the PSR-17/PSR-18
  stack's own failures — an unparseable request URI, a delegated header name
  that is not RFC 7230 compatible — whose messages quote the base URL or the
  offending header; those reached the MCP client as if the agent's own
  arguments were at fault. They now stay behind the SDK's generic internal
  error.

- `OpenApi\OpenApiBridgeFactory::create()` builds a configured
  `OpenApiServerConfigurator` from a spec (file path, http(s) URL or decoded
  document), a base URL, PSR-18/PSR-17 services and the operation allow-list —
  so the bridge is usable without a Yii3 application. `SpecIndex` and
  `HttpOperationExecutor` stay `@internal`: Psalm's `@internal` is
  namespace-scoped, so the factory constructs them while a consumer never
  references one. `McpServerComponentResolver` now calls the same factory, so
  the config-plugin path and a standalone server assemble the bridge
  identically.
- Bridged tool failures now name the tool the client actually called instead
  of the upstream `operationId` — under `tool_names` those differ, and the
  rename is precisely what hid the operationId from the agent. Applies to HTTP
  failures, the response-cap refusal and every argument guard. The dry-run
  preview payload still reports `operationId`: it documents the upstream
  request rather than the call the client made.
- Those messages now reach the client at all. `BridgedToolHandler` rethrows
  `OperationFailedException` and the argument `InvalidArgumentException`s as
  the SDK's `ToolCallException`, which is the only exception type
  `CallToolHandler` turns into a tool-error envelope carrying the message;
  everything else became a generic `Error while executing tool` with the text
  dropped — which also made `opaque_errors` indistinguishable from its own
  opposite.

- `openapi.multi_segment_path_params` opts a named path parameter into
  values carrying that many `"/"`-separated segments, for upstreams that
  identify a resource by a nested path and accept it percent-encoded
  (GitLab's `group/project` → `group%2Fproject`, which the bridge previously
  could not call at all). Empty by default: with no parameter opted in,
  path-argument validation is unchanged. The opt-in allows the separator and
  nothing else — `..`, a backslash, an empty value and a bare `.` stay
  rejected, every segment must match `[A-Za-z0-9_][A-Za-z0-9_.-]*`, and the
  limit must be an integer from 1 to 20 — a string, float or out-of-range
  value fails at server build time rather than being coerced. Neither the charset nor that ceiling is
  configurable: a multi-segment value no longer pins the request to the
  allow-listed route, and the segment cap is what bounds it.

- Internal only: property-based tests via `rasuvaeff/property-testing-testo`
  for the six classes whose contracts are invariants rather than fixed cases —
  `Utf8::cut()`, `OpenApi\ToolNameValidator`, `OpenApi\JsonPointerResolver`,
  `Interceptor\ArgumentMasker`, `Visibility\DeclarativeToolVisibility` and
  `Interceptor\SessionBudgetInterceptor` (model-based, over generated
  call/re-initialize sequences). `Utf8Test` already asserted these invariants
  over five hardcoded strings; the generators supply the input space it was
  missing. The tool-name property is stated as charset plus length rather than
  by re-running the class's own pattern, so it fails if the `\z` anchor ever
  becomes `$` and a trailing newline starts being accepted. CI gains
  `ext-mbstring` (required by property-testing) and a cached property
  regression corpus, so a falsified property replays its counterexample on the
  next run. No production code and no public API changed.
- Internal only: the `Coverage & Mutation` job now has its own narrow change
  filter (`src tests composer.json testo.php infection.json5`) instead of
  sharing the broad one — a docs, `examples/` or workflow edit no longer pays
  a full mutation run. `infection/infection` moved from `^0.33` to `^0.35`
  (single major, so `Prefer lowest` actually exercises the lower bound).
- Internal only: `release.yml` caught up with the monorepo template. It now
  refuses to publish a Release for a tag that is not an ancestor of `master`
  or whose matrix build did not pass (`build.yml` never runs on a tag push, so
  nothing checked this before), matches the changelog section as text rather
  than as a regex, passes the notes through a file instead of a
  `GITHUB_OUTPUT` heredoc that a matching line could truncate, and creates the
  release with `--verify-tag` so `gh` cannot invent a missing tag from the
  default branch.
- Internal only: the codebase is `rector` clean again — `ToolCallException`
  now carries the original exception's code, and two test call sites lost a
  redundant null named argument and gained a named literal.

## 2.2.1 — 2026-08-12

- Internal only: the `Server` definition in `config/di.php` is no longer a
  220-line closure. Component resolution moved to `McpServerComponentResolver`
  and construction to `McpServerAssembler` (both `@internal`), passing a typed
  `McpServerComponents` between them; `config/di.php` keeps the same service
  and params contracts. Container lookups now assert the resolved instance
  matches the requested class instead of trusting an unchecked cast — a
  misconfigured application service fails with a `LogicException` naming it
  rather than later, somewhere else — the one deliberate behaviour change, on
  the invalid-configuration path only. No public API changed, and a valid
  configuration builds the same `Server`. The extraction also exposed the former closure to Infection for the
  first time (1584 → 1666 mutants), so the mutation gate rose to 97.
- Development only: the codebase is `rector` clean again (7 files had drifted —
  a redundant null check, two test doubles that can be `readonly`, two
  locally-called static test helpers, and named arguments repeating a default),
  and `make release-check` no longer dies at `bc-check` with exit 128. The
  composer chain shells out to `git`, which refused the bind-mounted repository
  as "dubious ownership"; the target now configures `safe.directory` the way the
  standalone `make bc-check` already did. No runtime behaviour changed.

## 2.2.0 — 2026-07-29

- Documented argument autocompletion (`completion/complete`): the
  `#[CompletionProvider]` forms (`values` / `enum` / a container-resolved
  provider class), the fact that the capability is advertised automatically,
  that visibility applies to it and that interceptors do not — plus a runnable
  `examples/completions.php`. No code change — the SDK has served this all
  along; it was simply never written down.
- Corrected the advertised MCP protocol revision in both READMEs: the SDK
  answers `initialize` with **2025-11-25** (its own default) regardless of what
  the client requests, not the documented 2025-06-18.
- `Testing\McpTester` now claims the protocol revision the SDK actually
  advertises (read from `MessageInterface::PROTOCOL_VERSION` instead of a
  hardcoded string), so the test client and the server under test can no longer
  silently disagree.
- Documented that `resources/subscribe` is advertised by the SDK and recorded
  per session, but `notifications/resources/updated` is never emitted — under
  PHP-FPM nothing outlives the request to push from. Known gap, now stated
  instead of implied.

- **`Resource\ResourceUpdateNotifier`** — sends `notifications/resources/updated`
  to the calling session from inside the request that changed the resource
  (takes the SDK's `RequestContext`). The subscription is checked first, so an
  unsolicited notification never reaches a client that did not subscribe;
  `SubscriptionManagerInterface` is bound in `config/di.php` and shared with the
  SDK's subscribe/unsubscribe handlers, so swapping it moves both sides.
- **New server-wide params:** `instructions` (free-form "how to use this server"
  text served in `initialize`), `pagination_limit` (page size for every list
  method — applied to the SDK's handlers and this package's filtering ones alike,
  so they can never page differently) and `protocol_version` (pins the advertised
  revision; an unsupported value fails at config load, not at runtime).
- `McpServerFactory` gained the matching optional constructor arguments
  (`instructions`, `paginationLimit`, `protocolVersion`, `subscriptionManager`)
  and the `DEFAULT_PAGINATION_LIMIT` constant. All additive.

## 2.1.0 — 2026-07-29

- **MCP Apps (`io.modelcontextprotocol/ui`).** Interactive HTML applications
  served as `ui://` resources and rendered by the client in a sandboxed
  iframe. `Apps\McpAppsConfigurator` announces the extension and registers
  declarative apps; `Apps\AppDefinition` is the value object behind them
  (HTML as a string or a `Closure(): string` re-evaluated on every read).
  New `apps` params block: `enable` alone announces the extension for
  attribute-based apps (`#[McpResource]` with a `ui://` URI), a non-empty
  `definitions` list also enables it. Tool↔app linking through `UiToolMeta`
  in a tool's `_meta` works out of the box. `mcp:doctor` gains an `mcp_apps`
  check that parses every declarative definition, so a malformed one is
  reported even when the server-build check is skipped.
- **[security] `completion/complete` now obeys prompt and resource
  visibility.** The SDK serves argument autocompletion straight off the
  registry, bypassing the reference handler where visibility lives, so a
  prompt hidden from a session still returned completions for its arguments —
  leaking both the suggested values and the capability's existence (a hidden
  prompt answered, a missing one errored). `Visibility\FilteredCompletionCompleteHandler`
  decorates the SDK handler and reports a hidden prompt or resource template
  as not found, byte-identical to a missing one. Only servers that configure
  `prompt_visibility` / `resource_visibility` were affected; no configuration
  change is needed.

## 2.0.0 — 2026-07-27

Security-hardening pass over the 2026-07-26 external review (REVIEW-2026-07-26).
Several changes are **breaking** — see `UPGRADE.md`.

- **[breaking, security] Sessions are bound to the client that created
  them.** The SDK only checks that a presented `Mcp-Session-Id` exists, so
  any authenticated client could act inside — or DELETE — another client's
  session by replaying its id (verified end-to-end). `McpAction` now stamps
  the resolved client id into the session as an immutable owner at
  `initialize` and verifies it on every POST/DELETE before the transport
  runs; a foreign or ownerless session gets the SDK's own 404 shape,
  indistinguishable from an expired one. `InterceptingReferenceHandler`
  enforces the same binding as defence in depth (before visibility) and
  throws the new `Exception\SessionOwnershipException` on a mismatch.
  Sessions created before the upgrade have no owner and are rejected for
  authenticated clients — clients simply re-initialize.
- **[security] Client identity now travels with the session, not through
  process state.** The session's immutable owner is the primary identity
  source for capability calls; the process-local `ClientIdentityContext` is
  only a fallback for sessions without a recorded owner. This keeps
  attribution correct in concurrent/Fiber-interleaving runtimes, where the
  static slot could observe another request's id.
- **[breaking, security] `CachingToolCallInterceptor` requires a cache
  namespace and uses typed key material.** Two applications sharing one
  cache backend (a common Redis) with same-named tools could read each
  other's results; a real client literally named `anonymous` shared a
  partition with identity-less (stdio) callers. The key is now derived from
  a versioned, typed JSON structure (namespace, client id as `null|string`,
  tool, identity, canonicalized arguments). The namespace comes from the
  new `cache.namespace` param, defaulting to `server_name`. All previously
  cached entries miss once after the upgrade (by design — the format
  version is part of the key).
- **[breaking] `ToolCallLimiterInterface::allow()` takes `?string
  $clientId`.** Absence of identity is typed, never spelled as a reserved
  string; `RateLimitInterceptor` lost its `$fallbackClientId` parameter and
  passes `null` through — how anonymous calls are bucketed is the
  application limiter's decision.
- **[security] `StaticSecretResolver` rejects a secret shared by two client
  ids** (and a duplicate within one client's list): resolution returns the
  first match, so a shared secret silently attributed one client's calls —
  audit, rate limits, cache partitions, session ownership — to the other.
- **[security] Capability-name collisions fail the build on every
  registration path.** `McpServerFactory` now always installs a
  duplicate-guarding registry decorator: a tool/resource/template/prompt
  registered twice (attribute classes, configurators, the OpenAPI bridge,
  Markdown prompts — any combination) throws the new
  `Exception\DuplicateCapabilityException` instead of the SDK's silent
  last-write-wins that left name-keyed rules (visibility, cache, RBAC,
  audit) describing a vanished handler. The reserved-names handshake stays
  for its earlier, more specific error messages.
- **[breaking, security] The default session store is owner-only and
  application-specific.** The SDK's `FileSessionStore` creates a `0775`
  directory and umask-mode (`0644`) files — another OS user could read
  session JSON (client metadata, replayable session state). The new
  `Session\PrivateFileSessionStore` creates the directory `0700` (chmod
  after mkdir, immune to the umask) and clamps session files to `0600`;
  the default directory is now derived from `server_name`
  (`yii3-mcp-sessions-<slug>-<hash>`), so two applications on one host no
  longer share it. `mcp:doctor` fails the session-directory check when the
  directory is accessible to group/others, not only when it is unwritable.
- **[security] OpenAPI upstream responses are bounded before allocation.**
  `HttpOperationExecutor` used to materialize the whole body
  (`(string) $body` + `json_decode`) before any size check could run. It now
  reads incrementally and fails the call the moment the body crosses the new
  `openapi.max_response_bytes` cap (default 4 MiB); an advertised size over
  the cap is rejected without reading a byte, JSON decoding is depth-capped,
  and the error-path read is capped at excerpt size.
- **[security] Prompt substitution is budgeted before it happens.** One
  `prompts/get` argument is inserted at every occurrence of its placeholder
  (N-fold amplification). The expanded size is now computed arithmetically
  and checked against the new `limits.prompt_result_bytes` param (default
  1 MiB, 0 = unlimited) before the substituted string is built.
- **[breaking, security] Spec-fetch and operation-call credentials are
  separate scopes.** `openapi.headers` used to be sent to the spec host
  too — with `spec_path` and `base_url` on different origins, the API token
  went to the spec server. `headers` now authenticates operation calls
  only; the spec fetch uses the new `openapi.spec_headers` (empty by
  default). `SpecLoader` additionally rejects a spec URL embedding userinfo
  credentials, and `mcp:doctor` redacts userinfo from any URL it prints.
- **[security] The OpenAPI document itself is resource-bounded.** Size cap
  (10 MiB) for URL and file sources (the URL fetch reads incrementally),
  and `$ref` inlining now runs under an explicit node budget on top of the
  existing depth limit — a hostile or degenerate remote spec cannot make
  indexing recurse or allocate without bound.
- **[new] `openapi.opaque_errors`** suppresses the upstream error-body
  excerpt in bridged failures for service-token deployments where the
  upstream's error details are not the MCP caller's to see.
- `SpecIndex` decomposed into focused collaborators (`JsonPointerResolver`,
  `OutputSchemaProjector`, `OperationContractValidator`, all `@internal`) so
  resource limits and trust decisions each live in one place. No behavior
  change beyond the new budgets above.
- The package's only Psalm suppression is gone: `stubs/Tool.phpstub` corrects
  the SDK's inaccurate `ToolInputSchema` docblock instead of suppressing
  `ArgumentTypeCoercion`.
- `Prompts\PromptFile` restores its error handler in a `finally`;
  `Testing\SchemaSnapshot` writes via temp-file + atomic rename (a crash can
  no longer leave a truncated snapshot); `mcp:list` states that it shows the
  default (unauthenticated) capability view; `mcp:doctor` truncates and
  redacts exception details and no longer promises the impossible about
  third-party exception messages; `ResponseSizeLimitInterceptor` documents
  its raw-bytes-vs-wire-bytes semantics.
- A bridged tool whose name collides with an attribute tool's now fails the
  server build instead of vanishing. The SDK's registry is last-write-wins
  and its loaders register explicit tools (the OpenAPI bridge) *before*
  reflected ones (`#[McpTool]`), so the attribute tool won and the bridged
  tool silently never appeared in `tools/list` — easy to hit now that
  `tool_names` and `OperationModifierInterface` can rename anything.
  `McpServerFactory` reserves the attribute tools' names and passes them to
  any configurator implementing the new
  `ReservedToolNamesAwareInterface` (implemented by
  `OpenApiServerConfigurator`) before `configure()` runs.
- Truncation no longer splits a multi-byte character. Both places that cut a
  string short — `ResponseSizeLimitInterceptor` (`limits.tool_result_bytes`)
  and the upstream error-body excerpt in the OpenAPI bridge — used a byte-wise
  `substr`, so any non-ASCII payload could end in a half-written UTF-8
  sequence. The SDK encodes the JSON-RPC response with `JSON_THROW_ON_ERROR`
  and drops an unencodable one silently on the Streamable HTTP transport, so a
  successful tool call could simply never reach the client. The size limit
  stays a byte budget: a character that does not fit whole is dropped and the
  truncation marker now reports the bytes actually kept.
- OpenAPI bridge: an upstream error body that is not valid UTF-8 (a legacy
  encoded error page, a binary payload) is reported as
  `<non-UTF-8 response body, N bytes>` instead of being embedded verbatim —
  it would have made the tool-error envelope unencodable regardless of length.
- `CachingToolCallInterceptor`: the cache key now also includes the resolved
  `ExecutionIdentity` when `openapi.identity_provider` is configured —
  delegated upstream credentials can make results identity-specific below
  the client-id level, and a key partitioned by client id alone could serve
  one end user's upstream response to another. An identity provider failure
  fails closed for cached tools (a cache outage still fails open). The key
  is also shortened to PSR-16's guaranteed 64 characters (truncated sha256)
  so strict cache implementations no longer silently disable caching;
  previously written entries are orphaned until their TTL expires.
- `OpenApi\SpecLoader`: its own cache key (for the fetched OpenAPI document,
  distinct from `CachingToolCallInterceptor`'s tool-result cache above) is
  now also shortened to PSR-16's guaranteed 64 characters — it was missed
  when the tool-result cache key was fixed and would silently disable
  document caching on a strict PSR-16 implementation.
- OpenAPI bridge: a dry-run-enabled operation now rejects a
  present-but-non-boolean `dryRun` value with an error instead of executing
  the real call — a malformed preview intent must never become a real write.
- OpenAPI bridge: a path argument is rejected at call time when it is empty
  or `.`, or when it *contains* `..`, `/` or `\`. `rawurlencode` keeps dots
  verbatim and encodes `/` as `%2F`, which upstreams that decode before
  normalizing the path hand back as a real separator, so comparing the value
  against `.`/`..` for equality was narrower than the escape it was meant to
  prevent — `../..` and `x/..` passed it. An empty value turns an
  allow-listed item route into the collection route. Trade-off: an
  identifier containing `..` can no longer be used as a path argument;
  single dots (`v1.2`) still can.
- OpenAPI bridge: an operation whose *static* path (the OpenAPI Path Item
  Object key itself, not a `{param}` argument) does not start with `/` is now
  skipped when the spec is indexed, instead of being bridged. Without the
  leading slash, `HttpOperationExecutor` (which builds the request URL as
  `baseUrl . path` with no separator) would splice the path into the host —
  `https://api.test` + `evil.com/x` became `https://api.testevil.com/x`, a
  different host, contacted with this bridge's delegated credentials. The
  OpenAPI spec itself requires the leading slash, so this only rejects a
  non-conformant document.
- OpenAPI bridge: an `outputSchema`'s `additionalProperties` with an empty
  object schema (`{}`) is now omitted instead of being emitted as `[]` on the
  wire — the same "empty map serializes as an array" hazard already fixed for
  `properties`. JSON Schema requires `additionalProperties` to be a boolean or
  a schema object; a JSON array made schema-validating MCP clients reject the
  whole `tools/list`.
- OpenAPI bridge: the dry-run preview mirrors the real-send condition for
  `body` — a stray `body` argument on a bodyless operation is no longer
  shown as if it would be sent.
- `Interceptor\ArgumentMasker`: the default sensitive-key list now also
  covers the OAuth and key spellings its exact-match comparison would have
  let through — `access_token`/`accessToken`, `refresh_token`/`refreshToken`,
  `client_secret`/`clientSecret`, `private_key`/`privateKey` and
  `authorization`. Audit/telemetry bridges will mask more arguments than
  before.
- The OpenAPI `identity_provider` is no longer resolved from the container on
  servers that configure neither the bridge nor the tool cache.
- Documented two trust boundaries that were implicit: a `tag:` visibility
  rule is only as trustworthy as the OpenAPI document it reads tags from (a
  URL spec that drops a tag disarms a `tag:` deny rule), and the tool cache
  key identifies the MCP client, not the application user behind it — a tool
  whose result depends on the logged-in user needs
  `openapi.identity_provider` before it is safe to cache.
- `Interceptor\ArgumentMasker`: the default sensitive-key list now also
  covers the common API-key spellings `apikey` (matches `ApiKey`
  case-insensitively), `api-key` and `x-api-key`.
- `Interceptor\ArgumentMasker`: the default sensitive-key list now also
  covers `pass`, `pwd`, `auth`, `bearer`, `jwt`, `cookie`, `id_token`,
  `session_token`, `auth_token` and the kebab spelling `access-token` —
  industry-standard credential/token names the previous list missed.
- OpenAPI bridge: `HttpOperationExecutor` rejects a base URL with embedded
  credentials (userinfo) or a query string/fragment at construction —
  dry-run previews return the full URL to the caller, so the base URL must
  never carry credentials.
- Add `openapi.dry_run` (`dryRunOperations` on `OpenApiServerConfigurator`):
  an operationId in the list gets an extra `dryRun` boolean input argument.
  Calling with `dryRun: true` returns the request that would be sent
  (`operationId`, `method`, `url`, `body`) as text, without sending it and
  without upstream headers leaving the process. Fail-closed by construction:
  the check is a second boolean threaded from the handler into the executor,
  so a `dryRun` argument on a non-enabled operation is always ignored.
  Orthogonal to `safe_methods_only` — does not expose an operation the
  safety gate would otherwise reject.
- Bump `mcp/sdk` to `~0.7.0` (from `~0.6.0`). Verified empirically (full
  build + mutation + bc-check), not just from the changelog: every SDK class
  this package depends on (`Tool`, `ToolAnnotations`, `Registry`,
  `NameValidator`) is unchanged between the two versions.
- Add `Interceptor\ResponseSizeLimitInterceptor` (`limits.tool_result_bytes`
  param): guards against a tool result burning an agent's context window.
  A string result over the limit is truncated with a marker; any other
  result (array, object) is rejected instead.
- Add `Interceptor\CachingToolCallInterceptor` (`cache.tools` param, PSR-16):
  caches successful tool results per client, opt-in by tool name with a
  TTL. The cache key always includes the resolved client id.
- OpenAPI bridge: advertise every `GET` operation with `readOnlyHint: true`,
  and propagate OpenAPI `tags` into the served tool's `_meta`
  (`{"rasuvaeff/yii3-mcp": {"tags": [...]}}`).
- Add a `tag:` prefix to `Visibility\DeclarativeToolVisibility` patterns,
  matching a tool's tags (from `_meta`) instead of its name — a tool with no
  tags never matches a `tag:` pattern.
- Add `OpenApi\OperationModifierInterface` (`openapi.operation_modifier`
  param): a per-operation customization hook, applied after the
  `tool_names` rename, for changing a bridged tool's description,
  annotations, or name without writing a full
  `ServerConfiguratorInterface`. `OpenApi\Operation` is now `@api` to serve
  as its read-only context.
- Add `openapi.tool_names` (`toolNames` on `OpenApiServerConfigurator`): rename
  an operationId into an LLM-friendly MCP tool name. The allow-list, handler
  execution and delegated-header calls stay keyed by operationId — only the
  served tool name changes.
- Reject an `operationId` that cannot serve as an MCP tool name
  (`^[A-Za-z0-9._/-]{1,64}$`) at build time with `InvalidSpecException`,
  instead of relying on `mcp/sdk`'s registration-time warning (which does
  not stop the tool from being registered). The same check applies to a
  `tool_names` rename.
- Treat a `null` argument for an OpenAPI-bridged path/query parameter as
  omitted (skipped) rather than stringified.
- Accept OpenAPI 3.1's nullable union type notation
  (`{"type": ["string", "null"]}`) on scalar parameter schemas, and
  (`{"type": ["object", "null"]}`) on the response schema advertised as
  `outputSchema`, alongside the plain 3.0 type strings.
- Known limitations reviewed and accepted, not fixed (each is a narrow edge
  case, a delegated concern, or a documented trade-off):
  - `HttpOperationExecutor::errorExcerpt()`'s UTF-8 placeholder can be
    bypassed only by an upstream error body over 2000 bytes composed
    entirely of stray continuation bytes (`0x80`-`0xBF`) — `Utf8::cut`
    backs that off to an empty string, which trivially passes the
    validity check. A real legacy-encoded body (Latin-1, CP1251) has lead
    bytes that stop the back-off well before this, so the placeholder
    fires correctly for the cases the feature actually targets.
  - Delegated/default headers are not validated for embedded CRLF; a
    conforming PSR-7 implementation (Guzzle, Nyholm) already rejects a
    CRLF-containing header value at `withHeader()` time, so this is the
    PSR-7 layer's job, not this package's.
  - `Identity\StaticSecretResolver`'s early-exit-on-first-match lookup
    reveals which configured client matched through the number of
    `hash_equals` calls made (each call itself stays constant-time). Not
    exploitable in this package's threat model — the client list is
    admin configuration, not attacker-visible.
  - `mcp/sdk`'s `DnsRebindingProtectionMiddleware::isAllowedHost()` does
    not strip a trailing dot from an FQDN (`app.example.com.` is rejected
    even when `app.example.com` is allow-listed); this lives in `mcp/sdk`,
    not in this package's code.
  - `InterceptingReferenceHandler`'s session-mirrored client id attribution
    can survive a secret's revocation from `client_secrets` until the
    session's own TTL expires — the mirror is a convenience for
    audit/telemetry, not a live-revocation check; revoking access
    immediately requires also invalidating the affected sessions.
  - Two concurrent cold-miss calls for the same cache key both execute the
    tool and both write; the second write wins. A performance
    inefficiency (one extra tool execution), not a correctness or security
    issue — the cache stays partitioned per client/identity regardless.

## 1.8.0 — 2026-07-25

- Add conditional PSR-17/18 and PSR-16 service diagnostics plus expected HTTP
  host validation to `mcp:doctor`.
- Add optional scoped PSR-16 caching for URL OpenAPI documents, including
  corrupt-cache and unavailable-cache fallback.
- Add per-call execution identity and delegated-header provider contracts for
  upstream credentials; static service-token mode now reports its trust model.
- Add a verified end-to-end MCP integration guide.

## 1.7.2 — 2026-07-25

- Reject trailing newlines in `DeclarativeToolVisibility` pattern matching:
  anchor the compiled glob-regex with `\z` instead of `$` (PCRE `$` matches
  before a trailing `\n`, which let a tool name ending in `\n` slip past an
  exact-match deny/allow pattern).

## 1.7.1 — 2026-07-25

- Fix: an OpenAPI operation without parameters and without a request body now
  serves `"properties": {}` instead of `"properties": []` in its `inputSchema`.
  `mcp/sdk` normalizes empty properties only inside `Tool::fromArray()`, which
  the bridge does not use, so clients validating the schema as a record
  (`expected record, received array`) rejected the whole `tools/list`.
- Fix: an object-typed success response declaring no properties no longer
  advertises an empty `properties` map in `outputSchema` — the key is optional
  and an empty array would serialize the same broken way.

## 1.7.0 — 2026-07-25

- Ship an AI agent skill (`resources/skills/rasuvaeff-yii3-mcp/SKILL.md` +
  `extra.skills` in composer.json): projects using the `llm/skills` Composer
  plugin get the skill synced into `.agents/skills/` automatically on install.

## 1.6.0 — 2026-07-24

- Hooks for every capability: `prompts/get` and `resources/read` (static
  resources and templates alike) get their own interceptor chains —
  `Interceptor\PromptGetInterceptorInterface` (`PromptGetContext`) and
  `Interceptor\ResourceReadInterceptorInterface` (`ResourceReadContext`,
  with the RFC 6570 template variables and the matched `uriTemplate`) —
  configured via the `prompt_interceptors` / `resource_interceptors` params
  or `McpServerFactory::create()`. Contexts carry the same session/client
  identity as `ToolCallContext`.
- Per-session prompt/resource visibility:
  `Visibility\PromptVisibilityInterface` and
  `Visibility\ResourceVisibilityInterface` (params `prompt_visibility` /
  `resource_visibility`) filter `prompts/list`, `resources/list` and
  `resources/templates/list`, and fail-closed hide direct `prompts/get` /
  `resources/read` — a hidden capability is reported as not found,
  indistinguishable from a missing one.
- `Interceptor\CallOutcome` — shared `success`/`rejected`/`error` outcome
  vocabulary for audit/telemetry bridges;
  `ToolCallException`/`PromptGetException`/`ResourceReadException` classify
  as `rejected` via `CallOutcome::fromThrowable()`.
- Existing tool-interceptor order and the `ToolCallInterceptorInterface`
  signature are unchanged.

## 1.5.0 — 2026-07-24

- OpenAPI bridge: bridged tools advertise `outputSchema` in `tools/list`
  when the operation's lowest concrete 2xx response carries an
  `application/json` schema of `type: object` — local `$ref`s resolved,
  top-level keywords canonicalized to
  `type`/`properties`/`required`/`additionalProperties`/`description`.
  Array/scalar responses and `2XX` wildcards are not advertised;
  `structuredContent` still flows for JSON object payloads either way.

## 1.4.0 — 2026-07-18

- `Testing\SchemaSnapshot::verify()` — strict CI mode: a missing snapshot
  file is an error, so a deleted or never-committed snapshot cannot yield a
  green build. `record()` deliberately (re)writes the file; the
  `MCP_SNAPSHOT_RECORD=1` environment flag switches `assert()`/`verify()`
  into record mode (the regeneration path — no more "delete the file").
  `assert()` keeps its auto-create-on-first-run behaviour.
- `mcp:doctor` (`McpDoctorCommand` + `Doctor\McpDoctor`) — configuration
  health check: endpoint secret, session directory and store round-trip,
  OpenAPI spec, server build. Stable exit codes (0 healthy, 2 config,
  3 storage, 4 upstream); `--json` machine-readable report; `--probe` opts
  into network access (URL spec fetch) — without it the check is fully
  local. Output never contains the secret or configured header values.
- New runtime dependency: `symfony/uid` (session-store probe).
- Client identity and secret rotation: the new `client_secrets` param maps
  client ids to one or SEVERAL active secrets (rotation window; a removed
  secret is revoked immediately), resolved through the new
  `Identity\SecretResolverInterface` / `Identity\StaticSecretResolver`
  (constant-time comparison). `SharedSecretMiddleware` attributes the
  resolved client id to the request; interceptors see it as
  `ToolCallContext::$clientId` and it is mirrored into the session for
  audit/telemetry bridges — the raw secret never travels past the
  middleware. The single `endpoint_secret` form keeps working as the client
  `default`; configuring both forms is a fail-fast error (also reported by
  `mcp:doctor`).
- Per-client/per-tool rate limits by delegation: implement the new
  `Interceptor\ToolCallLimiterInterface` over the application's rate limiter
  and wire the new `Interceptor\RateLimitInterceptor` into `interceptors`.
  Fail-closed: a limiter outage rejects the call instead of silently lifting
  the quota. The package deliberately ships no limiter storage.

## 1.3.0 — 2026-07-18

- `Testing\McpTester`, `Testing\SchemaSnapshot` and `mcp:list` now follow MCP
  cursors and include every page of tools, resources, resource templates and
  prompts. `McpTester` adds symmetric `listResources()`,
  `listResourceTemplates()` and `listPrompts()` helpers.
- The OpenAPI bridge now rejects unsupported URL parameter contracts at build
  time instead of publishing schemas it cannot execute: header/cookie
  parameters, non-scalar or unverifiable schemas, non-default serialization
  styles, `explode` values and `allowReserved=true`.
- Duplicate OpenAPI `operationId` values now throw `InvalidSpecException` with
  both conflicting endpoints instead of silently replacing one operation.
- A request body referenced through `components/requestBodies` now preserves
  its `required` flag in the generated MCP input schema.

## 1.2.0 — 2026-07-16

- Structured tool output documented end-to-end: `outputSchema` on `#[McpTool]`
  is served in `tools/list`, an array return is mirrored into the result's
  `structuredContent` (SDK behavior, now covered by tests, README, llms.txt
  and `examples/structured-output.php`); `Testing\SchemaSnapshot` guards
  output schemas the same way it guards input schemas.
- `Interceptor\ArgumentMasker` — shared sensitive-argument masking helper:
  `password`/`secret`/`token`/`api_key`/`credit_card` keys (configurable,
  case-insensitive) are replaced with `***` at every nesting level. One
  helper for every consumer (audit trail, telemetry, application
  interceptors) so masking semantics do not drift apart.
- `Visibility\DeclarativeToolVisibility` — tool visibility from declarative
  deny/allow name patterns with `*` wildcards, configured in params
  (`'visibility' => ['deny' => ['admin.*'], 'allow' => []]`); deny wins over
  allow, a non-empty allow list hides everything it does not match.
  Mutually exclusive with `tool_visibility` (build-time `LogicException`).
- `mcp:list --json` — full capability definitions (input/output schemas
  included) as normalized JSON (stable item order, sorted object keys) for
  CI diffs and external automation.

## 1.1.0 — 2026-07-05

- OpenAPI bridge: a non-GET operation under `safe_methods_only` now throws
  the dedicated `OpenApi\Exception\UnsafeOperationException` instead of the
  misleading `UnknownOperationException` (the operation IS in the document).
- OpenAPI bridge: an operation declaring a path and a query parameter with
  the same name — or a parameter named `body` alongside a request body — now
  throws `InvalidSpecException` at build time instead of silently collapsing
  two inputs into one tool argument.
- OpenAPI bridge: the `$ref` resolution limit now counts `$ref` hops (max 32
  per chain) instead of plain array nesting — deep schemas without references
  are no longer rejected; ref-to-ref chains resolve fully.
- Documented: external (URL/file) `$ref`s pass through unresolved; an empty
  prompts directory registers no prompts (only a missing one throws).
- `McpServeCommand` accepts an optional `TransportInterface` (a test seam;
  defaults to the stdio transport as before).
- `Testing\McpTester` now joins multi-line SSE `data:` fields per the SSE
  specification instead of reading only the first line.
- `Testing\SchemaSnapshot` fails loudly when the snapshot file cannot be
  fully written (previously a failed or partial write went unnoticed).
- `Interceptor\ToolCallInterceptorInterface` — public extension point wrapping
  every `tools/call` (attribute tools, OpenAPI bridge, configurators);
  configured via the `interceptors` params list (DI-resolved, first =
  outermost). `Interceptor\ToolCallContext` carries the tool name, arguments
  and session (`getClientInfo()`).
- `Interceptor\SessionBudgetInterceptor` — per-session `tools/call` cap
  (`session.budget` param, 0 = unlimited): an agent looping inside one session
  gets an explanatory MCP tool error instead of unlimited calls.
- `Visibility\ToolVisibilityInterface` — per-session tool visibility
  (`tool_visibility` param): `tools/list` omits invisible tools and
  `tools/call` fail-closed rejects them before interceptors and the tool run.
  Complements build-time `ConditionalToolInterface`.
- Multi-tenant serving recipe (rasuvaeff/yii3-tenancy) in the README:
  middleware order, per-tenant session-store isolation, tenant-driven
  visibility; the shared secret stays global (documented trade-off).
- `McpServerFactory::create()` accepts `interceptors` and `toolVisibility`
  (third/fourth arguments, backwards-compatible).
- `configurators` params list: FQCNs implementing
  `ServerConfiguratorInterface`, DI-resolved and applied after the core's own
  prompts/openapi configurators. Generic extension point for companion packages
  and app-specific server setup (mirrors the `interceptors` params pattern).

## 1.0.1 — 2026-07-04

- `McpListCommand` (`mcp:list`) — console introspection of every served
  tool/resource/resource-template/prompt with argument summaries, through the
  same in-process JSON-RPC path a real client uses.
- `Testing\SchemaSnapshot` — contract canary: a committed JSON snapshot of all
  served capability schemas; drift fails the build until the snapshot is
  regenerated deliberately.
- `examples/` now covers every mode: stdio transport, conditional
  registration, Markdown prompts, OpenAPI bridge.
- `ROADMAP.md` — published post-1.0 direction.

## 1.0.0 — 2026-07-04

- Initial release: MCP (Model Context Protocol) server integration for Yii3
  over the official `mcp/sdk`.
- `McpServerFactory` — reads the SDK's `#[McpTool]`/`#[McpResource]` attributes
  off listed tool classes and registers `[class, method]` handlers resolved
  through the Yii3 DI container.
- `McpAction` (PSR-15) serves the Streamable HTTP transport with configurable
  allowed hosts (DNS-rebinding protection); `McpServeCommand` serves stdio.
- `SharedSecretMiddleware` guards the endpoint with clear 401/503 responses.
- `ConditionalToolInterface` for runtime tool gating and
  `ServerConfiguratorInterface` for custom server setup.
- OpenAPI bridge: `OpenApi\OpenApiServerConfigurator` + `OpenApi\SpecLoader`
  expose allow-listed REST operations as MCP tools, with a `safe_methods_only`
  read-only guard.
- `Prompts\MarkdownPromptsConfigurator` — a directory of `*.md` files served as
  MCP prompts.
- `Testing\McpTester` for exercising the server in tests.
- Exceptions in `Exception\`, `OpenApi\Exception\`, and `Prompts\Exception\`.
