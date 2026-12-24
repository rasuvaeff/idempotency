# Upgrade guide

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
