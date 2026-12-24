<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

/**
 * The receipt of a successful {@see IdempotencyStorage::claim()}: proof that
 * this caller, and nobody else, owns the key until the claim ends.
 *
 * The storage issues the token and is the only one to read it; the caller
 * just hands the claim back to `store()` or `release()`. Ownership therefore
 * travels with the request instead of living in the storage object, so one
 * storage instance can serve any number of concurrent requests, and a claim
 * that was taken over after its deadline can no longer write or release
 * anything.
 *
 * @api
 */
final readonly class IdempotencyClaim
{
    /**
     * @param string $token non-empty; opaque to everyone but the storage that issued it
     */
    public function __construct(
        public IdempotencyKey $key,
        public IdempotencyFingerprint $fingerprint,
        public string $token,
    ) {
        if ($token === '') {
            throw new \InvalidArgumentException('Claim token must not be empty');
        }
    }

    /**
     * Whether the record is the outcome of this claim: same key, same payload.
     */
    public function covers(IdempotencyRecord $record): bool
    {
        return $this->key->equals($record->key) && $this->fingerprint->equals($record->fingerprint);
    }
}
