<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * @internal
 */
final class FakeRequest implements ServerRequestInterface
{
    private ?StreamInterface $bodyStream = null;

    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, string|int|list<string>> $queryParams
     * @param array<string, list<string>> $headers
     * @param array<array-key, mixed>|object|null $parsedBody
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        private readonly string $method = 'POST',
        private readonly string $path = '/',
        private readonly string $query = '',
        private readonly string $body = '',
        private readonly array $headers = [],
        private readonly array $serverParams = [],
        private readonly array $queryParams = [],
        private readonly array|object|null $parsedBody = null,
        private readonly array $attributes = [],
    ) {}

    #[\Override]
    public function getMethod(): string
    {
        return $this->method;
    }

    #[\Override]
    public function getUri(): UriInterface
    {
        return new FakeUri(path: $this->path, query: $this->query);
    }

    #[\Override]
    public function getBody(): StreamInterface
    {
        return $this->bodyStream ??= new FakeBodyStream($this->body);
    }    #[\Override]
    public function getHeaders(): array
    {
        return $this->headers;
    }

    #[\Override]
    public function hasHeader(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    #[\Override]
    public function getHeader(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    #[\Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    #[\Override]
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    #[\Override]
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    #[\Override]
    public function getCookieParams(): array
    {
        return [];
    }

    #[\Override]
    public function withCookieParams(array $cookies): self
    {
        return clone $this;
    }

    #[\Override]
    public function withQueryParams(array $query): self
    {
        return clone $this;
    }

    #[\Override]
    public function getUploadedFiles(): array
    {
        return [];
    }

    #[\Override]
    public function withUploadedFiles(array $uploadedFiles): self
    {
        return clone $this;
    }

    #[\Override]
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    #[\Override]
    public function withParsedBody($data): self
    {
        return clone $this;
    }

    #[\Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    #[\Override]
    public function getAttribute(string $name, mixed $default = null): mixed
    {
        // An explicitly set null is a value, not an absence: PSR-7 says the
        // default applies only when the attribute was never set.
        return \array_key_exists($name, $this->attributes)
            ? $this->attributes[$name]
            : $default;
    }

    #[\Override]
    public function withAttribute(string $name, $value): self
    {
        return clone $this;
    }

    #[\Override]
    public function withoutAttribute(string $name): self
    {
        return clone $this;
    }

    #[\Override]
    public function getRequestTarget(): string
    {
        return $this->path;
    }

    #[\Override]
    public function withRequestTarget(string $requestTarget): self
    {
        return clone $this;
    }

    #[\Override]
    public function withMethod(string $method): self
    {
        return clone $this;
    }

    #[\Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): self
    {
        return clone $this;
    }

    #[\Override]
    public function getProtocolVersion(): string
    {
        return '1.1';
    }

    #[\Override]
    public function withProtocolVersion(string $version): self
    {
        return clone $this;
    }

    #[\Override]
    public function withHeader(string $name, $value): self
    {
        return clone $this;
    }

    #[\Override]
    public function withAddedHeader(string $name, $value): self
    {
        return clone $this;
    }

    #[\Override]
    public function withoutHeader(string $name): self
    {
        return clone $this;
    }

    #[\Override]
    public function withBody(StreamInterface $body): self
    {
        $clone = clone $this;
        $clone->bodyStream = $body;

        return $clone;
    }
}
