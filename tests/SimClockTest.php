<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(SimClock::class)]
final class SimClockTest
{
    public function startsAtTheGivenSecond(): void
    {
        $clock = new SimClock(startSeconds: 100);

        Assert::same($clock->seconds(), 100);
        Assert::same($clock->now()->getTimestamp(), 100);
    }

    public function startsAtADefaultSecond(): void
    {
        Assert::same((new SimClock())->seconds(), 1_000_000_000);
    }

    public function startingAtZeroIsAllowed(): void
    {
        Assert::same((new SimClock(startSeconds: 0))->seconds(), 0);
    }

    public function advanceMovesTime(): void
    {
        $clock = new SimClock(startSeconds: 0);
        $clock->advance(30);
        $clock->advance(0);

        Assert::same($clock->seconds(), 30);
        Assert::same($clock->now()->format('Y-m-d H:i:s'), '1970-01-01 00:00:30');
    }

    public function refusesANegativeStart(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Start must not be negative, got -1');

        new SimClock(startSeconds: -1);
    }

    public function refusesToGoBackwards(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Time only moves forward, got -1 seconds');

        (new SimClock())->advance(-1);
    }

    public function advanceBeforeRefusesToGoBackwards(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Time only moves forward, got -5 seconds');

        (new SimClock())->advanceBefore(-5, []);
    }

    public function advanceBeforeStopsOneSecondShortOfTheNearestDeadline(): void
    {
        $clock = new SimClock(startSeconds: 100);

        Assert::same($clock->advanceBefore(500, [400, 150, 90]), 49);
        Assert::same($clock->seconds(), 149);
        Assert::same($clock->advanceBefore(500, [150]), 0);
        Assert::same($clock->advanceBefore(10, [150]), 0);
    }

    public function advanceBeforeIgnoresDeadlinesAlreadyPassed(): void
    {
        $clock = new SimClock(startSeconds: 100);

        Assert::same($clock->advanceBefore(20, [100, 50]), 20);
        Assert::same($clock->seconds(), 120);
    }

    public function advanceBeforeMovesTheFullStepWhenNoDeadlineIsInTheWay(): void
    {
        $clock = new SimClock(startSeconds: 100);

        Assert::same($clock->advanceBefore(20, [121]), 20);
        Assert::same($clock->advanceBefore(5, []), 5);
    }

    /**
     * Time never runs backwards, and never reaches a deadline that was ahead.
     *
     * @param list<int> $steps
     * @param list<int> $deadlines
     */
    #[Property(runs: 200)]
    public function advanceBeforeNeverReachesADeadlineAhead(array $steps, array $deadlines): void
    {
        $clock = new SimClock(startSeconds: 0);

        foreach ($steps as $step) {
            $before = $clock->seconds();
            $ahead = array_filter($deadlines, static fn(int $deadline): bool => $deadline > $before);
            $moved = $clock->advanceBefore($step, $deadlines);

            Assert::true($moved >= 0 && $moved <= $step);
            Assert::same($clock->seconds(), $before + $moved);

            foreach ($ahead as $deadline) {
                Assert::true($clock->seconds() < $deadline);
            }
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function advanceBeforeNeverReachesADeadlineAheadGenerators(): array
    {
        return [
            'steps' => Gen::arrayOf(Gen::intBetween(0, 300), maxSize: 20),
            'deadlines' => Gen::arrayOf(Gen::intBetween(0, 2000), maxSize: 5),
        ];
    }
}
