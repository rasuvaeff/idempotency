# Upgrade guide

## 0.1 → 1.0

**Check this first if you pass a `DomainFailureRenderer`.** The default
classifier no longer calls every `\Exception` a domain failure. Until you
declare the classes, nothing is cached and a retry runs the handler again —
without an error telling you so:

```php
failureClassifier: new DefaultFailureClassifier([
    PaymentDeclined::class => FailureKind::Domain,
]),
```

`[\Exception::class => FailureKind::Domain]` restores the old rule, lost
connections included.

| Before | After |
|---|---|
| `RetryableFailure` was checked after the classes given to `DefaultFailureClassifier` | It is checked first: a marked exception is always retryable |
| `new DefaultFailureClassifier(overrides: …)` | The parameter is `kinds:` |
| A key required by the extractor and missing from the request: `MissingKeyException` out of the middleware | 400 with a JSON body. An error handler that mapped the exception is no longer reached |
| `IdempotencyPolicy::Reject` answered 400 with an empty body | The same status with the JSON body the other errors have |
| `ScopedIdempotencyKeyExtractor` | Removed. Pass its scope resolver to the middleware (`scopeResolver`, combined with yours through `CompositeScopeResolver`). The storage keys change, so records stored under the old ones are not replayed: a retry that spans the deployment runs the handler again |
| `new RequestAttributeScopeResolver()` read the attribute `user` | Name it: `new RequestAttributeScopeResolver(attribute: 'user')`. The constant `DEFAULT_ATTRIBUTE` is gone |
| `new IdempotencyFingerprint('')`, `IdempotencyRecord::create(ttlSeconds: 0)` | `InvalidArgumentException` |

The storage interface, the storage key and the fingerprint are unchanged:
records written by 0.1 are replayed by 1.0.

## From `rasuvaeff/yii3-idempotency` 2.3.3 to `rasuvaeff/idempotency`

The middleware moved to a package of its own; `rasuvaeff/yii3-idempotency` 3.0 keeps the Yii3 configuration and requires this package.

1. Upgrade `rasuvaeff/yii3-idempotency` to 2.3.3 first if you are on an older version, and follow its own upgrade notes.
2. **Yii3 application:** raise `rasuvaeff/yii3-idempotency` to `^3.0` together with the storage package (`rasuvaeff/yii3-idempotency-db` `^4.0` or `rasuvaeff/yii3-idempotency-redis` `^2.0`). This package conflicts with `rasuvaeff/yii3-idempotency` below 3.0, so the whole family moves in one update. The `params` keys do not change.
3. **Any other application:** `composer remove rasuvaeff/yii3-idempotency`, then `composer require rasuvaeff/idempotency`.
4. Replace the namespace in application code, configuration and tests. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3Idempotency\*` | `Rasuvaeff\Idempotency\*` |

Stored records are unchanged: the storage key, the fingerprint and the response snapshot are the same, so records written before the upgrade are replayed after it. No data migration is needed.

### One response changed

A handler that finishes after its claim was taken over (it ran longer than the storage's claim TTL, and a duplicate request claimed the key in the meantime) used to get its own response back while the storage kept the other request's. It now gets `409 Conflict`; a retry replays the recorded response. Nothing changes for a handler that finishes within the claim TTL.

### The storage contract changed

Only relevant if you implement `IdempotencyStorage` yourself or call it directly.

| Before | After |
|---|---|
| `claim($key, $fingerprint): bool` | `claim($key, $fingerprint): ?IdempotencyClaim` |
| `store($record): void` | `store($claim, $record): bool` |
| `release($key): void` | `release($claim): bool` |

- Issue a token in `claim()` and return it inside `IdempotencyClaim`; do not keep it in the storage object.
- In `store()` and `release()` act only where the stored token equals the claim's. Return `false` and change nothing when another claim or another record holds the key.
- `store()` for a claim whose row is gone still writes when the key is free, and returns `true`.
- Reject a record that is not the claim's: `if (!$claim->covers($record)) { throw new \InvalidArgumentException(...); }`.
