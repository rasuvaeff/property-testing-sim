<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\Completion;
use Rasuvaeff\PropertyTesting\Sim\InFlight;
use Rasuvaeff\PropertyTesting\Sim\InFlightCall;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(InFlight::class)]
#[Covers(InFlightCall::class)]
#[Covers(Completion::class)]
final class InFlightTest
{
    public function aCallThatNeverPausesCompletesInsideStart(): void
    {
        $inFlight = new InFlight();

        $done = $inFlight->start('d0', static fn(): string => 'ok', now: 5, label: '#1 d0', owner: 'w0');

        Assert::instanceOf($done, Completion::class);
        Assert::same([$done->value, $done->error, $done->failed()], ['ok', null, false]);
        Assert::same([$done->call->key, $done->call->label, $done->call->owner, $done->call->startedAt, $done->call->awaited], ['d0', '#1 d0', 'w0', 5, true]);
        Assert::true($inFlight->isEmpty());
    }

    public function aCallThatThrowsBeforePausingCompletesWithTheError(): void
    {
        $inFlight = new InFlight();

        $done = $inFlight->start('d0', static function (): never {
            throw new \RuntimeException('down');
        }, now: 0);

        Assert::true($done?->failed());
        Assert::same($done?->error?->getMessage(), 'down');
        Assert::null($done?->value);
        Assert::same($done?->call->label, 'd0');
        Assert::true($inFlight->isEmpty());
    }

    public function aPausedCallIsInFlightUntilFinished(): void
    {
        $inFlight = new InFlight();
        $steps = [];

        $started = $inFlight->start('d0', static function () use (&$steps): string {
            $steps[] = 'before';
            InFlight::pause();
            $steps[] = 'after';

            return 'done';
        }, now: 10);

        Assert::null($started);
        Assert::same($steps, ['before']);
        Assert::same([$inFlight->count(), $inFlight->isEmpty(), $inFlight->awaits('d0'), $inFlight->awaits('d1')], [1, false, true, false]);

        $done = $inFlight->finish(0);

        Assert::same($steps, ['before', 'after']);
        Assert::same([$done?->value, $done?->call->key, $done?->call->startedAt], ['done', 'd0', 10]);
        Assert::true($inFlight->isEmpty());
    }

    public function anErrorAfterThePauseCompletesTheCall(): void
    {
        $inFlight = new InFlight();
        $inFlight->start('d0', static function (): never {
            InFlight::pause();

            throw new \RuntimeException('late');
        }, now: 0);

        $done = $inFlight->finish(7);

        Assert::same($done?->error?->getMessage(), 'late');
        Assert::true($inFlight->isEmpty());
    }

    public function aCallThatPausesAgainStaysInFlight(): void
    {
        $inFlight = new InFlight();
        $inFlight->start('d0', static function (): int {
            InFlight::pause();
            InFlight::pause();

            return 2;
        }, now: 0);

        Assert::null($inFlight->finish(0));
        Assert::same($inFlight->count(), 1);
        Assert::same($inFlight->finish(0)?->value, 2);
        Assert::same($inFlight->count(), 0);
    }

    public function pauseOutsideASimulationDoesNothing(): void
    {
        InFlight::pause();

        Assert::true(actual: true);
    }

    public function finishPicksTheCallModuloTheirNumber(): void
    {
        $inFlight = $this->three();

        Assert::same($inFlight->finish(4)?->call->key, 'b');
        Assert::same(array_map(static fn(InFlightCall $c): string => $c->key, $inFlight->calls()), ['a', 'c']);
    }

    public function theCallerGivesUpOnlyAfterTheTimeout(): void
    {
        $inFlight = $this->three();

        Assert::true($inFlight->hasAwaited());
        Assert::null($inFlight->timeOut(0, now: 9, after: 10));
        $abandoned = $inFlight->timeOut(1, now: 15, after: 10);

        Assert::same([$abandoned?->key, $abandoned?->awaited], ['b', false]);
        Assert::false($inFlight->awaits('b'));
        Assert::same($inFlight->count(), 3);
        // only the awaited ones are candidates: index 1 of [a, c] is c
        Assert::null($inFlight->timeOut(1, now: 15, after: 10));
        Assert::same($inFlight->timeOut(1, now: 22, after: 10)?->key, 'c');
        Assert::same($inFlight->timeOut(0, now: 22, after: 10)?->key, 'a');
        Assert::false($inFlight->hasAwaited());
        Assert::null($inFlight->timeOut(0, now: 99, after: 10));

        $done = $inFlight->finish(1);
        Assert::false($done?->call->awaited);
    }

    public function aCrashDropsTheCallWithoutRunningIt(): void
    {
        $inFlight = new InFlight();
        $ran = false;
        $inFlight->start('d0', static function () use (&$ran): void {
            InFlight::pause();
            $ran = true;
        }, now: 0, owner: 'w0');

        Assert::same($inFlight->crash(3)->key, 'd0');
        Assert::false($ran);
        Assert::true($inFlight->isEmpty());
    }

    public function aCrashRunsNoFinallyBlock(): void
    {
        $inFlight = new InFlight();
        $cleaned = [];

        foreach (['a', 'b'] as $key) {
            $inFlight->start($key, static function () use ($key, &$cleaned): void {
                try {
                    InFlight::pause();
                } finally {
                    $cleaned[] = $key;
                }
            }, now: 0, owner: 'w0');
        }

        $inFlight->crash(0);
        $inFlight->crashOwner('w0');
        gc_collect_cycles();

        Assert::same($cleaned, []);
    }

    public function negativeSelectorsCountFromTheEnd(): void
    {
        $inFlight = $this->three();

        Assert::same($inFlight->timeOut(-1, now: 99, after: 0)?->key, 'c');
        Assert::same($inFlight->crash(-1)->key, 'c');
        Assert::same($inFlight->finish(-2)?->call->key, 'a');
    }

    public function anOwnerCrashDropsEveryCallItRuns(): void
    {
        $inFlight = $this->three();

        $dropped = $inFlight->crashOwner('w0');

        Assert::same(array_map(static fn(InFlightCall $c): string => $c->key, $dropped), ['a', 'c']);
        Assert::same(array_map(static fn(InFlightCall $c): string => $c->key, $inFlight->calls()), ['b']);
        Assert::same($inFlight->crashOwner('w9'), []);
    }

    public function deadlinesFollowTheStartOfEveryCall(): void
    {
        Assert::same($this->three()->deadlines(60), [60, 65, 72]);
    }

    public function finishOrCrashWithNothingInFlightIsALogicError(): void
    {
        Expect::exception(\LogicException::class)->withMessage('No call is in flight');

        (new InFlight())->finish(0);
    }

    public function crashWithNothingInFlightIsALogicError(): void
    {
        Expect::exception(\LogicException::class)->withMessage('No call is in flight');

        (new InFlight())->crash(0);
    }

    /**
     * Whatever is started, finished, timed out or crashed, a call leaves the
     * table exactly once and the count matches what is left.
     *
     * @param list<array{0: int, 1: int}> $ops
     */
    #[Property(runs: 200)]
    public function everyCallLeavesExactlyOnce(array $ops): void
    {
        $inFlight = new InFlight();
        $started = 0;
        $left = 0;

        foreach ($ops as [$op, $n]) {
            if ($op === 0 || $inFlight->isEmpty()) {
                $result = $inFlight->start('k' . $n, static function () use ($n): int {
                    if ($n % 3 !== 0) {
                        InFlight::pause();
                    }

                    return $n;
                }, now: $n);
                ++$started;
                $left += $result instanceof Completion ? 1 : 0;

                continue;
            }

            match ($op) {
                1 => $left += $inFlight->finish($n) instanceof Completion ? 1 : 0,
                2 => $inFlight->timeOut($n, now: 100, after: 0),
                default => $left += \count([$inFlight->crash($n)]),
            };
        }

        Assert::same($started - $left, $inFlight->count());
        Assert::same(\count($inFlight->calls()), $inFlight->count());
    }

    /** @return array<string, ArbitraryInterface> */
    public static function everyCallLeavesExactlyOnceGenerators(): array
    {
        return ['ops' => Gen::arrayOf(Gen::tuple(Gen::intBetween(0, 3), Gen::intBetween(0, 20)), maxSize: 30)];
    }

    private function three(): InFlight
    {
        $inFlight = new InFlight();

        foreach ([['a', 0, 'w0'], ['b', 5, 'w1'], ['c', 12, 'w0']] as [$key, $at, $owner]) {
            $inFlight->start($key, static function () use ($key): string {
                InFlight::pause();

                return $key;
            }, now: $at, owner: $owner);
        }

        return $inFlight;
    }
}
