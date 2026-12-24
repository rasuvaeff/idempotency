<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Rasuvaeff\Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyStorage;

/**
 * A storage that answers the claim-deadline capability with a value the test
 * controls, the way a persistent backend with a real claim TTL would.
 *
 * @internal
 */
final class FakeDeadlineStorage implements IdempotencyStorage, ClaimedFingerprintProvider, ClaimedDeadlineProvider
{
    public ?\DateTimeImmutable $deadline = null;

    public function __construct(
        private readonly IdempotencyStorage $delegate,
    ) {}

    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        return $this->delegate->load($key);
    }

    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): bool
    {
        return $this->delegate->claim($key, $fingerprint);
    }

    #[\Override]
    public function store(IdempotencyRecord $record): void
    {
        $this->delegate->store($record);
    }

    #[\Override]
    public function release(IdempotencyKey $key): void
    {
        $this->delegate->release($key);
    }

    #[\Override]
    public function claimedFingerprint(IdempotencyKey $key): ?IdempotencyFingerprint
    {
        return $this->delegate instanceof ClaimedFingerprintProvider
            ? $this->delegate->claimedFingerprint($key)
            : null;
    }

    #[\Override]
    public function claimedDeadline(IdempotencyKey $key): ?\DateTimeImmutable
    {
        return $this->deadline;
    }
}
