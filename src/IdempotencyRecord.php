<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

use Psr\Clock\ClockInterface;

/**
 * @api
 */
final readonly class IdempotencyRecord
{
    private function __construct(
        public IdempotencyKey $key,
        public IdempotencyFingerprint $fingerprint,
        public IdempotencyResponse $response,
        public \DateTimeImmutable $expiresAt,
    ) {}

    public static function create(
        IdempotencyKey $key,
        IdempotencyFingerprint $fingerprint,
        IdempotencyResponse $response,
        ClockInterface $clock,
        int $ttlSeconds,
    ): self {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('TTL seconds must be greater than 0');
        }

        return new self(
            key: $key,
            fingerprint: $fingerprint,
            response: $response,
            expiresAt: $clock->now()->modify("+{$ttlSeconds} seconds"),
        );
    }

    public static function restore(
        IdempotencyKey $key,
        IdempotencyFingerprint $fingerprint,
        IdempotencyResponse $response,
        \DateTimeImmutable $expiresAt,
    ): self {
        return new self(
            key: $key,
            fingerprint: $fingerprint,
            response: $response,
            expiresAt: $expiresAt,
        );
    }

    public function isExpired(ClockInterface $clock): bool
    {
        return $clock->now() >= $this->expiresAt;
    }
}
