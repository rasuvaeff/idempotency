<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests\Support;

use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Rasuvaeff\PropertyTesting\Sim\Faults;

/**
 * Routes every storage call through {@see Faults}.
 *
 * @internal
 */
final readonly class FaultyStorage implements IdempotencyStorage
{
    public function __construct(
        private IdempotencyStorage $inner,
        private Faults $faults,
    ) {}

    #[\Override]
    public function load(IdempotencyKey $key): ?IdempotencyRecord
    {
        return $this->faults->around('load', fn(): ?IdempotencyRecord => $this->inner->load($key));
    }

    #[\Override]
    public function claim(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ?IdempotencyClaim
    {
        return $this->faults->around('claim', fn(): ?IdempotencyClaim => $this->inner->claim($key, $fingerprint));
    }

    #[\Override]
    public function store(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        return $this->faults->around('store', fn(): bool => $this->inner->store($claim, $record));
    }

    #[\Override]
    public function release(IdempotencyClaim $claim): bool
    {
        return $this->faults->around('release', fn(): bool => $this->inner->release($claim));
    }
}
