<?php

declare(strict_types=1);

/**
 * Teaching example: the defect a simulation found in rasuvaeff/yii3-outbox
 * (https://github.com/rasuvaeff/yii3-outbox/issues/49), rebuilt on a toy.
 *
 * A worker claims a message, tries to publish it and records the outcome. The
 * publish fails, which is ordinary: the message should go back to the queue.
 * But the write that puts it back fails once too, and the message stays
 * "processing" for good, although the storage is healthy again a moment later.
 *
 * The defect hid well: the worker already gave the write a second try after a
 * successful publish. Only the path of a failed publish had none. The same
 * machine runs against both workers; the fixed one retries on both paths.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Sim\Drain;
use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;

final class Outbox
{
    /** @var array<string, string> message => pending, processing or published */
    public array $status = [];

    public function __construct(private readonly Faults $faults) {}

    public function claim(): ?string
    {
        $id = array_search('pending', $this->status, strict: true);

        if ($id === false) {
            return null;
        }

        $this->status[$id] = 'processing';

        return $id;
    }

    public function record(string $id, string $status): void
    {
        $this->faults->around('record', function () use ($id, $status): void {
            $this->status[$id] = $status;
        });
    }
}

final readonly class Worker
{
    /**
     * @param Closure(string): void $publish
     */
    public function __construct(
        private Outbox $outbox,
        private Closure $publish,
        private bool $retriesEveryRecord,
    ) {}

    public function process(): void
    {
        $id = $this->outbox->claim();

        if ($id === null) {
            return;
        }

        try {
            ($this->publish)($id);
            $outcome = 'published';
        } catch (RuntimeException) {
            $outcome = 'pending';
        }

        try {
            $this->outbox->record($id, $outcome);
        } catch (RuntimeException $e) {
            if ($outcome === 'published' || $this->retriesEveryRecord) {
                $this->outbox->record($id, $outcome);
            }

            throw $e;
        }
    }
}

final class OutboxMachine
{
    private readonly Faults $faults;
    private readonly Trace $trace;
    private readonly EffectLedger $delivered;
    private readonly Outbox $outbox;
    private readonly Worker $worker;

    public function __construct(bool $retriesEveryRecord)
    {
        $this->faults = new Faults();
        $this->trace = new Trace();
        $this->delivered = new EffectLedger();
        $this->outbox = new Outbox($this->faults);
        $this->worker = new Worker(
            outbox: $this->outbox,
            publish: fn(string $id) => $this->faults->around('publish', fn() => $this->delivered->record($id)),
            retriesEveryRecord: $retriesEveryRecord,
        );
    }

    #[Rule]
    public function add(): void
    {
        $id = 'm' . \count($this->outbox->status);
        $this->outbox->status[$id] = 'pending';
        $this->trace->add('add ' . $id);
    }

    #[Rule]
    public function work(): void
    {
        try {
            $this->worker->process();
            $this->trace->add('worker ok');
        } catch (RuntimeException $e) {
            $this->trace->add('worker threw: ' . $e->getMessage());
        }
    }

    #[Rule]
    public function publishFails(): void
    {
        $this->faults->arm('publish');
        $this->trace->add('next publish fails');
    }

    #[Rule]
    public function recordFails(): void
    {
        $this->faults->arm('record');
        $this->trace->add('next record fails');
    }

    /**
     * Between steps no worker is running, so nothing may be "processing".
     */
    #[Invariant]
    public function nothingIsLeftProcessing(): void
    {
        $stuck = array_search('processing', $this->outbox->status, strict: true);

        if ($stuck !== false) {
            throw new SimulationViolation($stuck . ' is stuck in processing', $this->trace);
        }
    }

    /**
     * The faults stop: every message must reach its consumer. The number of
     * rounds follows the queue, so a long queue is not taken for a stuck one.
     */
    public function drain(): void
    {
        $this->faults->disarm();
        (new Drain(maxRounds: \count($this->outbox->status) + 1))->run(
            settled: fn(): bool => $this->delivered->missing(array_keys($this->outbox->status)) === [],
            step: $this->work(...),
            trace: $this->trace,
        );
    }
}

/**
 * In a test suite this is a #[Property] test of an adapter; here the engine is
 * called directly. Returns the shrunk counterexample, or null when all runs pass.
 */
$simulate = static function (bool $retriesEveryRecord): ?SimulationViolation {
    $result = (new PropertyRunner())->run(
        new PropertyDefinition(
            id: 'outbox',
            name: 'outbox',
            generators: ['sequence' => Gen::rules(OutboxMachine::class, minLength: 0, maxLength: 40)],
            parameterNames: ['sequence'],
            config: new PropertyConfig(runs: 300, seed: 1),
        ),
        new CallableTrialExecutor(static function (RuleSequence $sequence) use ($retriesEveryRecord): void {
            $machine = null;
            $sequence->run(factory: static function () use (&$machine, $retriesEveryRecord): OutboxMachine {
                return $machine = new OutboxMachine($retriesEveryRecord);
            });
            $machine->drain();
        }),
    );

    if (!$result instanceof Falsified) {
        return null;
    }

    $failure = $result->counterExample()->failure;

    return $failure instanceof SimulationViolation ? $failure : throw $failure;
};

$defect = $simulate(false);
echo 'Second try after a publish:  ', $defect?->getMessage() ?? '300 runs passed', "\n";

$fixed = $simulate(true);
echo 'Second try on both paths:    ', $fixed?->getMessage() ?? '300 runs passed', "\n";

exit($defect !== null && $fixed === null ? 0 : 1);
