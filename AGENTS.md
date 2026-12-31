# AGENTS.md — property-testing-sim

Guidance for AI agents working on this package. Read before changing code.

## What this is

`rasuvaeff/property-testing-sim` holds the reusable parts of a deterministic
simulation inside a property test: `SimClock` (PSR-20 virtual time),
`Faults` + `FaultMode` + `InjectedFault` (one-shot fault injection for
per-interface decorators), `ErrorReply` (a fault that returns instead of throwing),
`FaultSweep` + `FaultSweepReport` (every call of a
scenario failed in turn; `PlannedFault` is internal), `InFlight` + `InFlightCall` + `Completion` (calls
held in flight in a Fiber), `RetryingClient` (the resending side of an
at-least-once protocol), `LeaseLedger` + `Lease` (what each simulated worker
believes it holds), `EffectLedger` (per-id external effects), `Trace` +
`SimulationViolation`, and `Drain` (the fault-free liveness tail). Namespace
`Rasuvaeff\PropertyTesting\Sim`.

The machine, its `#[Rule]`s and the decorators around the system's interfaces
live in the consuming test suite. The package depends on `psr/clock` only; it
is used together with `rasuvaeff/property-testing-core` but does not require it.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Determinism is the contract.** Nothing in `src/` reads the wall clock,
   the environment or a random source: no `time()`, `microtime()`,
   `new DateTimeImmutable()` without an argument, `random_int()`, `getenv()`,
   and no static mutable state. A simulation replays from its seed only if
   every helper it uses is a pure function of the calls made on it. Modes are
   constructor arguments of the consumer's machine, never flags here.
4. **Preserve the public contract.** Update README + README.ru.md + llms.txt +
   tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **A fault is one-shot.** `Faults::around()` consumes the armed fault before
  throwing; a later call of the same operation succeeds. A persistent outage
  is a different model and is left out on purpose (no pilot needed it, the
  `FaultSweep` ones included: a one-shot fault or a pair found every defect).
- **`FaultSweep` never tells the scenario which fault is coming.** A prototype
  did, and a scenario that skipped a check for it made other calls than the
  run without faults, so the wrong call failed. The check of the call prefix
  is what catches this; do not relax it.
- **`ErrorReply` leaves the type of the call.** `around()` returns its value as
  T on purpose: a client that does not throw breaks the same promise. Never
  add a check of the value.
- **`FaultMode::FailAfterWrite` runs the call first**, hands the result to
  `onLostReply`, then throws. Swapping the order turns "the write committed,
  the reply was lost" into a plain failure and hides every at-least-once bug.
  `fired()` means "the fault happened": a call that throws by itself spends
  the slot but is not recorded.
- **Ids are strings, array keys are not.** PHP turns `"7"` into int `7` as an
  array key; compare `(string) $key` or keep the id inside the entry
  (`RetryingClient`, `EffectLedger`). Tests cover `"0"` and `"7"`.
- **A lease is valid strictly before `expiresAt`.** `isValidAt($expiresAt)`
  is false: from that second on another worker may take the key, as
  `claimReady(... leaseSeconds)` storages compute it (`claimedAt <= now - ttl`).
- **`LeaseLedger::grant()` reports, never throws.** Whether a preemption is a
  violation depends on the consumer's mode (inside or around the lease
  assumption).
- **`SimClock::advanceBefore()` stops one second short** of the nearest
  deadline still ahead, and ignores deadlines already passed.
- **`InFlight::pause()` is a no-op outside a Fiber.** The code under test
  calls it unconditionally, so the same fake runs in ordinary unit tests;
  never make it throw or require a simulation.
- **`RetryingClient` ignores a reply nobody waits for.** A client that timed
  out never sees the late answer; counting it would hide every
  "acknowledged after the caller gave up" bug.
- **No state journal, on purpose.** The outbox and webhooks machines each keep a
  map of what they saw last, but with different rules: a row may be erased or
  not, one status is final or several, a counter may drop or not. A shared
  class would be an array with a callback. It can come in a minor release if a
  third machine needs the same rules.
- **No reflection proxy.** Decorators stay per interface in the consumer, so
  psalm keeps checking their signatures.
- Code: `declare(strict_types=1)`, `final readonly class` for values,
  `final class` for the mutable helpers, `#[\Override]`, explicit types.
- `examples/` is part of the public contract: `tests/ExamplesTest.php` runs
  every script and compares the output with both READMEs. The two complete
  simulations have a pinned seed: when core moves the sequence behind a seed,
  copy the new output into the READMEs.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit; and
  `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
