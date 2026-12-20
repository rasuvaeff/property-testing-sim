# rasuvaeff/property-testing-sim

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/property-testing-sim/v)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/property-testing-sim/downloads)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![Build](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/property-testing-sim/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/property-testing-sim/php)](https://packagist.org/packages/rasuvaeff/property-testing-sim)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[Русская версия](README.ru.md)

Helpers for deterministic simulation in property tests: virtual time, one-shot fault injection, calls held in flight, a retrying client, a lease ledger for workers holding work in flight, an effect ledger, and a trace that makes a shrunk counterexample read as a story.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.

## Why

A model-based property test (`Gen::rules()` in [rasuvaeff/property-testing-core](https://github.com/rasuvaeff/property-testing-core)) drives a system through random sequences of steps. A *simulation* adds the things a production incident is made of — a write that fails once, a worker that is slow past its lease, a worker that dies holding work — and checks the guarantees after every step. Everything is driven by the seed, so a failing run replays and shrinks like any other property.

The approach comes from TigerBeetle's VOPR, scaled down to what a PHP test suite can do: one process, steps interleaved at the boundaries the test chooses. This package holds the parts every such simulation needs; the machine, its rules and the decorators around your interfaces stay in your test suite.

Two pilots found real defects with it:

| Package | Finding | Shrunk to |
|---|---|---|
| `rasuvaeff/yii3-outbox` | A one-shot failure of the write that records a message's outcome leaves it `Processing` for good | 4 steps |
| `rasuvaeff/yii3-webhooks` | Under a lease overrun, a stale worker frees another worker's fresh lease, and a stale copy rolls the attempt count back | 8–9 steps |

## Requirements

- PHP 8.3+
- `psr/clock` ^1.0
- For the property tests themselves: `rasuvaeff/property-testing-core` (directly or through `rasuvaeff/property-testing-testo` / `-phpunit`)

## Installation

```bash
composer require --dev rasuvaeff/property-testing-sim
```

## Usage

A simulation is a rule machine. The helpers below are its parts.

```php
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;

final class OutboxMachine
{
    private SimClock $clock;
    private Faults $faults;
    private Trace $trace;
    private FaultyStorage $storage;   // your decorator, see "Faults"
    private Processor $worker;        // the code under test

    public function __construct()
    {
        $this->clock = new SimClock();
        $this->faults = new Faults();
        $this->trace = new Trace();
        $this->storage = new FaultyStorage(new InMemoryStorage(), $this->faults);
        $this->worker = new Processor($this->storage, new Publisher(), $this->clock);
    }

    #[Rule]
    public function work(): void
    {
        try {
            $this->worker->process();
            $this->trace->add('worker ok');
        } catch (\Throwable $e) {
            $this->trace->add('worker threw: ' . $e->getMessage());
        }
    }

    #[Rule]
    public function saveFails(): void
    {
        $this->faults->arm('save');
    }

    #[Rule]
    public function saveReplyLost(): void
    {
        $this->faults->arm('save', FaultMode::FailAfterWrite);
    }

    #[Invariant]
    public function nothingIsLeftProcessing(): void
    {
        foreach ($this->storage->processing() as $message) {
            throw new SimulationViolation($message->id . ' stays Processing', $this->trace);
        }
    }
}

// In the test:
#[Property(runs: 300)]
public function theOutboxSurvivesOneShotFaults(RuleSequence $sequence): void
{
    $sequence->run(factory: static fn(): OutboxMachine => new OutboxMachine());
}

public static function theOutboxSurvivesOneShotFaultsGenerators(): array
{
    return ['sequence' => Gen::rules(OutboxMachine::class, maxLength: 40)];
}
```

Give every fault kind its own rule. A rule with a parameter is a single variant for `Gen::swarm()`, and one-line rules shrink to readable counterexamples.

### SimClock

A PSR-20 clock that moves only when a rule moves it. Hand the same instance to every component.

```php
$clock = new SimClock(startSeconds: 0);
$clock->advance(60);
$clock->now();                                    // DateTimeImmutable at 60s
$moved = $clock->advanceBefore(500, [300, 900]);  // 239: stops one second short of 300
```

`advanceBefore()` keeps a run inside an assumption — "a lease outlives the slowest attempt" — instead of around it: pass the expiry of every lease in flight (`LeaseLedger::deadlines()`).

### Faults

One-shot fault injection. Your decorator routes each call through `around()`; a rule arms the next call of an operation.

```php
final class FaultyStorage implements StorageInterface
{
    public function __construct(private StorageInterface $inner, private Faults $faults) {}

    public function save(Message $message): void
    {
        $this->faults->around('save', fn() => $this->inner->save($message));
    }

    public function claim(int $limit): array
    {
        return $this->faults->around(
            'claim',
            fn(): array => $this->inner->claim($limit),
            onLostReply: function (array $claimed): void { /* rows the caller will never see */ },
        );
    }
}

$faults->arm('save');                                   // the next save() throws before writing
$faults->arm('save', FaultMode::FailAfterWrite);        // the next save() writes, then throws
$faults->arm('save', throw: fn(string $op, FaultMode $m) => new DeadlockException());
$faults->fired();                                       // ['save', ...] in order
$faults->disarm();                                      // for the fault-free drain
```

A fault fires once and is gone: later calls succeed, like a deadlock or a serialization failure that a retry gets past. Without a factory the exception is an `InjectedFault` (`->operation`, `->mode`).

### LeaseLedger

The workers' side of a lease protocol: what each one believes it holds, oldest first. Keep it next to the real storage and compare.

```php
$leases = new LeaseLedger();
$preempted = $leases->grant('d0', 'w1', now: $clock->seconds(), ttl: 300);
if ($preempted !== null) {
    // the storage handed d0 to w1 while $preempted->holder still held a valid lease
}

$lease = $leases->take('w0');     // w0 finishes its oldest delivery
$lease?->isValidAt($clock->seconds()) === false;   // ...after its lease ran out: an overrun
$leases->forget('w0');            // w0 crashed
$leases->deadlines();             // for SimClock::advanceBefore()
```

### EffectLedger

Counts an external effect per id — a POST the receiver accepted, a message a consumer got — so guarantees are checked against what happened, not against what the storage says.

```php
$received = new EffectLedger();
$received->record('d0');
$received->count('d0');            // 1
$received->duplicates();           // ids that took effect more than once
$received->missing(['d0', 'd1']);  // ['d1']
```

### InFlight and RetryingClient

Work that stays in flight between steps — a request a worker is still handling, a webhook whose processing has not returned — runs in a Fiber. The code under test marks where it may be caught with `InFlight::pause()` (a no-op outside a simulation), and rules decide what happens next.

```php
// inside your fake handler or mapper:
InFlight::pause();

// in the machine: $this->inFlight = new InFlight(); $this->provider = new RetryingClient($this->trace);

private function answer(?Completion $done): void {
    if ($done === null) {
        return;                                          // still in flight (it paused again)
    }
    $status = $done->failed() ? 503 : 204;
    $this->provider->receive($done, final: $status === 204, answer: (string) $status); // a reply nobody waits for does not count
}

#[Rule] public function deliver(): void {
    if ($this->provider->wants('evt_1', $this->inFlight)) { // no final answer, not already waiting
        // a Completion when the call never paused, null when it is now in flight
        $this->answer($this->inFlight->start('evt_1', fn() => $this->processor->process($this->input), now: $this->clock->seconds(), label: '#1 evt_1', owner: 'w0'));
    }
}
#[Rule] #[Precondition('hasInFlight')] public function finish(int $n): void { $this->answer($this->inFlight->finish($n)); }
#[Rule] public function timeOut(int $n): void { $this->inFlight->timeOut($n, now: $this->clock->seconds(), after: 10); } // the worker keeps running
#[Rule] #[Precondition('hasInFlight')] public function crash(int $n): void { $this->inFlight->crash($n); } // never finishes, runs no `finally`
// $inFlight->crashOwner('w0') drops everything one worker was running
// $clock->advanceBefore($seconds, $inFlight->deadlines(60)) keeps every call shorter than a lease
// $this->provider->unanswered(['evt_1', 'evt_2']) for Drain
```

`RetryingClient::receive()` throws a `SimulationViolation` when a second final answer for one key differs from the first: the client would have acted on both. The payments and idempotency pilots found their bugs with exactly this pair: a provider that stops on its first 2xx, a client that resends a payment under one key.

### Trace and SimulationViolation

```php
$trace = new Trace();
$trace->add('w0 claims [d0]');
$trace->add('+300s');
throw new SimulationViolation('d0 delivered twice', $trace);
// "d0 delivered twice; trace: w0 claims [d0] | +300s"; ->steps holds the list
```

### Drain

Liveness cannot be checked after an arbitrary prefix of steps; it can once faults stop and time passes every backoff.

```php
$faults->disarm();
(new Drain(maxRounds: 12))->run(
    settled: fn(): bool => $storage->pending() === [],
    step: function (int $round) use ($clock, $worker): void {
        $clock->advance(61);
        $worker->process();
    },
    trace: $trace,
);   // throws SimulationViolation if it never settles
```

### Public API

| Class | Description |
|---|---|
| `SimClock` | PSR-20 virtual clock: `now()`, `seconds()`, `advance()`, `advanceBefore()` |
| `Faults` | One-shot fault injection: `arm()`, `around()`, `isArmed()`, `fired()`, `disarm()` |
| `FaultMode` | `Fail` (throw before the call) or `FailAfterWrite` (run it, then throw; a throwing call is propagated as is and not counted in `fired()`) |
| `InjectedFault` | The default exception of an armed fault: `operation`, `mode` |
| `LeaseLedger` | Leases each worker believes it holds: `grant()` (returns the earliest preempted lease), `take()`, `forget()`, `heldBy()`, `deadlines()`, `isEmpty()` |
| `Lease` | `key`, `holder`, `grantedAt`, `expiresAt`, `isValidAt()` |
| `EffectLedger` | Per-id effect counter: `record()`, `count()`, `duplicates()`, `missing()`, `all()` |
| `InFlight` | Calls held in flight in a Fiber: `pause()`, `start()`, `finish()`, `timeOut()`, `crash()`, `crashOwner()`, `awaits()`, `hasAwaited()`, `calls()`, `deadlines()`, `count()`, `isEmpty()` |
| `InFlightCall` | `key`, `label`, `owner`, `startedAt`, `awaited` |
| `Completion` | How a call ended: `call`, `value`, `error`, `failed()` |
| `RetryingClient` | Resends under one key until a final answer: `wants()`, `receive()`, `isAnswered()`, `answers()`, `unanswered()` |
| `Trace` | Ordered steps; `Countable`, `Stringable` |
| `SimulationViolation` | An invariant broke; the message carries the trace, `steps` the list |
| `Drain` | `run(settled, step, trace)` until the system settles, or a liveness violation |

## Rules for a sound simulation

- **Determinism.** Every choice comes from the seed: rule order, rule parameters, `Gen::draw()`. No `random_int()`, no wall clock, no `new DateTimeImmutable()` without an argument. Pass modes ("respect the lease", "tolerate a known finding") through the machine's constructor in the `RuleSequence::run()` factory — never as static flags.
- **Decide what counts as a finding before the first run.** Behaviour the contract documents (at-least-once duplicates, rows a storage that is *down* cannot release) is not one.
- **Run inside the assumption, then around it.** The webhooks pilot was clean while leases were respected and found both defects once a worker could overrun.
- **Keep the decorators per interface.** A typed decorator keeps static analysis honest; this package deliberately ships no reflection proxy.
- PHP runs one thing at a time: steps interleave only where your rules split them. Database races (snapshot isolation, lock waits) stay the job of integration tests.

## Security

Test-only code: it injects failures and moves time for objects you construct in a test. It never touches the network, the filesystem or global state.

## Examples

See [examples/](examples/README.md). Every script runs without a server.

## Development

```bash
make build           # validate, normalize, require-checker, cs, psalm, tests
make test            # unit suite
make mutation        # Infection, with pcov
make release-check   # build, rector, BC check, mutation
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
