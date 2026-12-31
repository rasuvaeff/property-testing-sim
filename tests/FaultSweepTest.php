<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\Sim\ErrorReply;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\FaultSweepReport;
use Rasuvaeff\PropertyTesting\Sim\PlannedFault;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(FaultSweep::class)]
#[Covers(FaultSweepReport::class)]
#[Covers(PlannedFault::class)]
#[Covers(Faults::class)]
#[Covers(SimulationViolation::class)]
final class FaultSweepTest
{
    public function failsEveryCallBeforeAndAfterItsEffect(): void
    {
        $runs = [];

        $report = (new FaultSweep())->run(static function (Faults $faults) use (&$runs): void {
            $done = [];

            foreach (['load', 'save', 'load'] as $operation) {
                try {
                    $faults->around($operation, static function () use (&$done, $operation): void {
                        $done[] = $operation;
                    });
                } catch (\RuntimeException) {
                    $done[] = '!';
                }
            }

            $runs[] = implode(' ', $done);
        });

        Assert::same($runs, [
            'load save load',
            '! save load', 'load ! save load',
            'load ! load', 'load save ! load',
            'load save !', 'load save load !',
        ]);
        Assert::same($report->cases, 6);
        Assert::same($report->operations, ['load', 'save']);
    }

    /**
     * Code that expects an exception takes a returned error for an answer.
     */
    public function aReturnedErrorBreaksCodeThatOnlyCatches(): void
    {
        $sweep = new FaultSweep(failures: [
            'thrown' => static fn(): \RuntimeException => new \RuntimeException('down'),
            'returned' => static fn(): ErrorReply => new ErrorReply(value: false),
        ]);

        try {
            $sweep->run(static function (Faults $faults): void {
                $stored = false;

                try {
                    $faults->around('store', static function () use (&$stored): bool {
                        return $stored = true;
                    });
                } catch (\RuntimeException) {
                    return;
                }

                if (!$stored) {
                    throw new SimulationViolation('reported as stored');
                }
            });
            Assert::fail('expected a violation');
        } catch (SimulationViolation $violation) {
            Assert::same($violation->getMessage(), "1 of 4 fault cases broke the scenario\n- reported as stored [1, first: store #0 (fail, returned)]");
        }
    }

    public function depthTwoAlsoFailsEveryLaterCall(): void
    {
        $plans = [];

        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults) use (&$plans): void {
            foreach (['a', 'b', 'c'] as $operation) {
                self::tolerate($faults, $operation);
            }

            $plans[] = implode('', $faults->fired());
        });

        Assert::same(array_count_values($plans), ['' => 1, 'a' => 2, 'b' => 2, 'c' => 2, 'ab' => 4, 'ac' => 4, 'bc' => 4]);
        Assert::same($report->cases, 18);
    }

    /** A call made only because of the first fault — a retry, an error handler — is swept as well. */
    public function depthTwoReachesCallsTheFirstFaultCaused(): void
    {
        $scenario = static function (Faults $faults): void {
            try {
                $faults->around('observer', static fn(): null => null);
            } catch (\RuntimeException) {
                $faults->around('error handler', static fn(): null => null);
            }
        };

        Assert::same((new FaultSweep())->run($scenario)->operations, ['observer']);

        try {
            (new FaultSweep(depth: 2))->run($scenario);
            Assert::fail('expected a violation');
        } catch (SimulationViolation $violation) {
            Assert::same($violation->getMessage(), <<<'TEXT'
                4 of 6 fault cases broke the scenario
                - the injected error handler failure was not caught [4, first: observer #0 (fail) + error handler #1 (fail)]
                TEXT);
        }
    }

    /** `rasuvaeff/idempotency` 1.0.0: a failing cleanup replaced the answer of the handler. */
    public function findsACleanupThatReplacesTheAnswer(): void
    {
        $scenario = static fn(bool $quiet): \Closure => static function (Faults $faults) use ($quiet): void {
            $handled = false;

            try {
                $faults->around('claim', static fn(): null => null);
                $handled = true;

                try {
                    $faults->around('release', static fn(): null => null);
                } catch (\RuntimeException $e) {
                    if (!$quiet) {
                        throw $e;
                    }
                }
            } catch (\RuntimeException) {
                if ($handled) {
                    throw new SimulationViolation('the answer is lost');
                }
            }
        };

        Assert::same((new FaultSweep())->run($scenario(true))->cases, 4);

        try {
            (new FaultSweep())->run($scenario(false));
            Assert::fail('expected a violation');
        } catch (SimulationViolation $violation) {
            Assert::same($violation->getMessage(), "2 of 4 fault cases broke the scenario\n- the answer is lost [2, first: release #1 (fail)]");
            Assert::same($violation->getPrevious()?->getMessage(), 'the answer is lost');
        }
    }

    /** `rasuvaeff/yii3-settings` 1.2.3: only one kind of cache exception was tolerated. */
    public function failsWithEveryGivenException(): void
    {
        $sweep = new FaultSweep(failures: [
            'bad key' => static fn(): \Throwable => new \InvalidArgumentException('bad key'),
            'outage' => static fn(string $operation, FaultMode $mode): \Throwable => new \RuntimeException($operation . ' is down'),
        ]);

        try {
            $sweep->run(static function (Faults $faults): void {
                try {
                    $faults->around('get', static fn(): null => null);
                } catch (\InvalidArgumentException) {
                }
            });
            Assert::fail('expected a violation');
        } catch (SimulationViolation $violation) {
            Assert::same($violation->getMessage(), "2 of 4 fault cases broke the scenario\n- RuntimeException: get is down [2, first: get #0 (fail, outage)]");
        }
    }

    public function aFailedAssertionIsAViolationOfTheSweep(): void
    {
        Expect::exception(SimulationViolation::class);

        (new FaultSweep())->run(static function (Faults $faults): void {
            self::tolerate($faults, 'save');
            Assert::same($faults->fired(), []);
        });
    }

    /** The write threw by itself, so there was no reply to lose. */
    public function aCallThatThrowsByItselfIsNotACaseOfALostReply(): void
    {
        $report = (new FaultSweep(depth: 2))->run(static function (Faults $faults): void {
            try {
                $faults->around('save', static fn(): never => throw new \LogicException('duplicate'));
            } catch (\LogicException|\RuntimeException) {
            }
        });

        Assert::same($report->cases, 1);
    }

    public function whatFailsWithoutFaultsIsThrownAsIs(): void
    {
        $wrong = new \DomainException('wrong check');

        try {
            (new FaultSweep())->run(static fn(Faults $faults): never => throw $wrong);
            Assert::fail('expected the exception of the scenario');
        } catch (\DomainException $e) {
            Assert::same($e, $wrong);
        }
    }

    public function refusesAScenarioWithoutCalls(): void
    {
        Expect::exception(\LogicException::class)->withMessage('The scenario made no call through Faults::around()');

        (new FaultSweep())->run(static function (Faults $faults): void {});
    }

    public function refusesAScenarioThatDoesNotRepeatItself(): void
    {
        $run = 0;

        Expect::exception(\LogicException::class)
            ->withMessage('The scenario did not repeat its calls up to b #1 (fail): it must be deterministic');

        (new FaultSweep())->run(static function (Faults $faults) use (&$run): void {
            self::tolerate($faults, 'a');
            self::tolerate($faults, ++$run > 3 ? 'c' : 'b');
        });
    }

    /** Swapped calls before the failing one are caught even if that one is the same. */
    public function refusesOtherCallsBeforeTheFailingOne(): void
    {
        $run = 0;

        Expect::exception(\LogicException::class)
            ->withMessage('The scenario did not repeat its calls up to b #1 (fail): it must be deterministic');

        (new FaultSweep())->run(static function (Faults $faults) use (&$run): void {
            self::tolerate($faults, ++$run > 3 ? 'c' : 'a');
            self::tolerate($faults, 'b');
        });
    }

    public function refusesADepthBelowOne(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Depth must be positive, got 0');

        new FaultSweep(depth: 0);
    }

    private static function tolerate(Faults $faults, string $operation): void
    {
        try {
            $faults->around($operation, static fn(): null => null);
        } catch (\RuntimeException) {
        }
    }
}
