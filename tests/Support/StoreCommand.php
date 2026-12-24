<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Command;

/**
 * Model-based command: store a record for the key at $index.
 *
 * With the live claim the write always lands and finishes the claim, exactly
 * as the write that flips `claimed = 0` in a persistent adapter. With a claim
 * that no longer owns the key (`$late`, or no claim live) it lands only on a
 * free key: a competitor's claim or an existing record refuses it untouched.
 * The model is `['claimed' => bool[], 'stored' => bool[]]`.
 */
final readonly class StoreCommand implements Command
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
        \assert(is_array($model) && is_array($model['claimed']) && is_array($model['stored']));

        if ($this->accepted($model)) {
            $model['stored'][$this->index] = true;

            if (!$this->late) {
                $model['claimed'][$this->index] = false;
            }
        }

        return $model;
    }

    #[\Override]
    public function run(mixed $model, mixed $system): mixed
    {
        \assert($system instanceof IdempotencyHarness && is_array($model) && is_array($model['stored']));

        return [
            'stored' => $system->store($this->index, $this->late),
            'loaded' => $system->loadedSnapshot(count($model['stored'])),
            'claimed' => $system->claimedSnapshot(count($model['stored'])),
        ];
    }

    #[\Override]
    public function postCondition(mixed $model, mixed $result): bool
    {
        \assert(is_array($model) && is_array($result));

        $next = $this->nextState($model);
        \assert(is_array($next) && is_array($next['claimed']));

        return $result['stored'] === $this->accepted($model)
            && $result['loaded'] === $next['stored']
            && $result['claimed'] === array_map(
                static fn(bool $claimed): ?string => $claimed ? 'fingerprint' : null,
                $next['claimed'],
            );
    }

    #[\Override]
    public function __toString(): string
    {
        return ($this->late ? 'LateStore(' : 'Store(') . $this->index . ')';
    }

    /**
     * @param array<array-key, mixed> $model
     */
    private function accepted(array $model): bool
    {
        \assert(is_array($model['claimed']) && is_array($model['stored']));

        if ($model['claimed'][$this->index] === true) {
            return !$this->late;
        }

        return $model['stored'][$this->index] === false;
    }
}
