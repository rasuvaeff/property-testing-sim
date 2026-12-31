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
$faults->arm('save', throw: fn(string $op, FaultMode $m) => new ErrorReply(false)); // save() returns false
$faults->fired();                                       // ['save', ...] in order
$faults->disarm();                                      // for the fault-free drain
```

A fault fires once and is gone: later calls succeed, like a deadlock or a serialization failure that a retry gets past. Without a factory the exception is an `InjectedFault` (`->operation`, `->mode`).

### FaultSweep

`Faults` fails the call you thought of. `FaultSweep` fails each of them in turn: it runs the scenario once without faults, then once per call that goes through `Faults::around()` and per `FaultMode`. It needs no rule machine, only a decorator and a scenario that checks its guarantees.

```php
$report = (new FaultSweep())->run(function (Faults $faults): void {
    $store = new InMemoryStore(['currency' => 'USD']);
    $settings = new CachedSettings($store, new FaultyCache($faults));

    Assert::same($settings->read('currency'), 'USD');
    $settings->write('currency', 'EUR');
    Assert::same($store->get('currency'), 'EUR');
});
$report->cases;        // 6
$report->operations;   // ['cache.get', 'cache.set', 'cache.delete']
```

Every case that breaks the scenario is collected, and one `SimulationViolation` groups them by what was thrown. An injected fault the scenario does not catch is a broken guarantee as well ([source](examples/fault_sweep.php)):

```
php examples/fault_sweep.php
Bad key only: 6 of 6 fault cases broke the scenario
- the injected cache.get failure was not caught [2, first: cache.get #0 (fail)]
- the injected cache.set failure was not caught [2, first: cache.set #1 (fail)]
- the injected cache.delete failure was not caught [2, first: cache.delete #2 (fail)]
Any failure:  6 cases passed: cache.get, cache.set, cache.delete
```

- `depth: 2` also fails every later call after the first fault, the calls that fault caused included: a retry, an error handler. The number of runs grows with the square of the number of calls.
- `failures: ['timeout' => fn(string $op, FaultMode $m) => new TimeoutException()]` chooses the exceptions. Give one the code does **not** name in a `catch`: a test that throws the expected exception proves only that this one is caught.
- `failures: ['returned' => fn(string $op, FaultMode $m) => new ErrorReply(false)]` makes the call **return** the error. Use it for a client that does not throw: `apcu_store()` and phpredis return `false`, Predis with `exceptions => false` returns a `Predis\Response\Error`. Code that only catches exceptions takes such a value for an answer. The value must fit the return type of the decorated method; a factory can choose it by `$op`.
- The scenario builds everything anew and makes the same calls up to the fault every time, otherwise the sweep throws a `LogicException`. It does not know which fault is coming; `$faults->fired()` tells which ones have happened, and `$faults->disarm()` ends them for a fault-free retry.
- A failure without any fault is thrown as is: then the check is wrong, or the code is broken anyway.
- **You choose what can fail.** A call that does not go through `Faults` is never failed. For an HTTP client that is `sendRequest()` *and* reading the body.

What it found in packages with a green build is in [issue #10](https://github.com/rasuvaeff/property-testing-sim/issues/10).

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
| `Faults` | One-shot fault injection: `arm()`, `around()`, `isArmed()`, `fired()`, `disarm()`; by position: `armCall()`, `calls()`, `firedAt()` |
| `FaultSweep` | Fails every call of a scenario in turn: `run()`; `failures`, `depth` |
| `FaultSweepReport` | A clean sweep: `cases`, `operations` that were failed |
| `FaultMode` | `Fail` (throw before the call) or `FailAfterWrite` (run it, then throw; a throwing call is propagated as is and not counted in `fired()`) |
| `ErrorReply` | Returned by a fault factory: the call returns `value` instead of throwing |
| `InjectedFault` | The default exception of an armed fault: `operation`, `mode` |
| `LeaseLedger` | Leases each worker believes it holds: `grant()` (returns the earliest preempted lease), `take()`, `forget()`, `heldBy()`, `deadlines()`, `isEmpty()` |
| `Lease` | `key`, `holder`, `grantedAt`, `expiresAt`, `isValidAt()` |
| `EffectLedger` | Per-id effect counter: `record()`, `count()`, `duplicates()`, `missing()`, `all()` |
| `InFlight` | Calls held in flight in a Fiber: `pause()`, `start()`, `finish()`, `timeOut()`, `crash()`, `crashOwner()`, `awaits()`, `hasAwaited()`, `calls()`, `deadlines()`, `count()`, `isEmpty()` |
| `InFlightCall` | `key`, `label`, `owner`, `startedAt`, `awaited`, `abandoned()` (a copy nobody waits for) |
| `Completion` | How a call ended: `call`, `value`, `error`, `failed()` |
| `RetryingClient` | Resends under one key until a final answer: `wants()`, `receive()`, `isAnswered()`, `answers()`, `unanswered()` |
| `Trace` | Ordered steps; `Countable`, `Stringable` |
| `SimulationViolation` | An invariant broke; the message carries the trace, `steps` the list |
| `Drain` | `run(settled, step, trace)` until the system settles, or a liveness violation |

## Two defects, step by step

Both pilot findings are rebuilt as small runnable examples. Each runs one machine against the defective and the fixed code, and the engine shrinks what it finds.

**A message stranded by two ordinary failures** ([source](examples/outbox_stranded_message.php), the original: [yii3-outbox#49](https://github.com/rasuvaeff/yii3-outbox/issues/49)). The worker gave the outcome write a second try after a successful publish, but not after a failed one:

```
php examples/outbox_stranded_message.php
Second try after a publish:  m0 is stuck in processing; trace: next publish fails | add m0 | next record fails | worker threw: Injected record failure (fail)
Second try on both paths:    300 runs passed
```

**A late worker that breaks more than its own delivery** ([source](examples/webhook_lease_overrun.php), the original: [yii3-webhooks#38](https://github.com/rasuvaeff/yii3-webhooks/issues/38)). The first run is green because it stays inside the assumption. The third tolerates the first defect to reach the one behind it:

```
php examples/webhook_lease_overrun.php
No worker is late: 500 runs passed
A worker is late:  w0 claimed the delivery inside the lease of w1; trace: w2 claims | +300s | w1 claims | w2 fails, 1 attempts recorded | w0 claims
Preemption aside:  attempts went 2 -> 1; trace: w2 claims | +300s | w1 claims | w2 fails, 1 attempts recorded | w0 claims | w0 fails, 2 attempts recorded | w1 fails, 1 attempts recorded
Token checked:     500 runs passed
```

The fix in both packages is the one the examples show: a second try on every path, and a claim token checked on every write.

## Rules for a sound simulation

- **Determinism.** Every choice comes from the seed: rule order, rule parameters, `Gen::draw()`. No `random_int()`, no wall clock, no `new DateTimeImmutable()` without an argument. Pass modes ("respect the lease", "tolerate a known finding") through the machine's constructor in the `RuleSequence::run()` factory — never as static flags.
- **Decide what counts as a finding before the first run.** Behaviour the contract documents (at-least-once duplicates, rows a storage that is *down* cannot release) is not one.
- **Run inside the assumption, then around it.** The webhooks pilot was clean while leases were respected and found both defects once a worker could overrun.
- **Break the system on purpose.** A green simulation proves nothing until it has been red. Remove a guard — a token check, a retry — and count the runs until the machine notices. The outbox machine was green and missed three removed guards out of three.
- **Record state inside a step too.** An invariant runs between steps. If one step lets a second worker finish and the first one then undoes its result, both happen before any invariant looks. Note the state in the callback that interrupts the step.
- **Measure the sequence length.** With one removed guard the webhooks machine found nothing in 9 000 runs of 40 steps, and found it in 46–900 runs of 120 steps.
- **Give `Drain` rounds in proportion to the queue.** A constant `maxRounds` reports a long queue as a stuck one.
- **Keep the decorators per interface.** A typed decorator keeps static analysis honest; this package deliberately ships no reflection proxy.
- PHP runs one thing at a time: steps interleave only where your rules split them. Database races (snapshot isolation, lock waits) stay the job of integration tests.

## Compatibility policy

From 1.0 on the package follows SemVer. What a minor release will not change:

- every type marked `@api`: its public methods and properties, parameter names, defaults and documented exceptions. New constructor parameters go to the end and carry a default;
- what a helper does for a given sequence of calls: a simulation that replays from a seed keeps replaying. No helper reads a clock, the environment or a random source.

What a minor release may change: the wording of exception messages, new methods and optional parameters, new helpers, support for a newer PHP. Dropping a PHP version takes a major. The sequence behind a seed belongs to `rasuvaeff/property-testing-core` and follows its policy.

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
