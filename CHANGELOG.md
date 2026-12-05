# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.0 — 2026-12-05

- Added `InFlight` with `InFlightCall` and `Completion`: calls held in flight in a Fiber between steps (`InFlight::pause()` in the code under test), finished, timed out by the caller or dropped by a crash; `deadlines()` for `SimClock::advanceBefore()` (#2).
- Added `RetryingClient`: the other side of an at-least-once protocol, resending under one key until a final answer and failing the run on two different final answers (#2).

## 0.1.0 — 2026-12-03

- Initial release: `SimClock`, `Faults` / `FaultMode` / `InjectedFault`, `LeaseLedger` / `Lease`, `EffectLedger`, `Trace` / `SimulationViolation`, `Drain`.
