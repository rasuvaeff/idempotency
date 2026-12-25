<?php

declare(strict_types=1);

namespace Rasuvaeff\Idempotency\Tests;

use Rasuvaeff\Idempotency\DefaultFailureClassifier;
use Rasuvaeff\Idempotency\FailureClassifier;
use Rasuvaeff\Idempotency\FailureKind;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(DefaultFailureClassifier::class)]
final class DefaultFailureClassifierTest
{
    private DefaultFailureClassifier $classifier;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->classifier = new DefaultFailureClassifier();
    }

    public function implementsClassifierInterface(): void
    {
        Assert::instanceOf($this->classifier, FailureClassifier::class);
    }

    /**
     * A connection error is a plain exception too: nothing is a domain outcome
     * until the application says so.
     */
    public function anUndeclaredExceptionIsNotADomainFailure(): void
    {
        Assert::same($this->classifier->classify(new FakeDomainException('declined')), FailureKind::Infrastructure);
    }

    public function aDeclaredClassIsADomainFailure(): void
    {
        $classifier = new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Domain]);

        Assert::same($classifier->classify(new FakeDomainException('declined')), FailureKind::Domain);
    }

    public function classifiesRetryableMarkerAsInfrastructure(): void
    {
        Assert::same(
            $this->classifier->classify(new FakeRetryableException('connection reset')),
            FailureKind::Infrastructure,
        );
    }

    public function classifiesErrorAsInfrastructure(): void
    {
        Assert::same($this->classifier->classify(new \Error('boom')), FailureKind::Infrastructure);
    }

    public function classifiesErrorSubclassAsInfrastructure(): void
    {
        Assert::same($this->classifier->classify(new \TypeError('bad type')), FailureKind::Infrastructure);
    }

    public function aClassCanBeDeclaredABug(): void
    {
        $classifier = new DefaultFailureClassifier([FakeDomainException::class => FailureKind::Bug]);

        Assert::same($classifier->classify(new FakeDomainException('oops')), FailureKind::Bug);
    }

    /**
     * The marker singles out the transient members of a declared family.
     */
    public function theRetryableMarkerWinsOverADeclaredParent(): void
    {
        $classifier = new DefaultFailureClassifier([\Exception::class => FailureKind::Domain]);

        Assert::same($classifier->classify(new FakeRetryableException('timeout')), FailureKind::Infrastructure);
        Assert::same($classifier->classify(new FakeDomainException('declined')), FailureKind::Domain);
    }

    public function aDeclaredClassMatchesByInstanceOf(): void
    {
        $classifier = new DefaultFailureClassifier([\RuntimeException::class => FailureKind::Bug]);

        Assert::same($classifier->classify(new FakeDomainException('oops')), FailureKind::Bug);
    }

    public function declarationOrderDecidesTheWinner(): void
    {
        $classifier = new DefaultFailureClassifier([
            FakeDomainException::class => FailureKind::Domain,
            \RuntimeException::class => FailureKind::Bug,
        ]);

        Assert::same($classifier->classify(new FakeDomainException('oops')), FailureKind::Domain);
    }

    public function aClassThatDoesNotMatchDecidesNothing(): void
    {
        $classifier = new DefaultFailureClassifier([\LogicException::class => FailureKind::Domain]);

        Assert::same($classifier->classify(new FakeDomainException('oops')), FailureKind::Infrastructure);
    }

    #[Property(runs: 200)]
    public function retryableMarkerIsNeverADomainFailure(string $message): void
    {
        Assert::same(
            (new DefaultFailureClassifier([\Throwable::class => FailureKind::Domain]))->classify(new FakeRetryableException($message)),
            FailureKind::Infrastructure,
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function retryableMarkerIsNeverADomainFailureGenerators(): array
    {
        return ['message' => Gen::stringAscii()];
    }
}
