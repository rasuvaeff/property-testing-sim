<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Drain::class)]
final class DrainTest
{
    public function aSettledSystemTakesNoRounds(): void
    {
        $steps = 0;

        Assert::same((new Drain(maxRounds: 5))->run(static fn(): bool => true, static function () use (&$steps): void {
            ++$steps;
        }), 0);
        Assert::same($steps, 0);
    }

    public function stepsUntilSettledAndReportsTheRounds(): void
    {
        $left = 3;
        $rounds = [];

        $used = (new Drain(maxRounds: 5))->run(
            static function () use (&$left): bool {
                return $left === 0;
            },
            static function (int $round) use (&$left, &$rounds): void {
                $rounds[] = $round;
                --$left;
            },
        );

        Assert::same($used, 3);
        Assert::same($rounds, [0, 1, 2]);
    }

    public function settlingOnTheLastRoundIsNotAViolation(): void
    {
        $left = 2;

        Assert::same((new Drain(maxRounds: 2))->run(static function () use (&$left): bool {
            return $left === 0;
        }, static function () use (&$left): void {
            --$left;
        }), 2);
    }

    public function aSystemThatNeverSettlesIsALivenessViolation(): void
    {
        $trace = new Trace();
        $trace->add('w0 crashes');

        $steps = 0;

        try {
            (new Drain(maxRounds: 3))->run(static fn(): bool => false, static function () use (&$steps): void {
                ++$steps;
            }, $trace);
            Assert::fail('expected a SimulationViolation');
        } catch (SimulationViolation $e) {
            Assert::same($e->getMessage(), 'The system did not settle within 3 rounds; trace: w0 crashes');
        }

        Assert::same($steps, 3);
    }

    public function aOneRoundLimitIsAllowed(): void
    {
        Assert::same((new Drain(maxRounds: 1))->run(static fn(): bool => true, static function (): void {}), 0);
    }

    public function refusesANonPositiveRoundLimit(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Max rounds must be positive, got 0');

        new Drain(maxRounds: 0);
    }
}
