---
name: rasuvaeff-property-testing-sim
description: >-
  Build a deterministic simulation test (VOPR-style) for a PHP component with
  rasuvaeff/property-testing-sim on top of rasuvaeff/property-testing-core
  Gen::rules machines — virtual SimClock, one-shot Faults on per-interface
  decorators, InFlight calls paused in a Fiber, RetryingClient, LeaseLedger
  for workers holding work in flight, EffectLedger,
  Trace, Drain. Use when testing workers, outboxes, queues, webhook
  delivery, claims/leases, retries or anything whose guarantees must survive
  transient storage failures, slow or crashed workers.
---

# rasuvaeff/property-testing-sim

Helpers, not a framework: the machine, its rules and the decorators stay in
your tests. Full API: `vendor/rasuvaeff/property-testing-sim/llms.txt`.

## Recipe

1. **Write down what counts as a finding first.** List the guarantees the
   contract actually promises (docblocks, README). Documented behaviour —
   at-least-once duplicates, rows a storage that is *down* cannot release —
   is not a finding. Decide before the first run, not after.
2. **SUT wiring.** One `SimClock` handed to everything that reads time.
   Decorate each dependency interface with a typed class whose methods call
   `$faults->around('op', fn() => $inner->op(...))`; claims pass
   `onLostReply` to learn what a lost reply took.
3. **Rules.** One `#[Rule]` per action and per fault kind (`saveFails`,
   `saveReplyLost`, `markPublishedFails`, ...). Split a worker's action into
   *claim* and *finish* rules when work can stay in flight — both webhooks
   findings came only from that split. A worker crash is a rule
   (`LeaseLedger::forget()`, `InFlight::crash()`/`crashOwner()`).
   When a request must be caught *inside* the SUT (between claim and
   outcome), call `InFlight::pause()` in your fake handler/mapper, start the
   call with `InFlight::start()` and give `finish`, `timeOut` and `crash`
   their own rules. Model the other side with `RetryingClient` — a provider
   that stops on its first 2xx, a client resending under one key: the
   payments and idempotency findings were invisible from the storage.
4. **Invariants** throw `SimulationViolation($message, $this->trace)` and
   check effects through `EffectLedger`, not only the storage's own status.
5. **Modes via the constructor**, built in the `RuleSequence::run()` factory:
   `respectLease` (advance with `advanceBefore($s, $leases->deadlines())`),
   `strict...`, `tolerate<KnownFinding>` to search past a filed issue. Never
   static flags or `getenv()` inside the machine.
6. **Liveness after `Drain`**: disarm faults, move time past every backoff and
   lease, step until settled. `maxRounds` grows with the queue length.
7. **Run long.** Sequences of 80–120 steps, 3 000–20 000 runs locally (a run
   is milliseconds). Commit a smaller `runs` for CI. Rare findings took 5 000
   runs at length 40 and 169 at length 80.
8. **Break it on purpose.** Remove a guard from the system (the token check, the
   second try) and count the runs until the machine turns red. If it stays
   green, look for a state that is undone inside one step: invariants run
   between steps, so record it in the callback that interrupts the step.

## Interpreting results

- Inside the assumption clean, around it red → the contract documents only
  part of the consequence; file it with the shrunk sequence and the trace.
- A tolerance that is too narrow gives false findings: count faults fired in
  the step before declaring "more stranded than one fault explains".
- `Gen::swarm()` helped in neither pilot: bugs that need several rule kinds
  together are found less often in swarmed subsets. Prefer longer sequences.

## Limits

PHP runs one thing at a time: steps interleave only where rules split them.
Database races (snapshot isolation, lock waits) remain integration-test work.
