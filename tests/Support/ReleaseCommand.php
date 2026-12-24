<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Command;

/**
 * Model-based command: release the claim on the key at $index.
 *
 * The live claim is cleared so the key can be claimed again, and a stored
 * record is never dropped. A claim that no longer owns the key (`$late`, or
 * no claim live) releases nothing — least of all the competitor's claim that
 * replaced it. The model is `['claimed' => bool[], 'stored' => bool[]]`.
 */
final readonly class ReleaseCommand implements Command
{
    public function __construct(private int $index, private bool $late = false) {}

    #[\Override]
    public function preCondition(mixed $model): bool
    {
        return true;
    }

    #[\Override]
    public function nextState(mixed $model): mixed
    {
        \assert(is_array($model) && is_array($model['claimed']));

        if (!$this->late) {
            $model['claimed'][$this->index] = false;
        }

        return $model;
    }

    #[\Override]
    public function run(mixed $model, mixed $system): mixed
    {
        \assert($system instanceof IdempotencyHarness && is_array($model) && is_array($model['stored']));

        return [
            'released' => $system->release($this->index, $this->late),
            'loaded' => $system->loadedSnapshot(count($model['stored'])),
            'claimed' => $system->claimedSnapshot(count($model['stored'])),
        ];
    }

    #[\Override]
    public function postCondition(mixed $model, mixed $result): bool
    {
        \assert(is_array($model) && is_array($model['claimed']) && is_array($result));

        $next = $this->nextState($model);
        \assert(is_array($next) && is_array($next['claimed']));

        return $result['released'] === (!$this->late && $model['claimed'][$this->index] === true)
            && $result['loaded'] === $next['stored']
            && $result['claimed'] === array_map(
                static fn(bool $claimed): ?string => $claimed ? 'fingerprint' : null,
                $next['claimed'],
            );
    }

    #[\Override]
    public function __toString(): string
    {
        return ($this->late ? 'LateRelease(' : 'Release(') . $this->index . ')';
    }
}
