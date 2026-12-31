<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency;

use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * @api
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    private const int MIN_TTL_SECONDS = 1;

    private const int SUCCESS_STATUS_MIN = 200;

    private const int SUCCESS_STATUS_MAX_EXCLUSIVE = 300;

    private const int REDIRECT_STATUS_MIN = 300;

    private const int REDIRECT_STATUS_MAX_EXCLUSIVE = 400;

    /**
     * Marks whether an answer came from the cache. Every stored response is
     * captured with the header set to `false`; a replay restores the snapshot
     * and overrides the value to `true` — so a client can tell whether the
     * handler actually ran without guessing from timing.
     */
    private const string REPLAY_HEADER = 'Idempotency-Replay';

    /**
     * Headers that describe the original response or connection and must never
     * be persisted and handed back on a replay. `Set-Cookie` above all: a
     * session identifier does not belong in a storage row for the whole TTL,
     * and a replayed one is stale at best.
     *
     * Always applied. A caller-supplied list only extends it, so no
     * configuration can bring `Set-Cookie` back into storage.
     *
     * @var list<non-empty-string>
     */
    private const array DEFAULT_EXCLUDED_RESPONSE_HEADERS = [
        'set-cookie',
        'date',
        'connection',
        'keep-alive',
        'transfer-encoding',
        'te',
        'trailer',
        'upgrade',
        'proxy-authenticate',
        'proxy-authorization',
    ];

    /**
     * @var list<string>
     */
    private array $methods;

    /**
     * @var list<string>
     */
    private array $excludedResponseHeaders;

    /**
     * @var list<int>
     */
    private array $cacheableRedirectStatuses;

    private FailureClassifier $failureClassifier;

    /**
     * @param IdempotencyScopeResolver $scopeResolver partitions the keyspace; there is no default because
     *                                                every safe choice depends on the application. Use
     *                                                {@see RequestAttributeScopeResolver} for a multi-client
     *                                                API, {@see SharedKeyspaceScopeResolver} only when a
     *                                                single principal can reach this middleware
     * @param list<string> $methods HTTP methods idempotency applies to; others pass through untouched
     * @param DomainFailureRenderer|null $domainFailureRenderer renders domain failures so they can be cached;
     *                                                          `null` keeps every thrown failure retryable
     * @param FailureClassifier|null $failureClassifier defaults to {@see DefaultFailureClassifier} with no
     *                                                  classes declared, which calls no failure a domain one
     * @param list<string> $additionalExcludedResponseHeaders further response headers never captured nor
     *                                                        replayed; they are *added* to the built-in
     *                                                        list, which cannot be switched off — hiding
     *                                                        one header of your own must never re-enable
     *                                                        storing and replaying `Set-Cookie`
     * @param list<int> $cacheableRedirectStatuses          3xx statuses cached like a success, for
     *                                                        Post/Redirect/Get endpoints answering `303 See
     *                                                        Other` — for such a handler the redirect IS the
     *                                                        outcome, and a browser resubmit under the same
     *                                                        key must replay it, not re-run the handler. Off
     *                                                        by default: any redirect still releases the
     *                                                        claim, so a login or access-denied redirect is
     *                                                        never pinned to a key. Only the application
     *                                                        knows which redirects mean "done", so it names
     *                                                        the statuses; every value must lie in 300-399
     *                                                        and be unique, anything else throws
     */
    public function __construct(
        private IdempotencyKeyExtractor $keyExtractor,
        private IdempotencyStorage $storage,
        private ResponseFactoryInterface $responseFactory,
        private ClockInterface $clock,
        private IdempotencyScopeResolver $scopeResolver,
        private IdempotencyPolicy $policy = IdempotencyPolicy::PassThrough,
        private int $ttlSeconds = 3600,
        array $methods = ['POST', 'PUT', 'PATCH'],
        private ?DomainFailureRenderer $domainFailureRenderer = null,
        ?FailureClassifier $failureClassifier = null,
        array $additionalExcludedResponseHeaders = [],
        array $cacheableRedirectStatuses = [],
    ) {
        if ($ttlSeconds < self::MIN_TTL_SECONDS) {
            throw new \InvalidArgumentException('TTL seconds must be greater than 0');
        }

        $this->methods = array_map(strtoupper(...), $methods);
        $this->failureClassifier = $failureClassifier ?? new DefaultFailureClassifier();

        $this->excludedResponseHeaders = array_merge(
            self::DEFAULT_EXCLUDED_RESPONSE_HEADERS,
            array_map(strtolower(...), $additionalExcludedResponseHeaders),
        );

        $this->cacheableRedirectStatuses = $this->normalizeCacheableRedirectStatuses($cacheableRedirectStatuses);
    }

    /**
     * Validates the opt-in redirect list: every status must be a 3xx code —
     * the argument exists for Post/Redirect/Get redirects that mean "done",
     * and a 2xx or 4xx/5xx value would silently change what the success and
     * retry rules below already cover — and no status may be listed twice.
     *
     * @param list<int> $statuses
     *
     * @return list<int>
     */
    private function normalizeCacheableRedirectStatuses(array $statuses): array
    {
        foreach ($statuses as $status) {
            if ($status < self::REDIRECT_STATUS_MIN || $status >= self::REDIRECT_STATUS_MAX_EXCLUSIVE) {
                throw new \InvalidArgumentException(
                    sprintf('Cacheable redirect status must be a 3xx code, got %d', $status),
                );
            }
        }

        if (\count($statuses) !== \count(array_unique($statuses))) {
            throw new \InvalidArgumentException('Cacheable redirect statuses must not contain duplicates');
        }

        return $statuses;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!\in_array(strtoupper($request->getMethod()), $this->methods, strict: true)) {
            return $handler->handle($request);
        }

        // The key comes straight off an untrusted request, so a value that
        // IdempotencyKey rejects is a client error, not a server fault.
        // So is a key the extractor requires and the request does not carry.
        try {
            $key = $this->keyExtractor->extract($request);
        } catch (MissingKeyException) {
            return $this->missingKeyResponse();
        } catch (\InvalidArgumentException) {
            return $this->malformedKeyResponse();
        }

        if (!$key instanceof IdempotencyKey) {
            return match ($this->policy) {
                IdempotencyPolicy::Reject => $this->missingKeyResponse(),
                IdempotencyPolicy::PassThrough => $handler->handle($request),
            };
        }

        // Deliberately outside the catch above: the scope comes from the
        // application (a request attribute it populates), so a failure here is
        // a deployment error that must not be reported as a bad request.
        $key = $this->scopeResolver->resolve($request)->apply($key);

        // A non-seekable request body cannot be rewound after the fingerprint
        // drains it — the handler would receive an empty stream. Put the
        // content back into the message first, so both the fingerprint and
        // the handler see an intact body.
        $request = $this->withIntactRequestBody($request);

        $fingerprint = IdempotencyFingerprint::fromRequest($request);

        $existing = $this->storage->load($key);

        if ($existing instanceof IdempotencyRecord) {
            if (!$existing->fingerprint->equals($fingerprint)) {
                return $this->payloadMismatchResponse();
            }

            return $this->replayResponse($existing->response);
        }

        $claim = $this->storage->claim($key, $fingerprint);

        if (!$claim instanceof IdempotencyClaim) {
            return $this->claimConflictResponse($key, $fingerprint);
        }

        // Only what the handler itself throws is a candidate for classification;
        // a storage failure below must never be mistaken for a domain outcome.
        try {
            $response = $handler->handle($request);
        } catch (\Throwable $throwable) {
            return $this->handleThrownFailure(
                claim: $claim,
                request: $request,
                throwable: $throwable,
            );
        }

        $status = $response->getStatusCode();

        // Only successful (2xx) responses are cached — plus the redirect
        // statuses the application explicitly opted into: a Post/Redirect/Get
        // form answers `303 See Other`, and that redirect is the outcome.
        // Anything else — redirects not listed, client errors (incl. retryable
        // 409/423/429), server errors — releases the claim so the request can
        // be retried under the same key.
        $isCacheable = ($status >= self::SUCCESS_STATUS_MIN && $status < self::SUCCESS_STATUS_MAX_EXCLUSIVE)
            || \in_array($status, $this->cacheableRedirectStatuses, strict: true);

        if (!$isCacheable) {
            $this->releaseQuietly($claim);

            return $response;
        }

        // The header is part of the snapshot: the first caller and every
        // replay get it from the same source of truth, and the replay only
        // flips the value (see replayResponse()).
        //
        // PSR-7 calls below are positional on purpose: parameter names are not
        // part of the interface contract, and Nyholm\Psr7 spells them
        // `$header`/`$value` — a named `name:` argument is a runtime Error
        // there (#36). Our own API keeps the named-argument style.
        $response = $response->withHeader(self::REPLAY_HEADER, 'false');

        try {
            [$captured, $response] = $this->captureResponse($response);
            $record = IdempotencyRecord::create(
                key: $key,
                fingerprint: $fingerprint,
                response: $captured,
                clock: $this->clock,
                ttlSeconds: $this->ttlSeconds,
            );
        } catch (\Throwable $throwable) {
            $this->releaseQuietly($claim);

            throw $throwable;
        }

        if (!$this->storeOrKeepTheClaim($claim, $record)) {
            return $this->lostClaimResponse($key);
        }

        return $response;
    }

    /**
     * Stores the record of a request whose handler already succeeded.
     *
     * Its side effects are committed by now, so a storage failure here must
     * neither turn the success into an error nor free the key: the client
     * would retry under it and the handler would run a second time (#46).
     * The write gets a second try; if that fails too the claim is left in
     * place and the response goes out as it is. A duplicate is then answered
     * 409 until the storage's claim TTL ends — the same window a crashed
     * worker leaves — and a storage that stays down shows on the next
     * request's `load()` or `claim()`.
     *
     * False when somebody else owns the key: the claim outlived its deadline.
     * A refusal on the first try says so. On the second one it does not — the
     * first try threw, and a write that landed before the failure is refused
     * in the same way — so the record under the key decides.
     */
    private function storeOrKeepTheClaim(IdempotencyClaim $claim, IdempotencyRecord $record): bool
    {
        try {
            return $this->storage->store($claim, $record);
        } catch (\Throwable) {
            try {
                return $this->storage->store($claim, $record) || $this->isStored($record);
            } catch (\Throwable) {
                // deliberately swallowed — see above
            }
        }

        return true;
    }

    /**
     * Whether the key replays this very response. No record at all means a
     * claim of another request: had the first write landed, it would be there.
     */
    private function isStored(IdempotencyRecord $record): bool
    {
        $stored = $this->storage->load($record->key)?->response;

        // headers of a restored record may come in another order
        return $stored instanceof IdempotencyResponse
            && $stored->statusCode === $record->response->statusCode
            && $stored->body === $record->response->body
            && $this->sorted($stored->headers) === $this->sorted($record->response->headers);
    }

    /**
     * @param array<string, list<string>> $headers
     *
     * @return array<string, list<string>>
     */
    private function sorted(array $headers): array
    {
        ksort($headers);

        return $headers;
    }

    /**
     * Resolves a throwable raised by the handler: either a cached domain failure
     * to return, or a released claim and the original throwable rethrown.
     */
    private function handleThrownFailure(
        IdempotencyClaim $claim,
        ServerRequestInterface $request,
        \Throwable $throwable,
    ): ResponseInterface {
        try {
            $rendered = $this->cacheDomainFailure(
                claim: $claim,
                request: $request,
                throwable: $throwable,
            );

            if ($rendered instanceof ResponseInterface) {
                return $rendered;
            }
        } catch (\Throwable) {
            // A classifier, renderer or storage that fails here must not strand
            // the claim — that would answer every later request with 409 until
            // the claim TTL expires, and forever in storage without one. Fall
            // through to the retryable path, which is exactly what happens when
            // no renderer is configured at all.
        }

        $this->releaseQuietly($claim);

        throw $throwable;
    }

    /**
     * Releases a claim whose request already has its outcome: a throwable on
     * its way out, or a response that is not cached.
     *
     * A cleanup that fails must not replace that outcome: the claim is stuck
     * either way until its TTL expires, and swapping in a storage error would
     * only hide what the handler answered.
     */
    private function releaseQuietly(IdempotencyClaim $claim): void
    {
        try {
            $this->storage->release($claim);
        } catch (\Throwable) {
            // deliberately swallowed — see above
        }
    }

    /**
     * Caches a deterministic domain failure as an ordinary response snapshot, so
     * a retry under the same key replays it instead of re-running the handler.
     *
     * Returns `null` when the failure stays retryable — no renderer configured,
     * a non-domain kind, or a renderer that declined it. A failure the storage
     * refused to record is answered like any other lost claim.
     */
    private function cacheDomainFailure(
        IdempotencyClaim $claim,
        ServerRequestInterface $request,
        \Throwable $throwable,
    ): ?ResponseInterface {
        if (!$this->domainFailureRenderer instanceof DomainFailureRenderer) {
            return null;
        }

        if ($this->failureClassifier->classify($throwable) !== FailureKind::Domain) {
            return null;
        }

        $response = $this->domainFailureRenderer->render($throwable, $request);

        if (!$response instanceof ResponseInterface) {
            return null;
        }

        $response = $response->withHeader(self::REPLAY_HEADER, 'false');

        [$captured, $response] = $this->captureResponse($response);

        $stored = $this->storage->store($claim, IdempotencyRecord::create(
            key: $claim->key,
            fingerprint: $claim->fingerprint,
            response: $captured,
            clock: $this->clock,
            ttlSeconds: $this->ttlSeconds,
        ));

        return $stored ? $response : $this->lostClaimResponse($claim->key);
    }

    /**
     * A failed claim means the key is taken: an in-flight duplicate, or a
     * record that landed between our `load()` and `claim()`.
     *
     * When the storage can tell which payload holds the claim, a key reused
     * with a different payload is a mismatch (422), not a retryable "being
     * processed" (409) — the caller would otherwise keep retrying a request
     * that can never succeed. A storage without the capability keeps the 409.
     *
     * A storage that can also name the claim's deadline adds `Retry-After`
     * with the remaining seconds: the moment a competitor may take the key
     * over, which is the earliest a retry can turn into anything other than
     * this same 409.
     */
    private function claimConflictResponse(IdempotencyKey $key, IdempotencyFingerprint $fingerprint): ResponseInterface
    {
        if ($this->storage instanceof ClaimedFingerprintProvider) {
            $claimed = $this->storage->claimedFingerprint($key);

            if ($claimed instanceof \Rasuvaeff\Idempotency\IdempotencyFingerprint && !$claimed->equals($fingerprint)) {
                return $this->payloadMismatchResponse();
            }
        }

        return $this->inProgressResponse(retryAfterSeconds: $this->remainingClaimSeconds($key));
    }

    /**
     * The answer for a request whose outcome the storage refused to record.
     *
     * Its claim outlived the deadline and was taken over, so the key now
     * belongs to another request and the record under it — present or still
     * to come — is that request's. Handing out this request's own response
     * would give two clients two different results under one key. It gets
     * the in-flight 409 instead: a retry replays the recorded outcome, the
     * only one the key will ever answer with.
     */
    private function lostClaimResponse(IdempotencyKey $key): ResponseInterface
    {
        return $this->inProgressResponse(retryAfterSeconds: $this->remainingClaimSeconds($key));
    }

    /**
     * Seconds until the in-flight claim's deadline, when the storage can name
     * it and it is still in the future. A deadline already passed (the
     * takeover window) and a storage without the capability both answer null:
     * the first would advise a retry that is already due, the second has
     * nothing to advise.
     */
    private function remainingClaimSeconds(IdempotencyKey $key): ?int
    {
        if (!$this->storage instanceof ClaimedDeadlineProvider) {
            return null;
        }

        $deadline = $this->storage->claimedDeadline($key);

        if (!$deadline instanceof \DateTimeImmutable) {
            return null;
        }

        $remaining = $deadline->getTimestamp() - $this->clock->now()->getTimestamp();

        return $remaining > 0 ? $remaining : null;
    }

    private function payloadMismatchResponse(): ResponseInterface
    {
        return $this->jsonErrorResponse(
            statusCode: 422,
            body: '{"error":"Unprocessable Content","message":"Idempotency key already used with different payload"}',
        );
    }

    private function missingKeyResponse(): ResponseInterface
    {
        return $this->jsonErrorResponse(
            statusCode: 400,
            body: '{"error":"Bad Request","message":"Idempotency key is required"}',
        );
    }

    private function malformedKeyResponse(): ResponseInterface
    {
        return $this->jsonErrorResponse(
            statusCode: 400,
            body: '{"error":"Bad Request","message":"Idempotency key has an invalid format"}',
        );
    }

    private function inProgressResponse(?int $retryAfterSeconds = null): ResponseInterface
    {
        $response = $this->jsonErrorResponse(
            statusCode: 409,
            body: '{"error":"Conflict","message":"Request with this idempotency key is currently being processed"}',
        );

        if ($retryAfterSeconds !== null) {
            $response = $response->withHeader('Retry-After', (string) $retryAfterSeconds);
        }

        return $response;
    }

    private function jsonErrorResponse(int $statusCode, string $body): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($statusCode);
        $response = $response->withHeader('Content-Type', 'application/json');
        $response->getBody()->write($body);
        $response->getBody()->rewind();

        return $response;
    }

    private function replayResponse(IdempotencyResponse $captured): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($captured->statusCode);

        foreach ($captured->headers as $name => $values) {
            $response = $response->withHeader($name, $values);
        }

        // `withHeader` replaces, so a snapshot captured with `false` (or a
        // handler that set the header itself) cannot leak into a replay.
        $response = $response->withHeader(self::REPLAY_HEADER, 'true');

        $response->getBody()->write($captured->body);
        $response->getBody()->rewind();

        return $response;
    }

    /**
     * @return array<string, list<string>>
     */
    private function captureHeaders(ResponseInterface $response): array
    {
        /** @var array<string, list<string>> $headers */
        $headers = [];

        foreach ($response->getHeaders() as $name => $values) {
            $name = (string) $name;

            if (\in_array(strtolower($name), $this->excludedResponseHeaders, strict: true)) {
                continue;
            }

            /** @var list<string> $values */
            $headers[$name] = $values;
        }

        return $headers;
    }

    private function withIntactRequestBody(ServerRequestInterface $request): ServerRequestInterface
    {
        $stream = $request->getBody();

        // A seekable body is left alone: the fingerprint drains and rewinds it.
        if ($stream->isSeekable()) {
            return $request;
        }

        return $request->withBody(new BufferedStream((string) $stream));
    }

    /**
     * Drains the response body into a replayable snapshot and returns it
     * together with the message to hand back to the client.
     *
     * A non-seekable body cannot be rewound after draining, so the returned
     * message gets a fresh seekable stream with the content — otherwise the
     * first caller receives an empty body while every replay gets the full one.
     *
     * @return array{IdempotencyResponse, ResponseInterface}
     */
    private function captureResponse(ResponseInterface $response): array
    {
        $stream = $response->getBody();
        $body = (string) $stream;

        if ($stream->isSeekable()) {
            $stream->rewind();
        } else {
            $response = $response->withBody(new BufferedStream($body));
        }

        return [
            new IdempotencyResponse(
                statusCode: $response->getStatusCode(),
                headers: $this->captureHeaders($response),
                body: $body,
            ),
            $response,
        ];
    }
}
