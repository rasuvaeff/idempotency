# Changelog

## 1.0.2 — 2026-12-31

- **Fixed:** two different results under one key. When a claim was taken over and the first `store()` of the late request threw, the refusal of the second try was ignored and the client got a result that no retry would repeat. The middleware now reads the record under the key and answers 409 unless it is the response of this request (#8).

## 1.0.1 — 2026-12-31

- Fix: a `release()` that throws no longer replaces the handler's non-2xx response with the storage error. The response is returned and the key stays claimed until the storage's claim deadline, as it already did when the handler threw (#5).

## 1.0.0 — 2026-12-25

The public API is stable from here on. See UPGRADE.md: the first item changes behaviour without an error.

- **Breaking: `DefaultFailureClassifier` calls a failure `Domain` only when its class is declared.** It used to call every `\Exception` one, so with a renderer configured a lost connection was cached and replayed until the record expired. `RetryableFailure` is now checked before the declared classes, and the constructor parameter is `kinds` (was `overrides`).
- **Breaking: a key the extractor requires and the request does not carry is answered 400**, not thrown as `MissingKeyException` out of the middleware.
- **Breaking: `ScopedIdempotencyKeyExtractor` is removed.** The middleware's `scopeResolver` does the same and cannot be left out.
- **Breaking: `RequestAttributeScopeResolver` has no default attribute**; `DEFAULT_ATTRIBUTE` is removed. A wrong name made every caller anonymous and shared one keyspace among them.
- `IdempotencyPolicy::Reject` answers 400 with a JSON body, like the other errors of the middleware.
- `IdempotencyFingerprint` rejects an empty hash, `IdempotencyRecord::create()` a TTL below one second.

## 0.1.0 — 2026-12-24

- First release under the new name. This is `rasuvaeff/yii3-idempotency` 2.3.3 moved to `rasuvaeff/idempotency`: the middleware never depended on Yii, and the name now says so. The namespace is `Rasuvaeff\Idempotency` (was `Rasuvaeff\Yii3Idempotency`); class names, responses, the storage key and the fingerprint are unchanged. The Yii3 config-plugin wiring (`config/di.php`, `config/params.php`) stays in `rasuvaeff/yii3-idempotency` 3.0, which now requires this package. There are no class aliases, and the package declares a `conflict` with `rasuvaeff/yii3-idempotency` below 3.0. See `UPGRADE.md`. The history up to 2.3.3 stays in the [yii3-idempotency changelog](https://github.com/rasuvaeff/yii3-idempotency/blob/master/CHANGELOG.md).
- **Breaking: the claim is an object, and the storage hands ownership to the caller.** `IdempotencyStorage::claim()` returns `?IdempotencyClaim` (was `bool`), `store()` takes the claim next to the record and returns `bool` (was `void`), `release()` takes the claim (was the key) and returns `bool`. Before, a storage had to remember "which claim is mine" inside itself, keyed by the idempotency key: when one storage object served two requests under the same key (Swoole, ReactPHP, AMPHP, fibers), the second claim replaced the first one's token, and a handler that outlived its claim deadline could overwrite the claim that had taken the key over. The token now travels in `IdempotencyClaim`, so a storage keeps no per-request state.
- **Changed: a response the storage refused to record is not handed out.** When `store()` answers `false` — the claim outlived its deadline and another request owns the key — the middleware returns the in-flight 409 (with `Retry-After` when the storage reports the new claim's deadline) instead of the handler's own response. A retry replays the recorded outcome, so one key never answers with two different results. The same applies to a cached domain failure. Before, `store()` returned nothing and the response went out regardless.
- `InMemoryIdempotencyStorage` follows the same contract as a persistent backend: random claim tokens, `store()` and `release()` refused for a claim that no longer owns the key.
