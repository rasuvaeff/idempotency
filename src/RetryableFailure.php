<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

/**
 * Marker for exceptions that a retry may resolve. {@see DefaultFailureClassifier}
 * classifies them as {@see FailureKind::Infrastructure} whatever is declared for
 * their parent classes, so the claim is released and the handler runs again. Use
 * it for the transient members of a family declared as a domain outcome.
 *
 * @api
 */
interface RetryableFailure extends \Throwable {}
