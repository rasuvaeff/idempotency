<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

/**
 * Classifies a thrown failure by the classes the application declared:
 *
 * 1. {@see RetryableFailure} implementations — {@see FailureKind::Infrastructure},
 *    even when a parent class is declared otherwise;
 * 2. declared classes, in declaration order — the first match wins;
 * 3. everything else — {@see FailureKind::Infrastructure}.
 *
 * Only a declared class can be {@see FailureKind::Domain}. A connection error
 * and a declined payment are both plain exceptions, and guessing wrong pins a
 * transient failure to the key until the record expires.
 *
 * @api
 */
final readonly class DefaultFailureClassifier implements FailureClassifier
{
    /**
     * @param array<class-string, FailureKind> $kinds class or interface name (matched with `instanceof`) => kind
     */
    public function __construct(
        private array $kinds = [],
    ) {}

    #[\Override]
    public function classify(\Throwable $failure): FailureKind
    {
        if ($failure instanceof RetryableFailure) {
            return FailureKind::Infrastructure;
        }

        foreach ($this->kinds as $class => $kind) {
            if ($failure instanceof $class) {
                return $kind;
            }
        }

        return FailureKind::Infrastructure;
    }
}
