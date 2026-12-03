<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(Trace::class)]
#[Covers(SimulationViolation::class)]
final class TraceTest
{
    public function keepsStepsInOrder(): void
    {
        $trace = new Trace();
        $trace->add('w0 claims [d0]');
        $trace->add('+300s');

        Assert::same($trace->steps(), ['w0 claims [d0]', '+300s']);
        Assert::same(\count($trace), 2);
        Assert::same((string) $trace, 'w0 claims [d0] | +300s');
    }

    public function anEmptyTraceRendersAsNothing(): void
    {
        Assert::same((string) new Trace(), '');
        Assert::same(\count(new Trace()), 0);
    }

    public function aViolationCarriesTheTrace(): void
    {
        $trace = new Trace();
        $trace->add('enqueue d0');
        $trace->add('w0 crashes');

        $violation = new SimulationViolation('d0 is stuck', $trace);

        Assert::same($violation->getMessage(), 'd0 is stuck; trace: enqueue d0 | w0 crashes');
        Assert::same($violation->steps, ['enqueue d0', 'w0 crashes']);
    }

    public function aViolationWithoutStepsKeepsItsMessage(): void
    {
        Assert::same((new SimulationViolation('broken'))->getMessage(), 'broken');
        Assert::same((new SimulationViolation('broken'))->steps, []);
        Assert::same((new SimulationViolation('broken', new Trace()))->getMessage(), 'broken');
    }
}
