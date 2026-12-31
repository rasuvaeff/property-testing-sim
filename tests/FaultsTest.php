<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\Sim\ErrorReply;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\InjectedFault;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Faults::class)]
#[Covers(InjectedFault::class)]
#[Covers(ErrorReply::class)]
final class FaultsTest
{
    public function anUnarmedCallPassesThrough(): void
    {
        $faults = new Faults();

        Assert::same($faults->around('save', static fn(): int => 42), 42);
        Assert::same($faults->fired(), []);
        Assert::false($faults->isArmed('save'));
    }

    public function anArmedCallFailsWithoutRunning(): void
    {
        $faults = new Faults();
        $faults->arm('save');
        Assert::true($faults->isArmed('save'));
        $ran = false;

        try {
            $faults->around('save', static function () use (&$ran): void {
                $ran = true;
            });
            Assert::fail('expected an InjectedFault');
        } catch (InjectedFault $e) {
            Assert::same($e->operation, 'save');
            Assert::same($e->mode, FaultMode::Fail);
            Assert::same($e->getMessage(), 'Injected save failure (fail)');
        }

        Assert::false($ran);
        Assert::same($faults->fired(), ['save']);
        Assert::false($faults->isArmed('save'));
    }

    public function anErrorReplyIsReturnedInsteadOfThrown(): void
    {
        $faults = new Faults();
        $faults->arm('store', throw: static fn(string $operation, FaultMode $mode): ErrorReply => new ErrorReply("{$operation} {$mode->value}"));
        $ran = 0;
        $call = static function () use (&$ran): string {
            ++$ran;

            return 'ok';
        };

        Assert::same($faults->around('store', $call), 'store fail');
        Assert::same($ran, 0);
        Assert::same($faults->fired(), ['store']);
        Assert::same($faults->around('store', $call), 'ok');
    }

    public function anErrorReplyAfterTheWriteHidesTheResult(): void
    {
        $faults = new Faults();
        $faults->armCall(0, FaultMode::FailAfterWrite, static fn(): ErrorReply => new ErrorReply(value: false));
        $lost = null;

        $reply = $faults->around('store', static fn(): int => 42, static function (int $result) use (&$lost): void {
            $lost = $result;
        });

        Assert::false($reply);
        Assert::same($lost, 42);
        Assert::same($faults->firedAt(), [0]);
    }

    public function aFaultIsOneShot(): void
    {
        $faults = new Faults();
        $faults->arm('save');

        try {
            $faults->around('save', static fn(): null => null);
        } catch (InjectedFault) {
        }

        Assert::same($faults->around('save', static fn(): string => 'ok'), 'ok');
    }

    public function aFaultOnlyHitsItsOwnOperation(): void
    {
        $faults = new Faults();
        $faults->arm('save');

        Assert::same($faults->around('claim', static fn(): string => 'claimed'), 'claimed');
        Assert::true($faults->isArmed('save'));
    }

    public function failAfterWriteRunsTheCallAndReportsTheLostReply(): void
    {
        $faults = new Faults();
        $faults->arm('claim', FaultMode::FailAfterWrite);
        $written = false;
        $lost = null;

        try {
            $faults->around(
                'claim',
                static function () use (&$written): array {
                    $written = true;

                    return ['m1', 'm2'];
                },
                static function (array $result) use (&$lost): void {
                    $lost = $result;
                },
            );
            Assert::fail('expected an InjectedFault');
        } catch (InjectedFault $e) {
            Assert::same($e->mode, FaultMode::FailAfterWrite);
            Assert::same($e->getMessage(), 'Injected claim failure (fail after write)');
        }

        Assert::true($written);
        Assert::same($lost, ['m1', 'm2']);
    }

    public function aThrowingWriteSpendsTheFaultWithoutFiringIt(): void
    {
        $faults = new Faults();
        $faults->arm('save', FaultMode::FailAfterWrite);
        $write = new \RuntimeException('deadlock');
        $listened = false;

        try {
            $faults->around(
                'save',
                static fn(): never => throw $write,
                static function () use (&$listened): void {
                    $listened = true;
                },
            );
            Assert::fail('expected the write exception');
        } catch (\RuntimeException $e) {
            Assert::same($e, $write);
        }

        Assert::false($listened);
        Assert::false($faults->isArmed('save'));
        Assert::same($faults->fired(), []);
        Assert::same($faults->around('save', static fn(): int => 1), 1);
    }

    public function aThrowingListenerStillCountsTheFaultAsFired(): void
    {
        $faults = new Faults();
        $faults->arm('claim', FaultMode::FailAfterWrite);
        $listener = new \LogicException('listener');

        try {
            $faults->around(
                'claim',
                static fn(): int => 1,
                static fn(int $result): never => throw $listener,
            );
            Assert::fail('expected the listener exception');
        } catch (\LogicException $e) {
            Assert::same($e, $listener);
        }

        Assert::false($faults->isArmed('claim'));
        Assert::same($faults->fired(), ['claim']);
    }

    public function failAfterWriteWithoutAListenerStillThrows(): void
    {
        $faults = new Faults();
        $faults->arm('save', FaultMode::FailAfterWrite);
        $written = false;

        try {
            $faults->around('save', static function () use (&$written): void {
                $written = true;
            });
            Assert::fail('expected an InjectedFault');
        } catch (InjectedFault) {
        }

        Assert::true($written);
    }

    public function aFactoryChoosesTheException(): void
    {
        $faults = new Faults();
        $faults->arm(
            'save',
            throw: static fn(string $operation, FaultMode $mode): \Throwable => new \LogicException($operation . '/' . $mode->value),
        );

        Expect::exception(\LogicException::class)->withMessage('save/fail');

        $faults->around('save', static fn(): null => null);
    }

    public function rearmingReplacesTheEarlierFault(): void
    {
        $faults = new Faults();
        $faults->arm('save');
        $faults->arm('save', FaultMode::FailAfterWrite);
        $ran = false;

        try {
            $faults->around('save', static function () use (&$ran): void {
                $ran = true;
            });
        } catch (InjectedFault) {
        }

        Assert::true($ran);
        Assert::same($faults->fired(), ['save']);
    }

    public function disarmClearsEveryFault(): void
    {
        $faults = new Faults();
        $faults->arm('save');
        $faults->arm('claim');
        $faults->disarm();

        Assert::false($faults->isArmed('save'));
        Assert::false($faults->isArmed('claim'));
        Assert::same($faults->around('save', static fn(): int => 1), 1);
    }

    public function aCallIsArmedByItsPosition(): void
    {
        $faults = new Faults();
        $faults->armCall(1, FaultMode::FailAfterWrite);
        $done = [];

        foreach (['load', 'save', 'load'] as $operation) {
            try {
                $faults->around($operation, static function () use (&$done, $operation): void {
                    $done[] = $operation;
                });
            } catch (InjectedFault $e) {
                $done[] = $e->getMessage();
            }
        }

        Assert::same($done, ['load', 'save', 'Injected save failure (fail after write)', 'load']);
        Assert::same($faults->calls(), ['load', 'save', 'load']);
        Assert::same($faults->fired(), ['save']);
        Assert::same($faults->firedAt(), [1]);
    }

    public function aFaultByPositionGoesBeforeTheOneOfTheOperation(): void
    {
        $faults = new Faults();
        $faults->arm('save');
        $faults->armCall(0, throw: static fn(): \Throwable => new \LogicException('by position'));

        try {
            $faults->around('save', static fn(): null => null);
            Assert::fail('expected the fault by position');
        } catch (\LogicException $e) {
            Assert::same($e->getMessage(), 'by position');
        }

        Assert::true($faults->isArmed('save'));
        Assert::same($faults->firedAt(), [0]);
    }

    public function disarmClearsAFaultByPosition(): void
    {
        $faults = new Faults();
        $faults->armCall(0);
        $faults->disarm();

        Assert::same($faults->around('save', static fn(): int => 1), 1);
        Assert::same($faults->firedAt(), []);
    }

    public function refusesANegativePosition(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Position must not be negative, got -1');

        (new Faults())->armCall(-1);
    }

    public function refusesAnEmptyOperation(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Operation must not be empty');

        (new Faults())->arm('');
    }

    /**
     * However calls and arms interleave, each arm makes exactly one later
     * call of its operation fail, and the fired log lists exactly those.
     *
     * @param list<array{0: bool, 1: string}> $script true = arm, false = call
     */
    #[Property(runs: 300)]
    public function everyArmFailsExactlyOneCall(array $script): void
    {
        $faults = new Faults();
        $expected = [];
        $armed = ['a' => false, 'b' => false];

        foreach ($script as [$arm, $operation]) {
            if ($arm) {
                $faults->arm($operation);
                $armed[$operation] = true;

                continue;
            }

            try {
                $faults->around($operation, static fn(): null => null);
                Assert::false($armed[$operation]);
            } catch (InjectedFault) {
                Assert::true($armed[$operation]);
                $armed[$operation] = false;
                $expected[] = $operation;
            }
        }

        Assert::same($faults->fired(), $expected);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function everyArmFailsExactlyOneCallGenerators(): array
    {
        return ['script' => Gen::arrayOf(Gen::tuple(Gen::bool(), Gen::elements(['a', 'b'])), maxSize: 30)];
    }
}
