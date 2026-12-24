<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests\Support;

use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\Idempotency\InMemoryIdempotencyStorage;
use Rasuvaeff\Idempotency\Tests\FakeClock;

/**
 * Stateful-test harness around an {@see InMemoryIdempotencyStorage}. Keys are
 * addressed by index; the clock is fixed and the TTL long, so nothing expires
 * during a run and every operation is deterministic.
 *
 * The system under test for the model-based property in
 * {@see \Rasuvaeff\Idempotency\Tests\InMemoryIdempotencyStorageTest}.
 */
final readonly class IdempotencyHarness
{
    private const int TTL_SECONDS = 3600;

    private InMemoryIdempotencyStorage $storage;
    private FakeClock $clock;
    private IdempotencyFingerprint $fingerprint;
    private IdempotencyResponse $response;

    /** @var list<IdempotencyKey> */
    private array $keys;

    private HeldClaims $claims;

    public function __construct(int $keyCount)
    {
        $this->clock = new FakeClock();
        $this->claims = new HeldClaims();
        $this->storage = new InMemoryIdempotencyStorage($this->clock);
        $this->fingerprint = new IdempotencyFingerprint('fingerprint');
        $this->response = new IdempotencyResponse(200, [], 'body');
        $this->keys = array_map(
            static fn(int $i): IdempotencyKey => new IdempotencyKey('key-' . $i),
            range(0, $keyCount - 1),
        );
    }

    public function claim(int $index): bool
    {
        $claim = $this->storage->claim($this->keys[$index], $this->fingerprint);

        if (!$claim instanceof IdempotencyClaim) {
            return false;
        }

        $this->claims->live[$index] = $claim;

        return true;
    }

    /**
     * Stores with the live claim of the key, or — when `$late` is set or no
     * claim is live — with one that no longer owns it.
     */
    public function store(int $index, bool $late): bool
    {
        $claim = $this->claimFor($index, $late);
        $stored = $this->storage->store($claim, IdempotencyRecord::create(
            $this->keys[$index],
            $this->fingerprint,
            $this->response,
            $this->clock,
            self::TTL_SECONDS,
        ));

        $this->retire($index, $claim);

        return $stored;
    }

    public function release(int $index, bool $late): bool
    {
        $claim = $this->claimFor($index, $late);
        $released = $this->storage->release($claim);

        $this->retire($index, $claim);

        return $released;
    }

    /**
     * A claim that is not the live one stands for a request whose claim ended
     * behind its back: a token the storage issued earlier, or — before the key
     * was ever claimed — one it never issued at all. Both must be refused the
     * same way.
     */
    private function claimFor(int $index, bool $late): IdempotencyClaim
    {
        $live = $this->claims->live[$index] ?? null;

        if (!$late && $live instanceof IdempotencyClaim) {
            return $live;
        }

        return $this->claims->dead[$index]
            ?? new IdempotencyClaim($this->keys[$index], $this->fingerprint, 'never-issued');
    }

    private function retire(int $index, IdempotencyClaim $claim): void
    {
        if (($this->claims->live[$index] ?? null) === $claim) {
            $this->claims->dead[$index] = $claim;
            unset($this->claims->live[$index]);
        }
    }

    public function loaded(int $index): bool
    {
        return $this->storage->load($this->keys[$index]) instanceof IdempotencyRecord;
    }

    public function claimedFingerprint(int $index): ?string
    {
        return $this->storage->claimedFingerprint($this->keys[$index])?->hash;
    }

    /**
     * Whether each of the first $count keys currently loads a record — mirrors
     * the model's "stored" flags. Pure: the fixed clock never expires anything.
     *
     * @return list<bool>
     */
    public function loadedSnapshot(int $count): array
    {
        return array_map($this->loaded(...), range(0, $count - 1));
    }

    /**
     * The in-flight claim fingerprint per key — mirrors the model's "claimed"
     * flags as the single fingerprint value or null.
     *
     * @return list<?string>
     */
    public function claimedSnapshot(int $count): array
    {
        return array_map($this->claimedFingerprint(...), range(0, $count - 1));
    }
}
