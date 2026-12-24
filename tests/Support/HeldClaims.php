<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests\Support;

use Rasuvaeff\Idempotency\IdempotencyClaim;

/**
 * The claims the harness's callers hold, by key index: the one that currently
 * owns the key, and the last one that stopped owning it. Kept apart so the
 * harness itself can stay `final readonly`.
 */
final class HeldClaims
{
    /** @var array<int, IdempotencyClaim> */
    public array $live = [];

    /** @var array<int, IdempotencyClaim> */
    public array $dead = [];
}
