<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

use Psr\Http\Message\ServerRequestInterface;

/**
 * @api
 */
final readonly class IdempotencyFingerprint
{
    public function __construct(public string $hash)
    {
        if ($hash === '') {
            throw new \InvalidArgumentException('Fingerprint hash must not be empty');
        }
    }

    public static function fromRequest(ServerRequestInterface $request): self
    {
        $method = $request->getMethod();
        $uri = $request->getUri();
        $stream = $request->getBody();
        $body = (string) $stream;

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return new self(hash(
            'sha256',
            $method . "\n" . $uri->getPath() . "\n" . $uri->getQuery() . "\n" . $body,
        ));
    }

    public function equals(self $other): bool
    {
        return hash_equals($this->hash, $other->hash);
    }
}
