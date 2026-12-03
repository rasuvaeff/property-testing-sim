# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `one_shot_fault.php` | `Faults` failing one call, `Trace` and `SimulationViolation` reporting the job it stranded | No |
| `lease_preemption.php` | `LeaseLedger` telling an expired lease from a preemption; `SimClock::advanceBefore()` staying inside every lease | No |

Run from the package root after `composer install`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/one_shot_fault.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/lease_preemption.php
```

A complete simulation is a `Gen::rules()` machine from `rasuvaeff/property-testing-core` that uses these
helpers; the README shows one.
