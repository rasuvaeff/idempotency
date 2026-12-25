---
name: rasuvaeff-idempotency
description: >-
  Prevent duplicate processing of POST/PUT/PATCH requests in PSR-15 applications with
  rasuvaeff/idempotency — IdempotencyMiddleware, IdempotencyKey,
  IdempotencyFingerprint, IdempotencyStorage, IdempotencyClaim, IdempotencyPolicy,
  IdempotencyScope, RequestAttributeScopeResolver, FailureClassifier,
  DomainFailureRenderer. Use when writing, reviewing or debugging
  idempotency-key handling, duplicate-request replay, caller/key scoping,
  domain-failure caching, or 409/422 conflict responses in a project that has
  this package installed.
---

# rasuvaeff/idempotency

PSR-15 idempotency-key middleware: stores the response of the first request
under its `Idempotency-Key` header and replays it on retries. Namespace
`Rasuvaeff\Idempotency\`.

## Safety rules — verify these on every change

1. **Method-scoped.** The middleware applies only to its configured `methods`
   (default POST/PUT/PATCH, case-insensitive). GET/DELETE and anything else
   pass through before any key or claim work — do not expect them to dedupe.

2. **Only 2xx responses are cached**, plus 3xx statuses opted into via
   `cacheableRedirectStatuses` (e.g. `[303]` for Post/Redirect/Get; default `[]`).
   Any other handler response (unlisted 3xx, 4xx — including retryable
   409/423/429 — and any 5xx) releases the claim so the
   client can retry under the same key. Never "fix" a failing retry by caching
   an error response.

   The one exception is opt-in and applies to *thrown* failures only: with a
   `DomainFailureRenderer` configured, a throwable the `FailureClassifier` calls
   `FailureKind::Domain` is rendered, stored and replayed for the whole TTL —
   but only if the renderer actually returns a `ResponseInterface`. A renderer
   returning `null` declines the failure, and a renderer that throws is treated
   the same way: the claim is released and the original throwable is rethrown.
   `DefaultFailureClassifier` calls `Domain` only the classes declared in its
   constructor; anything else, and anything implementing `RetryableFailure`,
   releases the claim. Declare conservatively — a transient
   failure mislabelled `Domain` is pinned until the record expires.

3. **Conflict semantics are fixed contract.** Same key + different payload
   fingerprint → 422; same key + same payload while the first request is still
   in flight → 409 (with `Retry-After` when the storage can name the claim's
   deadline); a different payload while in flight → 422 when the storage
   implements `ClaimedFingerprintProvider`, else 409; replay (same key + same fingerprint) → cached response, handler NOT
   called. Key format: 1-255 chars, `[A-Za-z0-9._-]+`.

   A malformed key (too long, illegal characters) coming off the request is a
   400, not an unhandled exception. So is a key the extractor requires and the
   request does not carry.

   Every key is namespaced by the middleware's required `scopeResolver` before
   it reaches storage: `sha256(scope . "\0" . key)` — a fixed 64 chars, so
   stored records are opaque. Records are separated exactly as far as scope
   names differ.

4. **The keyspace must be partitioned per caller.** `scopeResolver` has no
   default: a keyspace shared across clients lets one client replay another
   client's cached response, and the replay path returns the stored response
   without entering the handler — so it never reaches the handler's
   authorization checks either. Use `RequestAttributeScopeResolver` for a
   multi-client API, `CompositeScopeResolver` to stack the endpoint dimension
   (`RequestTargetScopeResolver`) on top. `SharedKeyspaceScopeResolver` is the
   documented opt-out and is safe only when a single principal can reach the
   middleware. Never make a shared keyspace the default again.

   `Set-Cookie`, `Date` and hop-by-hop response headers are never captured nor
   replayed — a session identifier must not sit in a storage row for the whole
   TTL, and a stale cookie must not be handed back. That built-in list is always
   applied; `additionalExcludedResponseHeaders` only extends it. Identifiers in
   the response body or in other custom headers are not covered — exclude those
   by name.

5. **Storage claim must be atomic, and the claim is the receipt.**
   `IdempotencyStorage::claim()` is a compare-and-set returning an
   `IdempotencyClaim` (or `null` when the key is taken); hand that same object
   to `store()` / `release()`. Both answer `false` when the claim no longer owns
   the key — it was taken over after its deadline — and change nothing. The
   middleware answers a refused `store()` with 409, never with the handler's
   own response. A storage keeps no per-request state.
   `InMemoryIdempotencyStorage` is a testing double — never wire it in
   production. `IdempotencyRecord::restore()` is the rehydration path storage
   adapters depend on — do not remove or bypass it.

6. **No configuration here.** This package ships no DI or params. Yii3 wiring
   lives in `rasuvaeff/yii3-idempotency` (it binds the middleware, never
   `IdempotencyStorage`); storages come from `rasuvaeff/idempotency-redis`,
   `rasuvaeff/idempotency-pdo`,
   `rasuvaeff/yii3-idempotency-db` or the application.

## Canonical usage

```php
$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor('Idempotency-Key'),
    storage: $storage,                 // IdempotencyStorage implementation
    responseFactory: $responseFactory, // PSR-17
    clock: $clock,                     // PSR-20
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'), // REQUIRED
    policy: IdempotencyPolicy::PassThrough, // or Reject => 400 without key
    ttlSeconds: 3600,
);
```

Keys can also come from the payload instead of a header:
`new PayloadIdempotencyKeyExtractor('command.orderId')` — unresolvable paths
throw `MissingKeyException`, which the middleware answers with 400, unless
constructed with `required: false`.

## Full API

The complete reference — every class, the fingerprint formula, storage
interface contract and config keys — ships with the package: read
`vendor/rasuvaeff/idempotency/llms.txt` before guessing a method name.
