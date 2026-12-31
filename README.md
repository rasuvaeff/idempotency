# rasuvaeff/idempotency

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/idempotency.svg?label=stable)](https://packagist.org/packages/rasuvaeff/idempotency)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/idempotency.svg)](https://packagist.org/packages/rasuvaeff/idempotency)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/idempotency/build.yml?branch=master)](https://github.com/rasuvaeff/idempotency/actions)
[![Static analysis](https://img.shields.io/badge/psalm-level-1-blue)](https://psalm.dev)
[![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)](https://github.com/rasuvaeff/idempotency)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/idempotency/php)](https://packagist.org/packages/rasuvaeff/idempotency)
[![License](https://img.shields.io/packagist/l/rasuvaeff/idempotency.svg)](https://github.com/rasuvaeff/idempotency/blob/master/LICENSE.md)
[Русская версия](README.ru.md)

Idempotency key middleware for PSR-15 applications, with no framework dependency. Prevents duplicate processing of POST/PUT/PATCH requests.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can feed to the LLM.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Requirements

- PHP 8.3 – 8.6
- `psr/clock` ^1.0
- `psr/http-message` ^2.0
- `psr/http-server-middleware` ^1.0

## Installation

```bash
composer require rasuvaeff/idempotency
```

## Usage

### Basic setup

```php
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Idempotency\InMemoryIdempotencyStorage;
use Rasuvaeff\Idempotency\RequestAttributeScopeResolver;

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: new InMemoryIdempotencyStorage($clock),
    responseFactory: $responseFactory,
    clock: $clock,
    // required: who a key belongs to. See "Caller scoping" below
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
    ttlSeconds: 3600,
);
```

### How it works

| Scenario | Result |
|---|---|
| No idempotency key, `PassThrough` policy | Request passes through |
| No idempotency key, `Reject` policy, or an extractor that requires one | 400 Bad Request |
| First request with key | Handler processes, response stored. Header: `Idempotency-Replay: false` |
| Same key + same payload | Stored response replayed (handler not called). Header: `Idempotency-Replay: true` |
| Same key + different payload | 422 Unprocessable Content |
| Same key + same payload while first request is still processing | 409 Conflict, with a `Retry-After` header when the storage implements `ClaimedDeadlineProvider` |
| Same key + different payload while first request is still processing | 422 Unprocessable Content when the storage implements `ClaimedFingerprintProvider`, otherwise 409 Conflict |
| Malformed key (too long, illegal characters) | 400 Bad Request |
| Same key + same payload, different caller | Handler processes again — the two callers never share a record |
| Non-2xx handler response (3xx/4xx/5xx) | Response NOT stored — claim released, client may retry with the same key. Exception: 3xx statuses listed in `cacheableRedirectStatuses` are stored and replayed like a success. If `release()` throws, the response is still returned and the key answers 409 until the storage's claim deadline |
| Handler throws, no `DomainFailureRenderer` | Claim released, throwable rethrown — retry re-runs the handler |
| Handler succeeded, but `store()` throws | `store()` is tried once more; if it fails again, the handler's response is still returned and the claim is **kept** — the side effects are committed, so freeing the key would run them twice on retry. A duplicate gets 409 until the storage's claim deadline passes, after which the key is processed as new — the same window a crashed worker leaves. The storage failure is not reported; a storage that stays down fails the next request in `load()`/`claim()` |
| Handler finished after its claim was taken over — the storage refuses the write (`store()` returns `false`) | 409 Conflict instead of the handler's own response. The claim outlived the storage's deadline, another request owns the key, and the record under it is that request's; a retry replays it, so a key never answers with two different results |
| Handler throws a domain failure, renderer configured | Rendered response stored and replayed like a success (see below) |
| Non-configured method (e.g. `GET`, `DELETE`) | Passes through untouched — idempotency applies only to `methods` (default POST/PUT/PATCH) |
| Expired record | Request processed as new |

### Failure classification

By default every throwable releases the claim, so a deterministic business
outcome (`PaymentDeclined`, `InsufficientFunds`) is re-executed on retry. To
make such a failure part of the cached outcome, give the middleware **both** a
`DomainFailureRenderer` and the classes that count as domain failures:

```php
use Rasuvaeff\Idempotency\DefaultFailureClassifier;
use Rasuvaeff\Idempotency\FailureKind;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
    domainFailureRenderer: $renderer,                     // your DomainFailureRenderer
    failureClassifier: new DefaultFailureClassifier([     // what may be cached
        PaymentDeclined::class => FailureKind::Domain,
        InsufficientFunds::class => FailureKind::Domain,
    ]),
);
```

`DefaultFailureClassifier` decides, in order:

| Throwable | Kind | Effect |
|---|---|---|
| Implements `RetryableFailure` | `Infrastructure` | Claim released, retry re-runs the handler |
| Matches a declared class (`instanceof`, declaration order) | as declared | `Domain`: rendered, stored, replayed for the whole TTL |
| Everything else | `Infrastructure` | Claim released, retry re-runs the handler |

Without declared classes nothing is cached, even with a renderer: a lost
connection and a declined payment are both plain exceptions, and a wrong guess
would replay the lost connection until the record expires. `RetryableFailure`
marks the transient members of a declared family, a gateway timeout extending
your payment exception, for example. Both `Bug` and `Infrastructure` release the
claim and rethrow; the distinction is for your own reporting.

The middleware caches exactly what the renderer returns, so the first attempt and
every replay are byte-identical. A renderer that returns `null` declines the
failure: the claim is released and the original throwable is rethrown. Without a
renderer nothing changes — every throwable stays retryable.

Only the throwing path is classified. A handler that *returns* a 4xx response
still releases the claim.

### Post/Redirect/Get forms

A server-rendered form typically answers POST with `303 See Other` — redirect
to the page that shows the result. That redirect is the *outcome*, but by
default it is not a 2xx, so the claim is released and a retry under the same
key (double click, a browser resubmit after a slow network) re-runs the handler
and writes a second record. Only the concurrent duplicate was protected.

List the statuses that mean "done, look over there" to have them cached and
replayed exactly like a success:

```php
use Rasuvaeff\Idempotency\IdempotencyMiddleware;

$middleware = new IdempotencyMiddleware(
    // ... keyExtractor, storage, responseFactory, clock, scopeResolver ...
    cacheableRedirectStatuses: [303],
);
```

- The stored and replayed snapshot keeps the `Location` header and the body;
  the replay carries `Idempotency-Replay: true` like any other replay.
- Every value must be a 3xx code and unique — anything else throws
  `InvalidArgumentException` at construction.
- Only what you list changes. A login redirect (302) or an access-denied
  redirect is never pinned to a key unless you list it — deliberately, because
  a redirect can mean either "done" or "go elsewhere first", and only the
  application knows which.
- `Set-Cookie`, `Date` and hop-by-hop headers stay excluded from the snapshot —
  the built-in deny-list cannot be switched off — so a replayed redirect never
  touches the session.

### Caller scoping

`scopeResolver` has no default, on purpose. A keyspace shared by every caller
lets one client replay another client's cached response — and the replay path
returns the stored response without ever entering the handler, so it never
reaches the handler's authorization checks either. The same gap lets a client
occupy someone else's key and lock them out for the whole TTL.

```php
use Rasuvaeff\Idempotency\RequestAttributeScopeResolver;

// the authenticated principal your auth middleware put in the request attribute
scopeResolver: new RequestAttributeScopeResolver(attribute: 'user');

// the attribute holds a user object rather than an identifier
scopeResolver: new RequestAttributeScopeResolver(
    attribute: 'user',
    identity: static fn (mixed $user): ?int => $user?->getId(),
);
```

A request with no principal resolves to the `anonymous` namespace, which every
anonymous caller shares — there is no identity to separate them by. Do not put
caller-private data behind an idempotent endpoint reachable anonymously. The
namespace is tagged by caller state (`caller:identity:<id>` against
`caller:anonymous:<name>`), so an authenticated caller whose identifier happens
to read `anonymous` never lands in it.

**Opt-out.** `SharedKeyspaceScopeResolver` puts every caller in one keyspace,
so nothing separates one client from another. It is safe only when a single principal can
reach the middleware — a single-tenant deployment, an internal service with one
trusted client, or an endpoint whose responses hold nothing caller-private.

```php
use Rasuvaeff\Idempotency\SharedKeyspaceScopeResolver;

scopeResolver: new SharedKeyspaceScopeResolver();
```

### Endpoint scoping

A key also identifies the request but not the endpoint, so the same key sent to
two endpoints would collide on one record. `CompositeScopeResolver` stacks the
endpoint namespace on top of the caller:

```php
use Rasuvaeff\Idempotency\CompositeScopeResolver;
use Rasuvaeff\Idempotency\IdempotencyScope;
use Rasuvaeff\Idempotency\RequestTargetScopeResolver;

// caller + "METHOD /path" — what rasuvaeff/yii3-idempotency builds by default
scopeResolver: new CompositeScopeResolver(
    new RequestAttributeScopeResolver(attribute: 'user'),
    new RequestTargetScopeResolver(),
);

// caller + an explicit namespace shared by related endpoints
scopeResolver: new CompositeScopeResolver(
    new RequestAttributeScopeResolver(attribute: 'user'),
    new IdempotencyScope('orders'),
);
```

The storage key becomes `sha256(scope . "\0" . key)` — a fixed 64 characters, so
a long-but-valid client key can never be pushed past the 255-character limit.
Stored keys are therefore opaque: scoping trades greppable keys for collision
freedom. A scope name that would itself exceed 1024 characters (a long path, a
long principal identifier, several dimensions joined) is collapsed to its hash
rather than rejected, so request data cannot turn a request into a 500 by its
length alone. Other resolution failures — an attribute holding a value the
resolver cannot stringify, for example — still surface as errors: they are
deployment mistakes, not client input.

Each dimension is length-prefixed before the parts are joined (`21:caller:identity:alice | 16:POST /api/orders`),
so the separator appearing inside a name cannot make two different compositions
resolve to one scope.

### Keys from the payload

For queue handlers and command-bus consumers the key lives inside the payload
rather than in a header:

```php
use Rasuvaeff\Idempotency\PayloadIdempotencyKeyExtractor;

$extractor = new PayloadIdempotencyKeyExtractor('command.orderId');
```

The path is read from the parsed body with dot notation. Segments are matched
literally, so a payload key containing a dot is not addressable. A value that
resolves to nothing (missing, `null`, or not a string/int) throws
`MissingKeyException`, which the middleware answers with 400; pass
`required: false` to resolve to `null` instead and let the middleware policy
decide. Code that calls an extractor on its own catches the exception itself.

### Storages and framework wiring

| Package | What it gives |
|---|---|
| `rasuvaeff/idempotency-redis` | `RedisIdempotencyStorage` over `ext-redis` or `predis/predis` |
| `rasuvaeff/idempotency-pdo` | `PdoIdempotencyStorage` over plain PDO: MySQL, MariaDB, PostgreSQL, SQLite |
| `rasuvaeff/yii3-idempotency-db` | `DbIdempotencyStorage` over `yiisoft/db` with migrations |
| `rasuvaeff/yii3-idempotency` | Yii3 config-plugin wiring of the middleware: DI definitions and the `params` keys. The container refuses to build the middleware until `callerAttribute` is set |

### Writing a storage

```php
interface IdempotencyStorage
{
    public function load(IdempotencyKey $key): ?IdempotencyRecord;
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim;
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool;
    public function release(IdempotencyClaim $claim): bool;
}
```

| Method | Contract |
|---|---|
| `load()` | The finished record, or `null`: unknown key, expired record, claim still in flight |
| `claim()` | Atomic. An `IdempotencyClaim` carrying a token only the storage reads, or `null` when the key is taken |
| `store()` | Writes where the claim still owns the key, or where the claim is gone and the key is free. `false` and no change when another claim or record holds the key |
| `release()` | Removes this claim only. `false` when it is no longer there |

The token travels with the request, not inside the storage object: one storage
instance serves any number of concurrent requests, and a claim taken over after
its deadline can neither overwrite nor release the new owner's.

## Public API

| Class | Description |
|---|---|
| `IdempotencyMiddleware` | PSR-15 middleware |
| `IdempotencyKey` | Validated key value object (1-255 chars, `[A-Za-z0-9._-]+`) |
| `IdempotencyFingerprint` | Request fingerprint (method + path + query + body hash) |
| `IdempotencyRecord` | Stored record with TTL |
| `IdempotencyResponse` | Captured response (status, headers, body) |
| `IdempotencyStorage` | Interface: load, claim, store, release |
| `IdempotencyClaim` | Receipt of a successful `claim()`: key, fingerprint and the storage's ownership token; handed back to `store()` and `release()` |
| `ClaimedFingerprintProvider` | Optional storage capability: the fingerprint of an in-flight claim — lets the middleware answer 422 instead of a retryable 409 when a key is reused with a different payload mid-flight |
| `ClaimedDeadlineProvider` | Optional storage capability: the deadline of an in-flight claim — lets the middleware add `Retry-After` (remaining seconds) to the in-flight 409. `RedisIdempotencyStorage` (`rasuvaeff/idempotency-redis`), `PdoIdempotencyStorage` (`rasuvaeff/idempotency-pdo`) and `DbIdempotencyStorage` (`rasuvaeff/yii3-idempotency-db`) implement it |
| `IdempotencyKeyExtractor` | Interface for key extraction strategies |
| `InMemoryIdempotencyStorage` | In-memory implementation (for testing) |
| `HeaderIdempotencyKeyExtractor` | Extracts key from request header |
| `PayloadIdempotencyKeyExtractor` | Extracts key from the parsed body by dot path |
| `IdempotencyScope` | Validated scope name; also resolves to itself. `of()` collapses an over-long name to its hash |
| `IdempotencyScopeResolver` | Interface for per-request scope resolution |
| `RequestAttributeScopeResolver` | Namespaces the key by the authenticated principal in a request attribute |
| `SharedKeyspaceScopeResolver` | Puts every caller in one keyspace — the documented opt-out |
| `CompositeScopeResolver` | Joins several scope dimensions into one |
| `RequestTargetScopeResolver` | Derives the scope from `METHOD /path` |
| `IdempotencyPolicy` | Enum: `PassThrough`, `Reject` |
| `FailureKind` | Enum: `Domain`, `Infrastructure`, `Bug` |
| `FailureClassifier` | Interface: classifies a throwable into a `FailureKind` |
| `DefaultFailureClassifier` | Classifier by declared classes; what is not declared stays retryable |
| `RetryableFailure` | Marker interface for exceptions a retry may resolve |
| `DomainFailureRenderer` | Interface: renders a domain failure into a cacheable response |
| `MissingKeyException` | Thrown by an extractor when a required key is absent; the middleware answers 400 |

## Security

- Keys are namespaced by the caller: `scopeResolver` is a required constructor argument, so a keyspace shared across clients is a deliberate, documented choice (`SharedKeyspaceScopeResolver`) and never an accident. Without it one client can replay another client's cached response, and the replay path never enters the handler — never reaching its authorization checks
- `Set-Cookie`, `Date` and hop-by-hop response headers are never captured, so an identifier carried by one of *those* headers — a session cookie above all — does not end up in a storage row for the whole TTL and a stale cookie is never replayed. Identifiers in the response body or in your own headers are stored and replayed as-is: name them in `additionalExcludedResponseHeaders`, which extends the built-in list and cannot switch it off
- A malformed or missing key in an untrusted request answers 400, not 500 — a client cannot generate unhandled exceptions with a header or a payload field
- Fingerprint includes method, path, query string, and body — prevents payload substitution
- Request body stream is rewound after fingerprinting — handlers can re-read it
- Only 2xx responses **returned by the handler** are cached; non-2xx (incl. retryable 409/423/429 and any 5xx) release the claim, so a transient failure cannot be replayed for the whole TTL. Two deliberate exceptions, both opt-in: a rendered domain failure, cached at whatever status the renderer chose, and the 3xx statuses you list in `cacheableRedirectStatuses` — a redirect you did not list is never pinned to a key
- Thrown failures are cached only when you configure a `DomainFailureRenderer` **and** the classifier calls them `Domain`. Everything you did not declare, and anything marked `RetryableFailure`, releases the claim — a transient failure still cannot be pinned for the whole TTL. Classify conservatively: a failure cached as `Domain` is replayed until the record expires
- Scoping hashes the client key together with the scope, so a scope name is never echoed back and a long key cannot be pushed past the length limit
- Idempotency applies only to the configured `methods` (default POST/PUT/PATCH) — safe methods pass through
- Atomic claim prevents race conditions (in persistent storage adapters)
- TTL prevents indefinite storage

## Examples

See [`examples/`](examples/) for runnable scripts.

## Development

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
