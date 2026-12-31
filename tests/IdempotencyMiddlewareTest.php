<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\Idempotency\ClaimedDeadlineProvider;
use Rasuvaeff\Idempotency\ClaimedFingerprintProvider;
use Rasuvaeff\Idempotency\CompositeScopeResolver;
use Rasuvaeff\Idempotency\DefaultFailureClassifier;
use Rasuvaeff\Idempotency\FailureClassifier;
use Rasuvaeff\Idempotency\FailureKind;
use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Idempotency\IdempotencyPolicy;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\Idempotency\IdempotencyStorage;
use Rasuvaeff\Idempotency\InMemoryIdempotencyStorage;
use Rasuvaeff\Idempotency\MissingKeyException;
use Rasuvaeff\Idempotency\PayloadIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\RequestAttributeScopeResolver;
use Rasuvaeff\Idempotency\RequestTargetScopeResolver;
use Rasuvaeff\Idempotency\SharedKeyspaceScopeResolver;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

use function Rasuvaeff\Understudy\verify;
use function Rasuvaeff\Understudy\when;

#[Test]
#[Covers(IdempotencyMiddleware::class)]
final class IdempotencyMiddlewareTest
{
    private FakeClock $clock;

    private InMemoryIdempotencyStorage $storage;

    private HeaderIdempotencyKeyExtractor $extractor;

    private IdempotencyMiddleware $middleware;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->storage = new InMemoryIdempotencyStorage($this->clock);
        $this->extractor = new HeaderIdempotencyKeyExtractor();
        $this->middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 3600,
        );
    }

    public function implementsMiddlewareInterface(): void
    {
        Assert::instanceOf($this->middleware, MiddlewareInterface::class);
    }

    public function rejectsNonPositiveTtl(): void
    {
        try {
            new IdempotencyMiddleware(
                keyExtractor: $this->extractor,
                storage: $this->storage,
                responseFactory: new FakeResponseFactory(),
                clock: $this->clock,
                scopeResolver: new SharedKeyspaceScopeResolver(),
                ttlSeconds: 0,
            );
            Assert::fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            Assert::true(actual: true);
        }
    }

    public function allowsTtlOfOne(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 1,
        );

        Assert::instanceOf($middleware, MiddlewareInterface::class);
    }

    public function passesThroughWhenNoKeyAndPolicyPassThrough(): void
    {
        $request = new FakeRequest();
        $handler = new FakeHandler();

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($handler->getCallCount(), 1);
    }

    public function rejectsWhenNoKeyAndPolicyReject(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            policy: IdempotencyPolicy::Reject,
        );

        $request = new FakeRequest();
        $handler = new FakeHandler();

        $response = $middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 400);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same((string) $response->getBody(), '{"error":"Bad Request","message":"Idempotency key is required"}');
        Assert::same($handler->getCallCount(), 0);
    }

    public function firstRequestPassesThrough(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            path: '/api/users',
            body: '{"name":"John"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($handler->getCallCount(), 1);
    }

    public function replayReturnsCachedResponse(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            path: '/api/users',
            body: '{"name":"John"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(responseStatus: 201, responseBody: '{"id":1}');

        $this->middleware->process($request, $handler);

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 201);
        Assert::same($handler->getCallCount(), 1);
        Assert::string((string) $response->getBody())->contains('{"id":1}');
    }

    public function replayedResponseBodyIsReadableFromTheCurrentPosition(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);
        $this->middleware->process($request, new FakeHandler(responseStatus: 201, responseBody: '{"id":7}'));

        $replayed = $this->middleware->process($request, new FakeHandler(responseStatus: 201, responseBody: '{"id":7}'));

        Assert::same($replayed->getBody()->getContents(), '{"id":7}');
    }

    public function errorResponseBodyIsReadableFromTheCurrentPosition(): void
    {
        $first = new FakeRequest(method: 'POST', path: '/api/users', body: '{"a":1}', headers: ['idempotency-key' => ['k']]);
        $conflicting = new FakeRequest(method: 'POST', path: '/api/users', body: '{"a":2}', headers: ['idempotency-key' => ['k']]);
        $this->middleware->process($first, new FakeHandler());

        $response = $this->middleware->process($conflicting, new FakeHandler());

        Assert::same($response->getStatusCode(), 422);
        Assert::string($response->getBody()->getContents())->contains('Unprocessable');
    }

    public function firstResponseBodyIsRewoundAfterCapture(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);

        $response = $this->middleware->process($request, new FakeHandler(responseStatus: 200, responseBody: '{"ok":true}'));

        Assert::same($response->getBody()->getContents(), '{"ok":true}');
    }

    public function nonSeekableRequestBodyIsRestoredForTheHandler(): void
    {
        $request = (new FakeRequest(method: 'POST', path: '/api/users', headers: ['idempotency-key' => ['k']]))
            ->withBody(new FakeBodyStream('{"a":1}', seekable: false));
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))->returns(new FakeResponse(200));

        $this->middleware->process($request, $handler);

        $received = Understudy::calls(fn() => $handler->handle(Arg::any()))[0]->args[0];
        Assert::same((string) $received->getBody(), '{"a":1}');
    }

    public function seekableRequestBodyIsPassedThroughUntouched(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/api/users', body: '{"a":1}', headers: ['idempotency-key' => ['k']]);
        $sent = $request->getBody();
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))->returns(new FakeResponse(200));

        $this->middleware->process($request, $handler);

        $received = Understudy::calls(fn() => $handler->handle(Arg::any()))[0]->args[0];
        Assert::same($received->getBody(), $sent);
    }

    public function replayMatchesFingerprintOfANonSeekableRequestBody(): void
    {
        $first = (new FakeRequest(method: 'POST', path: '/api/users', headers: ['idempotency-key' => ['k']]))
            ->withBody(new FakeBodyStream('{"a":1}', seekable: false));
        $second = (new FakeRequest(method: 'POST', path: '/api/users', headers: ['idempotency-key' => ['k']]))
            ->withBody(new FakeBodyStream('{"a":1}', seekable: false));

        $this->middleware->process($first, new FakeHandler(responseStatus: 201, responseBody: '{"id":7}'));
        $replayed = $this->middleware->process($second, new FakeHandler(responseStatus: 201));

        Assert::same($replayed->getStatusCode(), 201);
        Assert::same($replayed->getBody()->getContents(), '{"id":7}');
    }

    public function nonSeekableResponseStillReachesTheFirstClient(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))
            ->returns((new FakeResponse(201))->withBody(new FakeBodyStream('{"id":9}', seekable: false)));

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 201);
        Assert::same($response->getBody()->getContents(), '{"id":9}');
    }

    public function replayIsCompleteAfterANonSeekableOriginalResponse(): void
    {
        $first = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);
        $second = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))
            ->returns((new FakeResponse(201))->withBody(new FakeBodyStream('{"id":9}', seekable: false)));
        $this->middleware->process($first, $handler);

        $replayed = $this->middleware->process($second, new FakeHandler(responseStatus: 201));

        Assert::same($replayed->getStatusCode(), 201);
        Assert::same($replayed->getBody()->getContents(), '{"id":9}');
    }

    public function nonMutatingMethodPassesThroughEvenWithKey(): void
    {
        $request = new FakeRequest(method: 'GET', path: '/api/users', headers: ['idempotency-key' => ['k']]);
        $handler = new FakeHandler(responseStatus: 200, responseBody: 'fresh');

        $this->middleware->process($request, $handler);
        $this->middleware->process($request, $handler);

        Assert::same($handler->getCallCount(), 2);
    }

    public function honoursACustomMethodSet(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            methods: ['delete'],
        );
        $request = new FakeRequest(method: 'DELETE', path: '/api/users/1', headers: ['idempotency-key' => ['k']]);
        $handler = new FakeHandler(responseStatus: 200, responseBody: 'gone');

        $middleware->process($request, $handler);
        $middleware->process($request, $handler);

        Assert::same($handler->getCallCount(), 1);
    }

    public function nonSuccessResponseIsNotCachedAndReleasesTheClaim(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/api/users', body: '{}', headers: ['idempotency-key' => ['k']]);
        $handler = new FakeHandler(responseStatus: 409, responseBody: 'locked');

        $first = $this->middleware->process($request, $handler);
        $second = $this->middleware->process($request, $handler);

        Assert::same($first->getStatusCode(), 409);
        Assert::same($second->getStatusCode(), 409);
        Assert::same($handler->getCallCount(), 2);
    }

    public function cachesSuccessAtTheLowerBoundary(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/p', body: '{}', headers: ['idempotency-key' => ['k']]);
        $handler = new FakeHandler(responseStatus: 200, responseBody: 'ok');

        $this->middleware->process($request, $handler);
        $this->middleware->process($request, $handler);

        Assert::same($handler->getCallCount(), 1);
    }

    public function doesNotCacheRedirectAtTheUpperBoundary(): void
    {
        $request = new FakeRequest(method: 'POST', path: '/p', body: '{}', headers: ['idempotency-key' => ['k']]);
        $handler = new FakeHandler(responseStatus: 300, responseBody: 'redirect');

        $this->middleware->process($request, $handler);
        $this->middleware->process($request, $handler);

        Assert::same($handler->getCallCount(), 2);
    }

    /**
     * A Post/Redirect/Get form answers `303 See Other` — with the status
     * opted in, the redirect IS the outcome: stored on the first request,
     * replayed byte-for-byte (same `Location`, `Idempotency-Replay: true`)
     * on the retry, and the handler never runs twice.
     */
    public function optInRedirectIsStoredAndReplayed(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(303);
        $handler = new FakeHandler(
            responseStatus: 303,
            responseBody: '',
            responseHeaders: ['Location' => '/guestbook?page=3'],
        );

        $first = $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($first->getStatusCode(), 303);
        Assert::same($first->getHeaderLine('Location'), '/guestbook?page=3');
        Assert::same($first->getHeaderLine('Idempotency-Replay'), 'false');
        Assert::same($replay->getStatusCode(), 303);
        Assert::same($replay->getHeaderLine('Location'), '/guestbook?page=3');
        Assert::same($replay->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($handler->getCallCount(), 1);
    }

    /**
     * Regression for today's behaviour: without the argument a 303 releases
     * the claim, so a browser resubmit after the first request finished
     * re-runs the handler.
     */
    public function withoutTheArgumentARedirectIsStillReleased(): void
    {
        $handler = new FakeHandler(responseStatus: 303, responseBody: '', responseHeaders: ['Location' => '/done']);

        $this->middleware->process($this->keyedRequest(), $handler);
        $this->middleware->process($this->keyedRequest(), $handler);

        Assert::same($handler->getCallCount(), 2);
    }

    /**
     * Only the listed statuses change: a 302 (a login or access-denied
     * redirect) stays retryable even when 303 is opted in.
     */
    public function redirectNotInTheListIsReleased(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(303);
        $handler = new FakeHandler(responseStatus: 302, responseBody: '', responseHeaders: ['Location' => '/login']);

        $first = $middleware->process($this->keyedRequest(), $handler);
        $second = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($first->getStatusCode(), 302);
        Assert::same($second->getStatusCode(), 302);
        Assert::same($handler->getCallCount(), 2);
    }

    public function payloadMismatchUnderAnOptInRedirectIsStillUnprocessable(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(303);
        $handler = new FakeHandler(responseStatus: 303, responseBody: '', responseHeaders: ['Location' => '/done']);

        $middleware->process($this->keyedRequest('{"a":1}'), $handler);
        $response = $middleware->process($this->keyedRequest('{"a":2}'), $handler);

        Assert::same($response->getStatusCode(), 422);
    }

    public function inFlightConflictIsUnchangedForOptInRedirects(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(303);
        $request = $this->keyedRequest();

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $handler = new FakeHandler(responseStatus: 303);
        $response = $middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 409);
        Assert::same($handler->getCallCount(), 0);
    }

    /**
     * The always-on deny-list applies to an opted-in redirect exactly as it
     * does to a success: `Set-Cookie` never reaches the snapshot, so a replay
     * cannot touch the session.
     */
    public function setCookieIsNotCapturedFromAnOptInRedirect(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(303);
        $handler = new FakeHandler(
            responseStatus: 303,
            responseBody: '',
            responseHeaders: [
                'Set-Cookie' => 'PHPSESSID=secret',
                'Location' => '/done',
            ],
        );

        $first = $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($first->getHeader('Set-Cookie'), ['PHPSESSID=secret']);
        Assert::same($replay->getHeader('Set-Cookie'), []);
        Assert::same($replay->getHeaderLine('Location'), '/done');
    }

    #[DataProvider('rejectsRedirectStatusesOutsideThe3xxRangeProvider')]
    public function rejectsRedirectStatusesOutsideThe3xxRange(int $status): void
    {
        try {
            $this->middlewareWithCacheableRedirects($status);
            Assert::fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            Assert::true(actual: true);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function rejectsRedirectStatusesOutsideThe3xxRangeProvider(): iterable
    {
        yield 'success status' => [200];
        yield 'just below the range' => [299];
        yield 'client error' => [400];
        yield 'server error' => [500];
    }

    public function rejectsDuplicateRedirectStatuses(): void
    {
        try {
            $this->middlewareWithCacheableRedirects(303, 303);
            Assert::fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            Assert::true(actual: true);
        }
    }

    public function acceptsBoth3xxBoundaries(): void
    {
        Assert::instanceOf(
            $this->middlewareWithCacheableRedirects(300, 399),
            MiddlewareInterface::class,
        );
    }

    /**
     * Regression for #36: PSR-7 parameter names are not part of the contract
     * (Nyholm spells them `$header`/`$value`), so every message mutation must
     * be positional — a named `name:` argument is a runtime Error on Nyholm.
     * Drives first execution, replay and the JSON error path against
     * nyholm/psr7 request and response objects.
     */
    public function worksWithAnAlternativePsr7Implementation(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new Psr17Factory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            cacheableRedirectStatuses: [303],
        );
        $handler = new class implements RequestHandlerInterface {
            public int $calls = 0;

            #[\Override]
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return (new Response(303))->withHeader('Location', '/guestbook?page=1');
            }
        };

        $request = new ServerRequest('POST', '/guestbook', ['Idempotency-Key' => ['key-1']], 'message=hello');
        $first = $middleware->process($request, $handler);
        $replay = $middleware->process($request, $handler);
        $mismatch = $middleware->process(
            new ServerRequest('POST', '/guestbook', ['Idempotency-Key' => ['key-1']], 'message=other'),
            $handler,
        );

        Assert::same($first->getStatusCode(), 303);
        Assert::same($first->getHeaderLine('Idempotency-Replay'), 'false');
        Assert::same($replay->getStatusCode(), 303);
        Assert::same($replay->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($replay->getHeaderLine('Location'), '/guestbook?page=1');
        Assert::same($mismatch->getStatusCode(), 422);
        Assert::same($handler->calls, 1);
    }

    /**
     * The opt-in only ever adds statuses to the cacheable set: for a 2xx
     * outcome the middleware behaves exactly the same with and without it.
     */
    #[Property(runs: 200)]
    public function twoXxOutcomeIsIdenticalWithAndWithoutTheOptIn(int $statusCode, string $body): void
    {
        $plain = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );
        $optIn = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: new InMemoryIdempotencyStorage($this->clock),
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            cacheableRedirectStatuses: [303],
        );
        $plainHandler = new FakeHandler(responseStatus: $statusCode, responseBody: $body);
        $optInHandler = new FakeHandler(responseStatus: $statusCode, responseBody: $body);

        $plainFirst = $plain->process($this->keyedRequest(), $plainHandler);
        $plainReplay = $plain->process($this->keyedRequest(), $plainHandler);
        $optInFirst = $optIn->process($this->keyedRequest(), $optInHandler);
        $optInReplay = $optIn->process($this->keyedRequest(), $optInHandler);

        Assert::same($optInFirst->getStatusCode(), $plainFirst->getStatusCode());
        Assert::same((string) $optInFirst->getBody(), (string) $plainFirst->getBody());
        Assert::same($optInFirst->getHeaderLine('Idempotency-Replay'), $plainFirst->getHeaderLine('Idempotency-Replay'));
        Assert::same($optInReplay->getStatusCode(), $plainReplay->getStatusCode());
        Assert::same((string) $optInReplay->getBody(), (string) $plainReplay->getBody());
        Assert::same($optInReplay->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($plainReplay->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($optInHandler->getCallCount(), $plainHandler->getCallCount());
        Assert::same($plainHandler->getCallCount(), 1);
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function twoXxOutcomeIsIdenticalWithAndWithoutTheOptInGenerators(): array
    {
        return [
            'statusCode' => Gen::intBetween(200, 299),
            'body' => Gen::stringAscii(),
        ];
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function twoXxOutcomeIsIdenticalWithAndWithoutTheOptInExamples(): iterable
    {
        yield 'lower boundary' => [200, 'ok'];
        yield 'upper boundary' => [299, 'still a success'];
    }

    public function differentPayloadWithSameKeyReturnsUnprocessable(): void
    {
        $request1 = new FakeRequest(
            method: 'POST',
            path: '/api/users',
            body: '{"name":"John"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $request2 = new FakeRequest(
            method: 'POST',
            path: '/api/users',
            body: '{"name":"Jane"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request1, $handler);
        $response = $this->middleware->process($request2, $handler);

        Assert::same($response->getStatusCode(), 422);
    }

    public function expiredRecordDoesNotReplay(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 60,
        );

        $request = new FakeRequest(
            method: 'POST',
            path: '/api/users',
            body: '{"name":"John"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $middleware->process($request, $handler);

        $this->clock->advance(60);

        $response = $middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($handler->getCallCount(), 2);
    }

    public function differentKeysAreIndependent(): void
    {
        $request1 = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $request2 = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-2']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request1, $handler);
        $response = $this->middleware->process($request2, $handler);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($handler->getCallCount(), 2);
    }

    public function payloadMismatchResponseContainsJsonBody(): void
    {
        $request1 = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $request2 = new FakeRequest(
            method: 'POST',
            body: '{"a":2}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request1, $handler);
        $response = $this->middleware->process($request2, $handler);

        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::string((string) $response->getBody())->contains('Unprocessable');
    }

    public function replayPreservesHeaders(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request, $handler);

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 200);
    }

    public function replayReturnsExactBody(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(responseBody: '{"id":42,"name":"test"}');

        $this->middleware->process($request, $handler);

        $response = $this->middleware->process($request, $handler);

        Assert::same((string) $response->getBody(), '{"id":42,"name":"test"}');
    }

    public function replayPreservesCustomHeader(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(
            responseStatus: 201,
            responseHeader: 'X-Resource-Id',
            responseHeaderValue: '42',
        );

        $this->middleware->process($request, $handler);

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 201);
        Assert::same($response->getHeaderLine('X-Resource-Id'), '42');
        Assert::same($handler->getCallCount(), 1);
    }

    public function firstResponseCarriesReplayHeaderFalse(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );

        $response = $this->middleware->process($request, new FakeHandler());

        Assert::same($response->getHeaderLine('Idempotency-Replay'), 'false');
    }

    public function replayResponseCarriesReplayHeaderTrue(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request, $handler);

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($handler->getCallCount(), 1);
    }

    public function nonSuccessResponseCarriesNoReplayHeader(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );

        $response = $this->middleware->process($request, new FakeHandler(responseStatus: 503));

        Assert::same($response->hasHeader('Idempotency-Replay'), expected: false);
    }

    public function notExpiredJustBeforeTtl(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 60,
        );

        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(responseStatus: 201);

        $middleware->process($request, $handler);

        $this->clock->advance(59);

        $response = $middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 201);
        Assert::same($handler->getCallCount(), 1);
    }

    public function storesRecordAfterFirstRequest(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            body: '{"test":true}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(responseStatus: 201);

        $this->middleware->process($request, $handler);

        $record = $this->storage->load($this->storageKey('key-1'));

        Assert::notNull($record);
        Assert::same($record->response->statusCode, 201);
    }

    public function claimedKeyReturnsConflictWhileInFlight(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $handler = new FakeHandler();
        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 409);
        Assert::same($handler->getCallCount(), 0);
        Assert::string((string) $response->getBody())->contains('currently being processed');
    }

    public function claimConflictCarriesRetryAfterFromTheDeadlineCapability(): void
    {
        $storage = new FakeDeadlineStorage($this->storage);
        $storage->deadline = $this->clock->now()->modify('+120 seconds');

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $response = $middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->getHeaderLine('Retry-After'), '120');
    }

    public function claimConflictOmitsRetryAfterWhenTheDeadlineHasPassed(): void
    {
        $storage = new FakeDeadlineStorage($this->storage);
        $storage->deadline = $this->clock->now()->modify('-5 seconds');

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $response = $middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->hasHeader('Retry-After'), expected: false);
    }

    public function claimConflictOmitsRetryAfterWhenTheDeadlineIsNow(): void
    {
        $storage = new FakeDeadlineStorage($this->storage);
        $storage->deadline = $this->clock->now();

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $response = $middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->hasHeader('Retry-After'), expected: false);
    }

    public function claimConflictOmitsRetryAfterWhenTheCapabilityKnowsNoDeadline(): void
    {
        $storage = new FakeDeadlineStorage($this->storage);

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $response = $middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->hasHeader('Retry-After'), expected: false);
    }

    public function everyListedRedirectStatusIsCached(): void
    {
        $middleware = $this->middlewareWithCacheableRedirects(301, 303);
        $handler = new FakeHandler(responseStatus: 303, responseBody: 'see other');

        $middleware->process($this->keyedRequest(), $handler);
        $middleware->process($this->keyedRequest(), $handler);

        Assert::same($handler->getCallCount(), 1);
    }

    public function claimConflictWithoutTheDeadlineCapabilityKeepsTheBareConflict(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($request),
        );

        $response = $this->middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->hasHeader('Retry-After'), expected: false);
    }

    public function payloadMismatchConflictCarriesNoRetryAfter(): void
    {
        $storage = new FakeDeadlineStorage($this->storage);
        $storage->deadline = $this->clock->now()->modify('+120 seconds');

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $first = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($first),
        );

        $second = new FakeRequest(
            method: 'POST',
            body: '{"a":2}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $response = $middleware->process($second, new FakeHandler());

        Assert::same($response->getStatusCode(), 422);
        Assert::same($response->hasHeader('Retry-After'), expected: false);
    }

    public function claimedKeyWithDifferentPayloadReturnsUnprocessableWhileInFlight(): void
    {
        $first = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($first),
        );

        $second = new FakeRequest(
            method: 'POST',
            body: '{"a":2}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $handler = new FakeHandler();
        $response = $this->middleware->process($second, $handler);

        Assert::same($response->getStatusCode(), 422);
        Assert::same($handler->getCallCount(), 0);
        Assert::string((string) $response->getBody())->contains('different payload');
    }

    public function claimedKeyWithDifferentPayloadKeepsConflictWithoutCapability(): void
    {
        $first = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $this->storage->claim(
            $this->storageKey('key-1'),
            IdempotencyFingerprint::fromRequest($first),
        );

        // A storage that cannot expose the claim fingerprint keeps the plain
        // 409 — the capability is deliberately optional. The delegate exposes
        // only IdempotencyStorage, exactly like a backend without the feature.
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: Understudy::delegate(IdempotencyStorage::class, $this->storage),
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $second = new FakeRequest(
            method: 'POST',
            body: '{"a":2}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $response = $middleware->process($second, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::string((string) $response->getBody())->contains('currently being processed');
    }

    public function claimFailureWithoutClaimedFingerprintKeepsConflict(): void
    {
        // claim() refuses, and the capability answers nothing: the loose
        // defaults (false / null) are exactly a storage that took the claim
        // elsewhere and cannot tell which payload holds it.
        $storage = Understudy::for(IdempotencyStorage::class, ClaimedFingerprintProvider::class);
        when(fn() => $storage->claim(Arg::any(), Arg::any()))->returns(null);

        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $request = new FakeRequest(
            method: 'POST',
            body: '{"a":1}',
            headers: ['idempotency-key' => ['key-1']],
        );

        $response = $middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
    }

    public function serverErrorResponseIsNotStored(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler(responseStatus: 500);

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 500);
        Assert::null($this->storage->load($this->storageKey('key-1')));

        $retry = $this->middleware->process($request, new FakeHandler(responseStatus: 201));

        Assert::same($retry->getStatusCode(), 201);
        Assert::same($handler->getCallCount(), 1);
    }

    public function requestBodyRemainsReadableAfterFingerprinting(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            body: '{"name":"John"}',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))->returns(new FakeResponse(200));

        $this->middleware->process($request, $handler);

        $seenBody = Understudy::calls(fn() => $handler->handle(Arg::any()))[0]->args[0]
            ->getBody()->getContents();
        Assert::same($seenBody, '{"name":"John"}');
    }

    public function sameKeyDifferentQueryReturnsUnprocessable(): void
    {
        $request1 = new FakeRequest(
            method: 'POST',
            path: '/orders',
            query: 'retry=1',
            headers: ['idempotency-key' => ['key-1']],
        );
        $request2 = new FakeRequest(
            method: 'POST',
            path: '/orders',
            query: 'retry=2',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $this->middleware->process($request1, $handler);
        $response = $this->middleware->process($request2, $handler);

        Assert::same($response->getStatusCode(), 422);
        Assert::same($handler->getCallCount(), 1);
    }

    public function releasesClaimWhenHandlerThrows(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $throwingHandler = new FakeHandler(
            throwable: new \RuntimeException('boom'),
        );

        try {
            $this->middleware->process($request, $throwingHandler);
            Assert::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            Assert::same($exception->getMessage(), 'boom');
        }

        $response = $this->middleware->process($request, new FakeHandler());

        Assert::same($response->getStatusCode(), 200);
    }

    public function replayRestoresEveryCapturedHeader(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))
            ->returns(
                (new FakeResponse(201))
                    ->withHeader(name: 'Content-Type', value: 'application/json')
                    ->withHeader(name: 'Location', value: '/orders/1')
                    ->withHeader(name: 'X-Trace', value: 'abc'),
            );

        $this->middleware->process($request, $handler);
        $replay = $this->middleware->process($request, new FakeHandler());

        Assert::same($replay->getHeader('Content-Type'), ['application/json']);
        Assert::same($replay->getHeader('Location'), ['/orders/1']);
        Assert::same($replay->getHeader('X-Trace'), ['abc']);
    }

    public function lowerCaseRequestMethodIsStillIdempotent(): void
    {
        $request = new FakeRequest(
            method: 'post',
            headers: ['idempotency-key' => ['key-1']],
        );
        $handler = new FakeHandler();

        $first = $this->middleware->process($request, $handler);
        $replay = $this->middleware->process($request, $handler);

        Assert::same($first->getStatusCode(), 200);
        Assert::same($replay->getStatusCode(), 200);
        Assert::same($handler->getCallCount(), 1);
    }

    public function domainFailureIsRenderedCachedAndReplayed(): void
    {
        $renderer = new FakeDomainFailureRenderer();
        $middleware = $this->middlewareWith(renderer: $renderer);
        $request = $this->keyedRequest();
        $handler = new FakeHandler(throwable: new FakeDomainException('payment declined'));

        $first = $middleware->process($request, $handler);

        Assert::same($first->getStatusCode(), 422);
        Assert::string((string) $first->getBody())->contains('payment declined');

        $replay = $middleware->process($request, $handler);

        Assert::same($replay->getStatusCode(), 422);
        Assert::same((string) $replay->getBody(), (string) $first->getBody());
        Assert::same($replay->getHeader('Content-Type'), ['application/json']);
        Assert::same($handler->getCallCount(), 1);
        Assert::same($renderer->getCallCount(), 1);
    }

    public function renderedDomainFailureCarriesTheReplayHeader(): void
    {
        $middleware = $this->middlewareWith(renderer: new FakeDomainFailureRenderer());
        $request = $this->keyedRequest();
        $handler = new FakeHandler(throwable: new FakeDomainException('payment declined'));

        $first = $middleware->process($request, $handler);
        $replay = $middleware->process($request, $handler);

        Assert::same($first->getHeaderLine('Idempotency-Replay'), 'false');
        Assert::same($replay->getHeaderLine('Idempotency-Replay'), 'true');
    }

    public function retryableFailureIsNotCached(): void
    {
        $renderer = new FakeDomainFailureRenderer();
        $middleware = $this->middlewareWith(renderer: $renderer);
        $request = $this->keyedRequest();
        $handler = new FakeHandler(throwable: new FakeRetryableException('connection reset'));

        try {
            $middleware->process($request, $handler);
            Assert::fail('Expected FakeRetryableException');
        } catch (FakeRetryableException $exception) {
            Assert::same($exception->getMessage(), 'connection reset');
        }

        Assert::same($renderer->getCallCount(), 0);
        Assert::null($this->storage->load($this->storageKey('key-1')));

        $retry = $middleware->process($request, new FakeHandler());

        Assert::same($retry->getStatusCode(), 200);
    }

    public function failureClassifiedAsBugByAnOverrideIsNotCached(): void
    {
        $middleware = $this->middlewareWith(
            renderer: new FakeDomainFailureRenderer(),
            classifier: new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Bug]),
        );
        $request = $this->keyedRequest();

        try {
            $middleware->process($request, new FakeHandler(throwable: new FakeDomainException('bug')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException) {
            Assert::true(actual: true);
        }

        Assert::null($this->storage->load($this->storageKey('key-1')));
    }

    public function declinedDomainFailureStaysRetryable(): void
    {
        $renderer = new FakeDomainFailureRenderer(declines: true);
        $middleware = $this->middlewareWith(renderer: $renderer);
        $request = $this->keyedRequest();

        try {
            $middleware->process($request, new FakeHandler(throwable: new FakeDomainException('declined')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException) {
            Assert::true(actual: true);
        }

        Assert::same($renderer->getCallCount(), 1);
        Assert::null($this->storage->load($this->storageKey('key-1')));

        $retry = $middleware->process($request, new FakeHandler());

        Assert::same($retry->getStatusCode(), 200);
    }

    public function domainFailureStaysRetryableWithoutARenderer(): void
    {
        $request = $this->keyedRequest();

        try {
            $this->middleware->process($request, new FakeHandler(throwable: new FakeDomainException('declined')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException) {
            Assert::true(actual: true);
        }

        Assert::null($this->storage->load($this->storageKey('key-1')));
    }

    /**
     * A renderer alone caches nothing: with no class declared, a declined
     * payment and a lost connection look the same.
     */
    public function anUndeclaredFailureIsNotCachedEvenWithARenderer(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            domainFailureRenderer: new FakeDomainFailureRenderer(),
            failureClassifier: null,
        );
        $failure = new FakeDomainException('connection reset');
        $thrown = null;

        try {
            $middleware->process($this->keyedRequest(), new FakeHandler(throwable: $failure));
        } catch (FakeDomainException $e) {
            $thrown = $e;
        }

        Assert::same($thrown, $failure);
        Assert::same($middleware->process($this->keyedRequest(), new FakeHandler())->getStatusCode(), 200);
    }

    public function classifierIsNotConsultedWithoutARenderer(): void
    {
        $classifier = new CountingFailureClassifier();
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            failureClassifier: $classifier,
        );

        try {
            $middleware->process($this->keyedRequest(), new FakeHandler(throwable: new FakeDomainException('x')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException) {
            Assert::true(actual: true);
        }

        Assert::same($classifier->getCallCount(), 0);
    }

    public function brokenRendererReleasesTheClaimAndRethrowsTheOriginalFailure(): void
    {
        $middleware = $this->middlewareWith(renderer: new FakeDomainFailureRenderer(throws: true));
        $request = $this->keyedRequest();

        try {
            $middleware->process($request, new FakeHandler(throwable: new FakeDomainException('declined')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException $exception) {
            Assert::same($exception->getMessage(), 'declined');
        }

        // the claim must not outlive the failed caching attempt, or every later
        // request under this key answers 409 until the claim TTL expires
        $retry = $middleware->process($request, new FakeHandler());

        Assert::same($retry->getStatusCode(), 200);
    }

    public function storageFailureWhileCachingADomainFailureReleasesTheClaim(): void
    {
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->store(Arg::any(), Arg::any()))->throws(new \RuntimeException('storage is down'));
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            domainFailureRenderer: new FakeDomainFailureRenderer(),
            failureClassifier: new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Domain]),
        );
        $request = $this->keyedRequest();

        try {
            $middleware->process($request, new FakeHandler(throwable: new FakeDomainException('declined')));
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException $exception) {
            Assert::same($exception->getMessage(), 'declined');
        }

        Assert::instanceOf(
            $storage->claim($this->storageKey('key-1'), new IdempotencyFingerprint('any')),
            IdempotencyClaim::class,
        );
    }

    public function aStorageFailureAfterASuccessfulHandlerKeepsTheClaimAndAnswers(): void
    {
        // the handler's side effects are committed: freeing the key would let
        // the client's retry run it a second time (#46)
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->store(Arg::any(), Arg::any()))->throws(new \RuntimeException('storage is down'));
        $middleware = $this->middlewareOver($storage);
        $handler = new FakeHandler();

        $response = $middleware->process($this->keyedRequest(), $handler);
        $retry = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($response->getStatusCode(), 200);
        Assert::same($response->getHeaderLine('Idempotency-Replay'), 'false');
        Assert::same($retry->getStatusCode(), 409);
        Assert::same($handler->getCallCount(), 1);
        verify(fn() => $storage->store(Arg::any(), Arg::any()), times: 2);
        verify(fn() => $storage->release(Arg::any()), times: 0);
    }

    public function anUnreadableResponseBodyReleasesTheClaimAndRethrows(): void
    {
        // nothing to return and nothing to store: the capture failure is the
        // request's failure, and the key must stay retryable
        $response = Understudy::for(ResponseInterface::class);
        when(fn() => $response->getStatusCode())->returns(200);
        when(fn() => $response->withHeader(Arg::any(), Arg::any()))->returns($response);
        when(fn() => $response->getBody())->throws(new \RuntimeException('body is gone'));
        $handler = Understudy::for(RequestHandlerInterface::class);
        when(fn() => $handler->handle(Arg::any()))->returns($response);
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        $middleware = $this->middlewareOver($storage);

        try {
            $middleware->process($this->keyedRequest(), $handler);
            Assert::fail('Expected RuntimeException');
        } catch (\RuntimeException $exception) {
            Assert::same($exception->getMessage(), 'body is gone');
        }

        verify(fn() => $storage->release(Arg::any()), times: 1);
        verify(fn() => $storage->store(Arg::any(), Arg::any()), never: true);
    }

    public function aOneShotStorageFailureAfterASuccessfulHandlerIsStoredOnTheSecondTry(): void
    {
        $inner = new InMemoryIdempotencyStorage($this->clock);
        $storage = Understudy::delegate(IdempotencyStorage::class, $inner);
        when(fn() => $storage->store(Arg::any(), Arg::any()))
            ->throws(new \RuntimeException('deadlock'))
            ->then()->answers(static function (Invocation $call) use ($inner): bool {
                /** @var IdempotencyClaim $claim */
                $claim = $call->args[0];
                /** @var IdempotencyRecord $record */
                $record = $call->args[1];

                return $inner->store($claim, $record);
            });
        $middleware = $this->middlewareOver($storage);
        $handler = new FakeHandler();

        $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($replay->getStatusCode(), 200);
        Assert::same($replay->getHeaderLine('Idempotency-Replay'), 'true');
        Assert::same($handler->getCallCount(), 1);
        verify(fn() => $storage->store(Arg::any(), Arg::any()), times: 2);
    }

    public function aRefusedStoreAnswersInProgressInsteadOfTheHandlersResponse(): void
    {
        // the claim outlived its deadline and the key was taken over: the
        // record under it is somebody else's, so this request's own response
        // must not go out as a second result for the same key
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->store(Arg::any(), Arg::any()))->returns(false);
        $handler = new FakeHandler();

        $response = $this->middlewareOver($storage)->process($this->keyedRequest(), $handler);

        Assert::same($response->getStatusCode(), 409);
        Assert::string((string) $response->getBody())->contains('currently being processed');
        Assert::false($response->hasHeader('Idempotency-Replay'));
        Assert::false($response->hasHeader('Retry-After'));
        Assert::same($handler->getCallCount(), 1);
        verify(fn() => $storage->store(Arg::any(), Arg::any()), times: 1);
        verify(fn() => $storage->release(Arg::any()), never: true);
    }

    public function aRefusedStoreCarriesTheNewOwnersDeadline(): void
    {
        $storage = Understudy::for(IdempotencyStorage::class, ClaimedDeadlineProvider::class);
        when(fn() => $storage->claim(Arg::any(), Arg::any()))->returns(
            new IdempotencyClaim($this->storageKey('key-1'), new IdempotencyFingerprint('any'), 'token'),
        );
        when(fn() => $storage->store(Arg::any(), Arg::any()))->returns(false);
        when(fn() => $storage->claimedDeadline(Arg::any()))->returns($this->clock->now()->modify('+42 seconds'));

        $response = $this->middlewareOver($storage)->process($this->keyedRequest(), new FakeHandler());

        Assert::same($response->getStatusCode(), 409);
        Assert::same($response->getHeaderLine('Retry-After'), '42');
    }

    public function aRefusedStoreOfADomainFailureAnswersInProgress(): void
    {
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->store(Arg::any(), Arg::any()))->returns(false);
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            domainFailureRenderer: new FakeDomainFailureRenderer(),
            failureClassifier: new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Domain]),
        );

        $response = $middleware->process(
            $this->keyedRequest(),
            new FakeHandler(throwable: new FakeDomainException('declined')),
        );

        Assert::same($response->getStatusCode(), 409);
        verify(fn() => $storage->release(Arg::any()), never: true);
    }

    /**
     * @param \Closure(IdempotencyRecord): ?IdempotencyResponse $stored what the key holds after the refusal
     */
    #[DataProvider('refusedRetryProvider')]
    public function aRefusalOnTheSecondTryIsJudgedByTheRecordUnderTheKey(\Closure $stored, int $status): void
    {
        // the first try threw, before the write or after it: a refusal of the
        // second one reads the same in both cases
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        $record = null;
        when(fn() => $storage->store(Arg::any(), Arg::any()))
            ->answers(static function (Invocation $call) use (&$record): never {
                $record = $call->args[1];

                throw new \RuntimeException('connection lost');
            })
            ->then()->returns(false);
        when(fn() => $storage->load(Arg::any()))->answers(function () use (&$record, $stored): ?IdempotencyRecord {
            $response = $record instanceof IdempotencyRecord ? $stored($record) : null;

            return $response === null ? null : IdempotencyRecord::create(
                key: $record->key,
                fingerprint: $record->fingerprint,
                response: $response,
                clock: $this->clock,
                ttlSeconds: 60,
            );
        });

        $response = $this->middlewareOver($storage)->process($this->keyedRequest(), new FakeHandler());

        Assert::same($response->getStatusCode(), $status);
        verify(fn() => $storage->store(Arg::any(), Arg::any()), times: 2);
    }

    public static function refusedRetryProvider(): iterable
    {
        $with = static fn(?int $status = null, ?array $headers = null, ?string $body = null): \Closure
            => static fn(IdempotencyRecord $record): IdempotencyResponse => new IdempotencyResponse(
                statusCode: $status ?? $record->response->statusCode,
                headers: $headers ?? $record->response->headers,
                body: $body ?? $record->response->body,
            );

        yield 'its own record' => [$with(), 200];
        yield 'its own record, headers in another order' => [
            static fn(IdempotencyRecord $record): IdempotencyResponse => new IdempotencyResponse(
                statusCode: $record->response->statusCode,
                headers: array_reverse($record->response->headers, preserve_keys: true),
                body: $record->response->body,
            ),
            200,
        ];
        yield 'another body' => [$with(body: 'result of another request'), 409];
        yield 'another status' => [$with(status: 201), 409];
        yield 'other headers' => [$with(headers: ['X-Other' => ['1']]), 409];
        yield 'a claim of another request' => [static fn(): ?IdempotencyResponse => null, 409];
        yield 'the key cannot be read' => [static fn(): never => throw new \RuntimeException('connection lost'), 200];
    }

    public function failingReleaseDoesNotReplaceTheHandlerFailure(): void
    {
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->release(Arg::any()))->throws(new \RuntimeException('release is down'));
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        try {
            $middleware->process(
                $this->keyedRequest(),
                new FakeHandler(throwable: new FakeDomainException('payment declined')),
            );
            Assert::fail('Expected FakeDomainException');
        } catch (FakeDomainException $exception) {
            // the cleanup error must not surface in place of the reason the
            // request failed — the caller can only act on the latter
            Assert::same($exception->getMessage(), 'payment declined');
        }
    }

    #[DataProvider('uncachedStatusesProvider')]
    public function failingReleaseDoesNotReplaceAnUncachedResponse(int $status): void
    {
        $storage = Understudy::delegate(IdempotencyStorage::class, new InMemoryIdempotencyStorage($this->clock));
        when(fn() => $storage->release(Arg::any()))->throws(new \RuntimeException('release is down'));
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        $response = $middleware->process($this->keyedRequest(), new FakeHandler(responseStatus: $status));

        Assert::same($response->getStatusCode(), $status);
    }

    /** @return iterable<string, array{int}> */
    public static function uncachedStatusesProvider(): iterable
    {
        yield 'redirect' => [303];
        yield 'client error' => [422];
        yield 'server error' => [503];
    }

    public function cachedDomainFailureStillDetectsAPayloadMismatch(): void
    {
        $middleware = $this->middlewareWith(renderer: new FakeDomainFailureRenderer());
        $handler = new FakeHandler(throwable: new FakeDomainException('declined'));

        $middleware->process($this->keyedRequest(body: '{"amount":1}'), $handler);
        $mismatch = $middleware->process($this->keyedRequest(body: '{"amount":2}'), $handler);

        Assert::same($mismatch->getStatusCode(), 422);
        Assert::string((string) $mismatch->getBody())->contains('different payload');
        Assert::same($handler->getCallCount(), 1);
    }

    /**
     * The roadmap guarantee for item 1: once a domain failure is cached, a retry
     * under the same key never re-runs the handler, whatever status the renderer
     * chose.
     */
    #[Property(runs: 200)]
    public function cachedDomainFailureIsNeverReExecuted(int $statusCode, string $message): void
    {
        $clock = new FakeClock();
        $storage = new InMemoryIdempotencyStorage($clock);
        $middleware = new IdempotencyMiddleware(
            keyExtractor: new HeaderIdempotencyKeyExtractor(),
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            domainFailureRenderer: new FakeDomainFailureRenderer(statusCode: $statusCode),
            failureClassifier: new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Domain]),
        );
        $request = $this->keyedRequest();
        $handler = new FakeHandler(throwable: new FakeDomainException($message));

        $first = $middleware->process($request, $handler);
        $replay = $middleware->process($request, $handler);

        Assert::same($handler->getCallCount(), 1);
        Assert::same($replay->getStatusCode(), $first->getStatusCode());
        Assert::same((string) $replay->getBody(), (string) $first->getBody());
    }

    /** @return array<string, ArbitraryInterface> */
    public static function cachedDomainFailureIsNeverReExecutedGenerators(): array
    {
        return [
            'statusCode' => Gen::intBetween(400, 499),
            'message' => Gen::stringAscii(),
        ];
    }

    public function malformedKeyYieldsBadRequestInsteadOfServerError(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            path: '/api/payments',
            headers: ['idempotency-key' => ['not a valid key']],
        );
        $handler = new FakeHandler();

        $response = $this->middleware->process($request, $handler);

        Assert::same($response->getStatusCode(), 400);
        Assert::same($handler->getCallCount(), 0);
        Assert::string((string) $response->getBody())->contains('Idempotency key has an invalid format');
    }

    public function overLongKeyYieldsBadRequest(): void
    {
        $request = new FakeRequest(
            method: 'POST',
            path: '/api/payments',
            headers: ['idempotency-key' => [str_repeat('a', 256)]],
        );

        Assert::same($this->middleware->process($request, new FakeHandler())->getStatusCode(), 400);
    }

    /**
     * A key the extractor requires and the client did not send is the client's
     * error, answered like the `Reject` policy answers it.
     */
    public function requiredKeyMissingFromThePayloadIsABadRequest(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: new PayloadIdempotencyKeyExtractor('order.id'),
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );
        $handler = new FakeHandler();

        $response = $middleware->process(new FakeRequest(method: 'POST'), $handler);

        Assert::same($response->getStatusCode(), 400);
        Assert::same($response->getHeaderLine('Content-Type'), 'application/json');
        Assert::same((string) $response->getBody(), '{"error":"Bad Request","message":"Idempotency key is required"}');
        Assert::same($handler->getCallCount(), 0);
    }

    /**
     * Only the extractor's own exception is the client's error: the same class
     * thrown by the handler is a failure like any other.
     */
    public function missingKeyExceptionOfTheHandlerIsNotABadRequest(): void
    {
        $failure = new MissingKeyException('from the handler');
        $handler = new readonly class ($failure) implements \Psr\Http\Server\RequestHandlerInterface {
            public function __construct(private MissingKeyException $failure) {}

            #[\Override]
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                throw $this->failure;
            }
        };
        $thrown = null;

        try {
            $this->middleware->process(new FakeRequest(method: 'POST', headers: ['idempotency-key' => ['key-1']]), $handler);
        } catch (MissingKeyException $e) {
            $thrown = $e;
        }

        Assert::same($thrown, $failure);
    }

    /**
     * A scope resolver blowing up is a deployment error (the application decides
     * what the attribute holds), so it must not be answered as a bad request.
     */
    public function scopeResolverFailureIsNotReportedAsBadRequest(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
        );

        try {
            $middleware->process(
                new FakeRequest(
                    method: 'POST',
                    headers: ['idempotency-key' => ['key-1']],
                    attributes: ['user' => new \stdClass()],
                ),
                new FakeHandler(),
            );
            Assert::fail('Expected \InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            Assert::true(actual: true);
        }
    }

    public function setCookieIsNeitherStoredNorReplayed(): void
    {
        $handler = new FakeHandler(responseHeader: 'Set-Cookie', responseHeaderValue: 'PHPSESSID=secret');

        $first = $this->middleware->process($this->keyedRequest(), $handler);
        Assert::same($first->getHeader('Set-Cookie'), ['PHPSESSID=secret']);

        $replay = $this->middleware->process($this->keyedRequest(), $handler);

        Assert::same($handler->getCallCount(), 1);
        Assert::same($replay->getHeader('Set-Cookie'), []);
    }

    /**
     * The deny-list is matched case-insensitively: a handler is free to spell
     * the header the way PSR-7 preserves it.
     */
    public function excludedHeadersAreMatchedCaseInsensitively(): void
    {
        $handler = new FakeHandler(responseHeaders: ['SET-COOKIE' => 'PHPSESSID=secret']);

        $this->middleware->process($this->keyedRequest(), $handler);
        $replay = $this->middleware->process($this->keyedRequest(), $handler);

        Assert::same($handler->getCallCount(), 1);
        Assert::same($replay->getHeader('Set-Cookie'), []);
    }

    /**
     * An excluded header must skip only itself: everything after it in the
     * header map still has to be captured.
     */
    public function headersAfterAnExcludedOneAreStillCaptured(): void
    {
        $handler = new FakeHandler(responseHeaders: [
            'Set-Cookie' => 'PHPSESSID=secret',
            'X-Trace-Id' => 'trace-1',
        ]);

        $this->middleware->process($this->keyedRequest(), $handler);
        $replay = $this->middleware->process($this->keyedRequest(), $handler);

        Assert::same($replay->getHeader('Set-Cookie'), []);
        Assert::same($replay->getHeader('X-Trace-Id'), ['trace-1']);
    }

    public function additionalExcludedResponseHeadersAreConfigurable(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            additionalExcludedResponseHeaders: ['X-Secret'],
        );
        $handler = new FakeHandler(responseHeader: 'X-Secret', responseHeaderValue: 'shh');

        $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($replay->getHeader('X-Secret'), []);
    }

    /**
     * Regression: the argument used to *replace* the built-in list, so hiding
     * one header of your own silently re-enabled storing and replaying
     * `Set-Cookie` and every hop-by-hop header.
     */
    public function aCustomListNeverReEnablesTheBuiltInExclusions(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            additionalExcludedResponseHeaders: ['X-Secret'],
        );
        $handler = new FakeHandler(responseHeaders: [
            'X-Secret' => 'shh',
            'Set-Cookie' => 'PHPSESSID=secret',
            'Connection' => 'keep-alive',
            'X-Trace-Id' => 'trace-1',
        ]);

        $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($handler->getCallCount(), 1);
        Assert::same($replay->getHeader('X-Secret'), []);
        Assert::same($replay->getHeader('Set-Cookie'), []);
        Assert::same($replay->getHeader('Connection'), []);
        Assert::same($replay->getHeader('X-Trace-Id'), ['trace-1']);
    }

    /**
     * An empty list is the default and must behave exactly like the built-in
     * one — the caller-supplied names only ever extend it.
     */
    public function anEmptyAdditionalListKeepsTheBuiltInExclusions(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            additionalExcludedResponseHeaders: [],
        );
        $handler = new FakeHandler(responseHeader: 'Set-Cookie', responseHeaderValue: 'PHPSESSID=secret');

        $middleware->process($this->keyedRequest(), $handler);
        $replay = $middleware->process($this->keyedRequest(), $handler);

        Assert::same($replay->getHeader('Set-Cookie'), []);
    }

    /**
     * Regression for the cross-caller replay: an identical key and an identical
     * payload from a different principal must run the handler again and get its
     * own response, never the first caller's.
     */
    public function differentCallersNeverShareARecord(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
        );
        $handler = new FakeHandler();

        $middleware->process($this->callerRequest('alice'), $handler);
        $middleware->process($this->callerRequest('mallory'), $handler);

        Assert::same($handler->getCallCount(), 2);
    }

    public function theSameCallerStillReplays(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
        );
        $handler = new FakeHandler();

        $middleware->process($this->callerRequest('alice'), $handler);
        $middleware->process($this->callerRequest('alice'), $handler);

        Assert::same($handler->getCallCount(), 1);
    }

    /**
     * The same key under two endpoints is two records: the endpoint scope rides
     * on top of the caller scope through the composite.
     */
    public function differentEndpointsNeverShareARecord(): void
    {
        $middleware = new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new CompositeScopeResolver(
                new RequestAttributeScopeResolver(attribute: 'user'),
                new RequestTargetScopeResolver(),
            ),
        );
        $handler = new FakeHandler();

        $middleware->process($this->callerRequest('alice', '/api/payments'), $handler);
        $middleware->process($this->callerRequest('alice', '/api/refunds'), $handler);

        Assert::same($handler->getCallCount(), 2);
    }

    /**
     * The key the middleware actually addresses: every key is namespaced by the
     * scope resolver before it reaches storage.
     */
    private function storageKey(string $value): IdempotencyKey
    {
        return (new SharedKeyspaceScopeResolver())
            ->resolve(new FakeRequest())
            ->apply(new IdempotencyKey($value));
    }

    private function callerRequest(string $caller, string $path = '/api/payments'): FakeRequest
    {
        return new FakeRequest(
            method: 'POST',
            path: $path,
            body: '{"amount":1}',
            headers: ['idempotency-key' => ['key-1']],
            attributes: ['user' => $caller],
        );
    }

    private function middlewareWith(
        FakeDomainFailureRenderer $renderer,
        ?FailureClassifier $classifier = null,
    ): IdempotencyMiddleware {
        return new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 3600,
            domainFailureRenderer: $renderer,
            failureClassifier: $classifier ?? new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Domain]),
        );
    }

    private function middlewareOver(IdempotencyStorage $storage): IdempotencyMiddleware
    {
        return new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );
    }

    private function keyedRequest(string $body = '{"amount":1}'): FakeRequest
    {
        return new FakeRequest(
            method: 'POST',
            path: '/api/payments',
            body: $body,
            headers: ['idempotency-key' => ['key-1']],
        );
    }

    private function middlewareWithCacheableRedirects(int ...$statuses): IdempotencyMiddleware
    {
        return new IdempotencyMiddleware(
            keyExtractor: $this->extractor,
            storage: $this->storage,
            responseFactory: new FakeResponseFactory(),
            clock: $this->clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
            ttlSeconds: 3600,
            cacheableRedirectStatuses: array_values($statuses),
        );
    }
}
