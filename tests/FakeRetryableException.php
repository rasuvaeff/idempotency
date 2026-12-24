<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Rasuvaeff\Idempotency\RetryableFailure;

/**
 * @internal
 */
final class FakeRetryableException extends \RuntimeException implements RetryableFailure {}
