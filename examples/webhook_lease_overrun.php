<?php

declare(strict_types=1);

/**
 * Teaching example: the two defects a simulation found in
 * rasuvaeff/yii3-webhooks (https://github.com/rasuvaeff/yii3-webhooks/issues/38),
 * rebuilt on a toy.
 *
 * Workers claim a delivery for 300 seconds. A worker slower than that loses
 * its lease, and another one may claim the delivery: the documented cost. Two
 * things nobody documented happen as well. The late worker's release frees the
 * lease of the new holder, and its old copy overwrites the attempt count.
 *
 * One machine runs four times: inside the assumption that no worker is late
 * (green, which proves little), around it (the first defect), around it with
 * that defect tolerated (the second one hid behind the first), and against the
 * fixed storage, where a write needs the token of the current claim.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Sim\Lease;
use Rasuvaeff\PropertyTesting\Sim\LeaseLedger;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;

/**
 * What a claim hands to the worker: the row as it was at that moment.
 */
final readonly class Delivery
{
    public function __construct(
        public int $attempts,
        public int $token,
    ) {}
}

/**
 * One delivery row.
 */
final class DeliveryStorage
{
    public const int LEASE_SECONDS = 300;

    public int $attempts = 0;

    private ?int $claimedAt = null;

    private int $token = 0;

    public function __construct(private readonly bool $checksToken) {}

    public function claim(int $now): ?Delivery
    {
        if ($this->claimedAt !== null && $now < $this->claimedAt + self::LEASE_SECONDS) {
            return null;
        }

        $this->claimedAt = $now;

        return new Delivery(attempts: $this->attempts, token: ++$this->token);
    }

    /**
     * Records a failed attempt and gives the delivery back.
     */
    public function fail(Delivery $copy): void
    {
        if ($this->checksToken && ($this->claimedAt === null || $copy->token !== $this->token)) {
            return;
        }

        $this->attempts = $copy->attempts + 1;
        $this->claimedAt = null;
    }
}

final class WebhookMachine
{
    private readonly SimClock $clock;
    private readonly LeaseLedger $leases;
    private readonly Trace $trace;
    private readonly DeliveryStorage $storage;

    /** @var array<int, Delivery> worker => the copy it holds */
    private array $copies = [];

    private int $attemptsSeen = 0;

    public function __construct(
        bool $checksToken,
        private readonly bool $respectsLease,
        private readonly bool $toleratesPreemption,
    ) {
        $this->clock = new SimClock(startSeconds: 0);
        $this->leases = new LeaseLedger();
        $this->trace = new Trace();
        $this->storage = new DeliveryStorage($checksToken);
    }

    #[Rule]
    public function claim(int $worker): void
    {
        if (isset($this->copies[$worker])) {
            return;
        }

        $copy = $this->storage->claim($this->clock->seconds());

        if ($copy === null) {
            return;
        }

        $this->copies[$worker] = $copy;
        $this->trace->add(\sprintf('w%d claims', $worker));
        $preempted = $this->leases->grant('d0', 'w' . $worker, now: $this->clock->seconds(), ttl: DeliveryStorage::LEASE_SECONDS);

        if ($preempted instanceof Lease && !$this->toleratesPreemption) {
            throw new SimulationViolation(\sprintf('w%d claimed the delivery inside the lease of %s', $worker, $preempted->holder), $this->trace);
        }
    }

    /**
     * The receiver answers 503, however late.
     */
    #[Rule]
    public function fail(int $worker): void
    {
        if (!isset($this->copies[$worker])) {
            return;
        }

        $this->storage->fail($this->copies[$worker]);
        $this->leases->take('w' . $worker);
        unset($this->copies[$worker]);
        $this->trace->add(\sprintf('w%d fails, %d attempts recorded', $worker, $this->storage->attempts));
    }

    #[Rule]
    public function advance(int $seconds): void
    {
        $moved = $seconds;

        if ($this->respectsLease) {
            $moved = $this->clock->advanceBefore($seconds, $this->leases->deadlines());
        } else {
            $this->clock->advance($seconds);
        }

        $this->trace->add(\sprintf('+%ds', $moved));
    }

    #[Invariant]
    public function attemptsNeverDecrease(): void
    {
        if ($this->storage->attempts < $this->attemptsSeen) {
            throw new SimulationViolation(\sprintf('attempts went %d -> %d', $this->attemptsSeen, $this->storage->attempts), $this->trace);
        }

        $this->attemptsSeen = $this->storage->attempts;
    }

    public static function claimGenerators(): array
    {
        return ['worker' => Gen::intBetween(0, 2)];
    }

    public static function failGenerators(): array
    {
        return ['worker' => Gen::intBetween(0, 2)];
    }

    public static function advanceGenerators(): array
    {
        return ['seconds' => Gen::intBetween(1, 2 * DeliveryStorage::LEASE_SECONDS)];
    }
}

/**
 * In a test suite this is a #[Property] test of an adapter; here the engine is
 * called directly. Returns the shrunk counterexample, or null when all runs pass.
 */
$simulate = static function (bool $checksToken = false, bool $respectsLease = false, bool $toleratesPreemption = false): ?SimulationViolation {
    $result = (new PropertyRunner())->run(
        new PropertyDefinition(
            id: 'webhook',
            name: 'webhook',
            generators: ['sequence' => Gen::rules(WebhookMachine::class, minLength: 0, maxLength: 60)],
            parameterNames: ['sequence'],
            config: new PropertyConfig(runs: 500, seed: 1),
        ),
        new CallableTrialExecutor(static function (RuleSequence $sequence) use ($checksToken, $respectsLease, $toleratesPreemption): void {
            $sequence->run(factory: static fn(): WebhookMachine => new WebhookMachine($checksToken, $respectsLease, $toleratesPreemption));
        }),
    );

    if (!$result instanceof Falsified) {
        return null;
    }

    $failure = $result->counterExample()->failure;

    return $failure instanceof SimulationViolation ? $failure : throw $failure;
};

$inside = $simulate(respectsLease: true);
echo 'No worker is late: ', $inside?->getMessage() ?? '500 runs passed', "\n";

$preemption = $simulate();
echo 'A worker is late:  ', $preemption?->getMessage() ?? '500 runs passed', "\n";

$rollback = $simulate(toleratesPreemption: true);
echo 'Preemption aside:  ', $rollback?->getMessage() ?? '500 runs passed', "\n";

$fixed = $simulate(checksToken: true);
echo 'Token checked:     ', $fixed?->getMessage() ?? '500 runs passed', "\n";

exit($inside === null && $preemption !== null && $rollback !== null && $fixed === null ? 0 : 1);
