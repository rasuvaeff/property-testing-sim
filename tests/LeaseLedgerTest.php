<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\Lease;
use Rasuvaeff\PropertyTesting\Sim\LeaseLedger;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LeaseLedger::class)]
#[Covers(Lease::class)]
final class LeaseLedgerTest
{
    public function aLeaseIsValidUntilItsExpirySecond(): void
    {
        $lease = new Lease(key: 'd0', holder: 'w0', grantedAt: 100, expiresAt: 400);

        Assert::true($lease->isValidAt(100));
        Assert::true($lease->isValidAt(399));
        Assert::false($lease->isValidAt(400));
    }

    public function aFreeKeyIsGrantedWithoutPreemption(): void
    {
        $ledger = new LeaseLedger();

        Assert::null($ledger->grant('d0', 'w0', now: 100, ttl: 300));
        Assert::same(
            array_map(static fn(Lease $l): array => [$l->key, $l->holder, $l->grantedAt, $l->expiresAt], $ledger->heldBy('w0')),
            [['d0', 'w0', 100, 400]],
        );
    }

    public function takingAKeyInsideAnotherHoldersLeaseReportsThePreemption(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);

        $preempted = $ledger->grant('d0', 'w1', now: 399, ttl: 300);

        Assert::instanceOf($preempted, Lease::class);
        Assert::same($preempted->holder, 'w0');
        Assert::same($preempted->expiresAt, 400);
    }

    public function takingAKeyAfterTheLeaseRanOutIsNoPreemption(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);

        Assert::null($ledger->grant('d0', 'w1', now: 400, ttl: 300));
    }

    public function aHolderRetakingItsOwnKeyIsNoPreemption(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);

        Assert::null($ledger->grant('d0', 'w0', now: 200, ttl: 300));
        Assert::same(\count($ledger->heldBy('w0')), 2);
    }

    public function aNumericHolderRetakingItsOwnKeyIsNoPreemption(): void
    {
        foreach (['7', '0'] as $holder) {
            $ledger = new LeaseLedger();
            $ledger->grant('42', $holder, now: 100, ttl: 300);

            Assert::null($ledger->grant('42', $holder, now: 200, ttl: 300));
            Assert::same($ledger->heldBy($holder)[1]->holder, $holder);
        }
    }

    public function aNumericForeignHolderStillPreempts(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('42', '7', now: 100, ttl: 300);

        Assert::same($ledger->grant('42', '0', now: 200, ttl: 300)?->holder, '7');
    }

    public function severalForeignLeasesReportTheEarliest(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w1', now: 100, ttl: 300);
        $ledger->grant('d0', 'w0', now: 50, ttl: 300);
        $ledger->grant('d0', 'w2', now: 150, ttl: 300);

        $preempted = $ledger->grant('d0', 'w3', now: 200, ttl: 300);

        Assert::same($preempted?->holder, 'w0');
        Assert::same($preempted->grantedAt, 50);
        Assert::same(\count($ledger->heldBy('w0')), 1);
    }

    public function foreignLeasesGrantedAtTheSameSecondReportTheFirstRecorded(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);
        $ledger->grant('d0', 'w1', now: 100, ttl: 300);

        Assert::same($ledger->grant('d0', 'w2', now: 200, ttl: 300)?->holder, 'w0');
    }

    public function otherKeysDoNotPreempt(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);

        Assert::null($ledger->grant('d1', 'w1', now: 100, ttl: 300));
    }

    public function takeHandsBackTheOldestLeaseFirst(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);
        $ledger->grant('d1', 'w0', now: 110, ttl: 300);

        Assert::same($ledger->take('w0')?->key, 'd0');
        Assert::same($ledger->take('w0')?->key, 'd1');
        Assert::null($ledger->take('w0'));
        Assert::null($ledger->take('nobody'));
        Assert::true($ledger->isEmpty());
    }

    public function forgetDropsEverythingAHolderHeld(): void
    {
        $ledger = new LeaseLedger();
        $ledger->grant('d0', 'w0', now: 100, ttl: 300);
        $ledger->grant('d2', 'w0', now: 100, ttl: 300);
        $ledger->grant('d1', 'w1', now: 100, ttl: 300);

        Assert::same(array_map(static fn(Lease $l): string => $l->key, $ledger->forget('w0')), ['d0', 'd2']);
        Assert::same($ledger->heldBy('w0'), []);
        Assert::same($ledger->forget('w0'), []);
        Assert::false($ledger->isEmpty());
        Assert::null($ledger->grant('d0', 'w2', now: 101, ttl: 300));
    }

    public function deadlinesListEveryHeldExpiry(): void
    {
        $ledger = new LeaseLedger();
        Assert::same($ledger->deadlines(), []);
        Assert::true($ledger->isEmpty());

        $ledger->grant('d0', 'w0', now: 100, ttl: 300);
        $ledger->grant('d1', 'w1', now: 150, ttl: 60);

        Assert::same($ledger->deadlines(), [400, 210]);
    }

    public function aOneSecondLeaseIsAllowed(): void
    {
        Assert::null((new LeaseLedger())->grant('d0', 'w0', now: 0, ttl: 1));
    }

    public function refusesANonPositiveTtl(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Lease TTL must be positive, got 0');

        (new LeaseLedger())->grant('d0', 'w0', now: 0, ttl: 0);
    }

    /**
     * Against a model that remembers each holder's latest grant per key: the
     * ledger reports a preemption exactly when another holder's lease is valid.
     *
     * @param list<array{0: non-empty-string, 1: non-empty-string, 2: int}> $grants key, holder, seconds since the previous grant
     */
    #[Property(runs: 300)]
    public function aPreemptionIsReportedExactlyWhenAnotherValidLeaseExists(array $grants): void
    {
        $ledger = new LeaseLedger();
        /** @var array<string, array<string, int>> $expiry key => holder => latest expiry */
        $expiry = [];
        $now = 0;

        foreach ($grants as [$key, $holder, $wait]) {
            $now += $wait;
            $othersValid = false;

            foreach ($expiry[$key] ?? [] as $other => $until) {
                if ($other !== $holder && $now < $until) {
                    $othersValid = true;
                }
            }

            $preempted = $ledger->grant($key, $holder, now: $now, ttl: 100);

            Assert::same($preempted instanceof \Rasuvaeff\PropertyTesting\Sim\Lease, $othersValid);
            $expiry[$key][$holder] = $now + 100;
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function aPreemptionIsReportedExactlyWhenAnotherValidLeaseExistsGenerators(): array
    {
        return ['grants' => Gen::arrayOf(
            Gen::tuple(Gen::elements(['a', 'b']), Gen::elements(['w0', 'w1', 'w2']), Gen::intBetween(0, 200)),
            maxSize: 25,
        )];
    }
}
