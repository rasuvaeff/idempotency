<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

/**
 * Thrown when an extractor is configured to require a key that the request does
 * not carry. Raised before any claim is taken, so there is nothing to release.
 * {@see IdempotencyMiddleware} answers it with 400; code that calls an extractor
 * on its own, such as a queue consumer, catches it itself.
 *
 * @api
 */
final class MissingKeyException extends \RuntimeException {}
