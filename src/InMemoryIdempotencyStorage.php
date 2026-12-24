<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

use Psr\Clock\ClockInterface;

/**
 * @api
 */
final class InMemoryIdempotencyStorage implements IdempotencyStorage, ClaimedFingerprintProvider
{
    private const int TOKEN_BYTES = 16;

    /** @var array<string, IdempotencyRecord> */
    private array $records = [];

    /** @var array<string, IdempotencyClaim> */
    private array $claims = [];

    public function __construct(
        private readonly ClockInterface $clock,
    ) {}

    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        $record = $this->records[$key->value] ?? null;

        if ($record === null) {
            return null;
        }

        if ($record->isExpired($this->clock)) {
            unset($this->records[$key->value], $this->claims[$key->value]);

            return null;
        }

        return $record;
    }

    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim
    {
        // A stored record blocks the claim the same way the unique primary key
        // does in a persistent adapter: the key is spent until it expires and
        // `load()` cleans it up.
        if (isset($this->claims[$key->value]) || isset($this->records[$key->value])) {
            return null;
        }

        return $this->claims[$key->value] = new IdempotencyClaim(
            key: $key,
            fingerprint: $fingerprint,
            token: bin2hex(random_bytes(self::TOKEN_BYTES)),
        );
    }

    #[\Override]
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        if (!$claim->covers($record)) {
            throw new \InvalidArgumentException('Idempotency record does not belong to the claim');
        }

        $key = $claim->key->value;
        $current = $this->claims[$key] ?? null;

        // Somebody else's claim, or a record with no claim of ours in front of
        // it: the key is not ours to write.
        if ($current instanceof IdempotencyClaim ? $current->token !== $claim->token : isset($this->records[$key])) {
            return false;
        }

        $this->records[$key] = $record;
        unset($this->claims[$key]);

        return true;
    }

    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        $claim = $this->claims[$key->value] ?? null;

        return $claim instanceof IdempotencyClaim ? $claim->fingerprint : null;
    }

    #[\Override]
    public function release(IdempotencyClaim $claim): bool
    {
        $key = $claim->key->value;

        $current = $this->claims[$key] ?? null;

        if (!$current instanceof IdempotencyClaim || $current->token !== $claim->token) {
            return false;
        }

        unset($this->claims[$key]);

        return true;
    }
}
