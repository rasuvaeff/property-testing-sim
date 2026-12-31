# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.2.0 — 2026-12-31

- Added `ErrorReply`: a fault factory of `Faults` and `FaultSweep` may return it, and the call then returns the given value instead of throwing. For clients that report errors by returning them, such as Predis with `exceptions => false`, phpredis and APCu (#12).

## 1.1.0 — 2026-12-31

- Added `FaultSweep` with `FaultSweepReport`: runs a scenario with every call through `Faults` failing in turn, before and after its effect, and with `depth: 2` in pairs; what broke is grouped into one `SimulationViolation` (#10).
- Added `Faults::armCall()`, `calls()` and `firedAt()`: a fault by the position of the call, and the log of calls. `SimulationViolation` takes an optional `$previous`.

## 1.0.0 — 2026-12-31

The public API is frozen from here on: see "Compatibility policy" in the README. Nothing in `src/` changed since 0.2.1, so an upgrade is a constraint change.

- Added two complete simulations to `examples/`: the defects found in `yii3-outbox` and `yii3-webhooks`, each with the defective and the fixed variant under one machine. The test suite runs every example and compares its output with the README.
- The rules for a sound simulation cover what later pilots taught: break the system on purpose, record state inside a step, measure the sequence length, size `Drain` by the queue.

## 0.2.1 — 2026-12-20

- Fixed numeric ids: `LeaseLedger::grant()` no longer reports a holder such as `"7"` or `"0"` retaking its own key as a preemption, and `EffectLedger::duplicates()` returns numeric ids as the recorded strings (`"12345"`, not `12345`). `EffectLedger::all()` stays a map, so PHP still turns numeric keys into ints there (#5).
- `LeaseLedger::grant()` with several foreign leases still valid on the key returns the earliest one by `grantedAt` (previously the last one found); the ledger is not pruned (#5).
- `Faults::around()` with `FaultMode::FailAfterWrite`: if the call itself throws, the fault is spent, the exception propagates unchanged and the operation is not added to `fired()`; if `onLostReply` throws, the fault counts as fired and that exception propagates (#5).

## 0.2.0 — 2026-12-05

- Added `InFlight` with `InFlightCall` and `Completion`: calls held in flight in a Fiber between steps (`InFlight::pause()` in the code under test), finished, timed out by the caller or dropped by a crash; `deadlines()` for `SimClock::advanceBefore()` (#2).
- Added `RetryingClient`: the other side of an at-least-once protocol, resending under one key until a final answer and failing the run on two different final answers (#2).

## 0.1.0 — 2026-12-03

- Initial release: `SimClock`, `Faults` / `FaultMode` / `InjectedFault`, `LeaseLedger` / `Lease`, `EffectLedger`, `Trace` / `SimulationViolation`, `Drain`.
