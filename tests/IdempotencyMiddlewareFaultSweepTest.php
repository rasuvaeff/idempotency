<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Rasuvaeff\Idempotency\HeaderIdempotencyKeyExtractor;
use Rasuvaeff\Idempotency\IdempotencyMiddleware;
use Rasuvaeff\Idempotency\InMemoryIdempotencyStorage;
use Rasuvaeff\Idempotency\SharedKeyspaceScopeResolver;
use Rasuvaeff\Idempotency\Tests\Support\FaultyStorage;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\InjectedFault;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Fails every storage call in turn, before and after its effect, alone and in pairs.
 */
#[Test]
#[Covers(IdempotencyMiddleware::class)]
final class IdempotencyMiddlewareFaultSweepTest
{
    /** @param list<string> $operations */
    #[DataProvider('statusProvider')]
    public function onceTheHandlerRanTheClientGetsItsAnswer(int $status, array $operations): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults) use ($status): void {
            $handler = new FakeHandler(responseStatus: $status);
            [$answer, $middleware] = self::send($faults, $handler);

            if ($answer !== $status) {
                self::check($handler->getCallCount() === 0, 'the handler ran and its answer is lost');

                return;
            }

            // the client retries the same key once the storage is back
            $faults->disarm();
            $middleware->process(self::request(), $handler);
            self::check($status !== 200 || $handler->getCallCount() === 1, 'a successful handler ran twice');
        });

        Assert::same($report->operations, $operations);
    }

    public function aThrowingHandlerIsNotHiddenByTheStorage(): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults): void {
            $handler = new FakeHandler(throwable: new FakeDomainException('payment declined'));

            try {
                self::send($faults, $handler);
            } catch (FakeDomainException) {
                return;
            }

            self::check($handler->getCallCount() === 0, 'the failure of the handler is lost');
        });

        Assert::same($report->operations, ['load', 'claim', 'release']);
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function statusProvider(): iterable
    {
        yield 'success' => [200, ['load', 'claim', 'store']];
        yield 'redirect' => [303, ['load', 'claim', 'release']];
        yield 'client error' => [422, ['load', 'claim', 'release']];
        yield 'server error' => [503, ['load', 'claim', 'release']];
    }

    /** @return array{int|null, IdempotencyMiddleware} the status, null when the storage failed the request */
    private static function send(Faults $faults, FakeHandler $handler): array
    {
        $clock = new FakeClock();
        $middleware = new IdempotencyMiddleware(
            keyExtractor: new HeaderIdempotencyKeyExtractor(),
            storage: new FaultyStorage(new InMemoryIdempotencyStorage($clock), $faults),
            responseFactory: new FakeResponseFactory(),
            clock: $clock,
            scopeResolver: new SharedKeyspaceScopeResolver(),
        );

        try {
            return [$middleware->process(self::request(), $handler)->getStatusCode(), $middleware];
        } catch (InjectedFault) {
            return [null, $middleware];
        }
    }

    private static function request(): FakeRequest
    {
        return new FakeRequest(
            method: 'POST',
            path: '/api/payments',
            body: '{"amount":1}',
            headers: ['idempotency-key' => ['key-1']],
        );
    }

    private static function check(bool $holds, string $violation): void
    {
        if (!$holds) {
            throw new SimulationViolation($violation);
        }
    }
}
