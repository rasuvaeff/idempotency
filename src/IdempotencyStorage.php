<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

/**
 * @api
 */
interface IdempotencyStorage
{
    /**
     * The finished record under the key, or null: an unknown key, an expired
     * record, or a claim still in flight.
     */
    public function load(IdempotencyKey $key): ?IdempotencyRecord;

    /**
     * Takes the key for one request, atomically. Null when the key is taken:
     * a claim in flight, or a record that has not expired yet.
     */
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim;

    /**
     * Finishes the claim with its record.
     *
     * Writes only where the claim still owns the key, or where the claim is
     * gone and the key is free. When another claim or another record holds the
     * key — the claim outlived its deadline and was taken over — nothing is
     * changed and the answer is false: the caller's outcome is not the one on
     * record.
     *
     * @throws \InvalidArgumentException when the record does not belong to the claim
     */
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool;

    /**
     * Frees the key so the request can be retried under it. Removes this claim
     * only; false when it is no longer there.
     */
    public function release(IdempotencyClaim $claim): bool;
}
