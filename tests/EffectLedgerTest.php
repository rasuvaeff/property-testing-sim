<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(EffectLedger::class)]
final class EffectLedgerTest
{
    public function countsEffectsPerId(): void
    {
        $ledger = new EffectLedger();
        $ledger->record('m1');
        $ledger->record('m1');
        $ledger->record('m2');

        Assert::same($ledger->count('m1'), 2);
        Assert::same($ledger->count('m2'), 1);
        Assert::same($ledger->count('m3'), 0);
        Assert::same($ledger->all(), ['m1' => 2, 'm2' => 1]);
    }

    public function reportsDuplicatesAndMissingIds(): void
    {
        $ledger = new EffectLedger();
        $ledger->record('m1');
        $ledger->record('m1');
        $ledger->record('m2');

        Assert::same($ledger->duplicates(), ['m1']);
        Assert::same($ledger->missing(['m1', 'm2', 'm3', 'm4']), ['m3', 'm4']);
    }

    public function anEmptyLedgerHasNoDuplicatesAndMissesEverything(): void
    {
        $ledger = new EffectLedger();

        Assert::same($ledger->duplicates(), []);
        Assert::same($ledger->missing(['m1']), ['m1']);
        Assert::same($ledger->all(), []);
    }
}
