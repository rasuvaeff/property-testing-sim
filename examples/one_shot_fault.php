<?php

declare(strict_types=1);

/**
 * Example: a one-shot storage fault strands a job.
 *
 * A toy worker takes a job, runs it and records the outcome. When recording
 * the outcome fails once, the worker gives up on the job — and nothing ever
 * looks at it again. In a property test the fault and the steps come from
 * rules; here they are scripted so the run is easy to follow.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\InjectedFault;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;

final class JobStore
{
    /** @var array<string, string> job => status */
    public array $status = [];

    public function __construct(private readonly Faults $faults) {}

    public function take(string $job): void
    {
        $this->faults->around('take', function () use ($job): void {
            $this->status[$job] = 'running';
        });
    }

    public function finish(string $job): void
    {
        $this->faults->around('finish', function () use ($job): void {
            $this->status[$job] = 'done';
        });
    }
}

$faults = new Faults();
$store = new JobStore($faults);
$trace = new Trace();

$store->status = ['j1' => 'queued', 'j2' => 'queued'];
$faults->arm('finish');
$trace->add('finish fails once');

foreach (['j1', 'j2'] as $job) {
    try {
        $store->take($job);
        $store->finish($job);
        $trace->add($job . ' done');
    } catch (InjectedFault $e) {
        $trace->add($job . ': ' . $e->getMessage());
    }
}

echo 'Faults fired: ' . implode(', ', $faults->fired()) . "\n";

try {
    foreach ($store->status as $job => $status) {
        if ($status === 'running') {
            throw new SimulationViolation($job . ' stays running after a one-shot fault', $trace);
        }
    }

    echo "No job left running\n";
} catch (SimulationViolation $violation) {
    echo 'Violation: ' . $violation->getMessage() . "\n";
}
