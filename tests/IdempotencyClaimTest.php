<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(IdempotencyClaim::class)]
final class IdempotencyClaimTest
{
    public function carriesWhatTheStorageIssued(): void
    {
        $key = new IdempotencyKey('key-1');
        $fingerprint = new IdempotencyFingerprint('hash');

        $claim = new IdempotencyClaim(key: $key, fingerprint: $fingerprint, token: 'token');

        Assert::same($claim->key, $key);
        Assert::same($claim->fingerprint, $fingerprint);
        Assert::same($claim->token, 'token');
    }

    public function rejectsAnEmptyToken(): void
    {
        try {
            new IdempotencyClaim(new IdempotencyKey('key-1'), new IdempotencyFingerprint('hash'), '');
            Assert::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            Assert::same($exception->getMessage(), 'Claim token must not be empty');
        }
    }

    #[DataProvider('recordProvider')]
    public function coversOnlyARecordOfItsOwnKeyAndPayload(string $key, string $hash, bool $expected): void
    {
        $claim = new IdempotencyClaim(new IdempotencyKey('key-1'), new IdempotencyFingerprint('hash'), 'token');
        $record = IdempotencyRecord::restore(
            key: new IdempotencyKey($key),
            fingerprint: new IdempotencyFingerprint($hash),
            response: new IdempotencyResponse(200, [], 'body'),
            expiresAt: new \DateTimeImmutable('2026-06-11 12:00:00'),
        );

        Assert::same($claim->covers($record), $expected);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function recordProvider(): iterable
    {
        yield 'same key and payload' => ['key-1', 'hash', true];
        yield 'another key' => ['key-2', 'hash', false];
        yield 'another payload' => ['key-1', 'other', false];
        yield 'both differ' => ['key-2', 'other', false];
    }
}
