# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `one_shot_fault.php` | `Faults` failing one call, `Trace` and `SimulationViolation` reporting the job it stranded | No |
| `fault_sweep.php` | `FaultSweep` failing every cache call in turn: a cache decorator that tolerates one kind of exception, then any | No |
| `lease_preemption.php` | `LeaseLedger` telling an expired lease from a preemption; `SimClock::advanceBefore()` staying inside every lease | No |
| `in_flight_retry.php` | `InFlight` catching a request mid-way, a client timeout, `RetryingClient` ignoring the late reply, `EffectLedger` showing the double charge | No |
| `outbox_stranded_message.php` | A complete simulation: the engine finds and shrinks a message stranded by two one-shot faults, then passes the fixed worker | No |
| `webhook_lease_overrun.php` | A complete simulation with modes: green inside the lease, two defects around it, green with a claim token | No |

Run from the package root after `composer install`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/one_shot_fault.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/lease_preemption.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/fault_sweep.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/in_flight_retry.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/outbox_stranded_message.php
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/webhook_lease_overrun.php
```

`one_shot_fault.php`, `lease_preemption.php` and `in_flight_retry.php` are scripted by hand to show one helper
each. `fault_sweep.php` needs no script and no machine: the sweep chooses the call to fail.
The last two are complete simulations: a `Gen::rules()` machine from `rasuvaeff/property-testing-core`, run and
shrunk by the engine. They exit with 1 when the defect is not found or the fixed variant fails.

`tests/ExamplesTest.php` runs every script and checks the output the README shows.
