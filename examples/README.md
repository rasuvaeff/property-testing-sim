# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `one_shot_fault.php` | `Faults` failing one call, `Trace` and `SimulationViolation` reporting the job it stranded | No |
| `lease_preemption.php` | `LeaseLedger` telling an expired lease from a preemption; `SimClock::advanceBefore()` staying inside every lease | No |
| `in_flight_retry.php` | `InFlight` catching a request mid-way, a client timeout, `RetryingClient` ignoring the late reply, `EffectLedger` showing the double charge | No |

Run from the package root after `composer install`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/one_shot_fault.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/lease_preemption.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/in_flight_retry.php
```

A complete simulation is a `Gen::rules()` machine from `rasuvaeff/property-testing-core` that uses these
helpers; the README shows one.
