<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Closure;
use InvalidArgumentException;
use LogicException;

/**
 * Fails every call of a scenario in turn.
 *
 * The scenario runs once without faults, then once per call that goes through
 * {@see Faults::around()}, per {@see FaultMode} and per failure, with that
 * call failing. It builds everything anew, checks the guarantees itself and
 * throws when one is broken; an injected fault it does not catch is a broken
 * guarantee too.
 *
 * The scenario is not told which fault is coming, only which ones have fired
 * ({@see Faults::fired()}): one that prepares for a fault makes other calls
 * than the run without it, and the sweep would fail the wrong one.
 *
 * @api
 */
final readonly class FaultSweep
{
    /**
     * @param array<non-empty-string, Closure(string, FaultMode): (\Throwable|ErrorReply)> $failures what to fail with, by the
     *                                                                                  name a violation shows: an exception, or
     *                                                                                  an {@see ErrorReply} for a call that
     *                                                                                  returns its errors; empty throws
     *                                                                                  {@see InjectedFault}
     * @param int $depth faults in one run: with 2 every later call is failed after the first fault as well, and the
     *                   number of runs grows with the square of the number of calls
     */
    public function __construct(
        private array $failures = [],
        private int $depth = 1,
    ) {
        if ($depth < 1) {
            throw new InvalidArgumentException(\sprintf('Depth must be positive, got %d', $depth));
        }
    }

    /**
     * @param Closure(Faults): void $scenario
     *
     * @throws SimulationViolation when a case broke the scenario: every case, grouped by what it threw
     * @throws LogicException when the scenario makes no call through the faults, or not the same calls every time
     * @throws \Throwable what the scenario threw without faults: the check is wrong, or the code is broken anyway
     */
    public function run(Closure $scenario): FaultSweepReport
    {
        $faults = new Faults();
        $scenario($faults);

        if ($faults->calls() === []) {
            throw new LogicException('The scenario made no call through Faults::around()');
        }

        $cases = 0;
        $operations = [];
        /** @var array<string, non-empty-list<string>> $broken */
        $broken = [];
        $first = null;
        /** @var list<array{list<PlannedFault>, list<string>}> $queue */
        $queue = [[[], $faults->calls()]];

        while ($queue !== []) {
            [$before, $calls] = array_shift($queue);

            foreach ($this->nextFaults($before, $calls) as $next) {
                $plan = [...$before, $next];
                [$faults, $thrown] = $this->attempt($scenario, $plan);

                if (\array_slice($faults->calls(), 0, $next->position + 1) !== \array_slice($calls, 0, $next->position + 1)) {
                    throw new LogicException(
                        message: \sprintf('The scenario did not repeat its calls up to %s: it must be deterministic', $next),
                        previous: $thrown,
                    );
                }

                if (!\in_array($next->position, $faults->firedAt(), strict: true)) {
                    continue; // FailAfterWrite, and the call threw by itself
                }

                ++$cases;

                if (!\in_array($next->operation, $operations, strict: true)) {
                    $operations[] = $next->operation;
                }

                if ($thrown instanceof \Throwable) {
                    $first ??= $thrown;
                    $broken[$this->describe($thrown)][] = implode(' + ', $plan);
                }

                if (\count($plan) < $this->depth) {
                    $queue[] = [$plan, $faults->calls()];
                }
            }
        }

        if ($broken !== []) {
            throw new SimulationViolation($this->summary($broken, $cases), previous: $first);
        }

        return new FaultSweepReport(cases: $cases, operations: $operations);
    }

    /**
     * @param list<PlannedFault> $before
     * @param list<string> $calls
     *
     * @return iterable<PlannedFault>
     */
    private function nextFaults(array $before, array $calls): iterable
    {
        $from = $before === [] ? 0 : $before[\count($before) - 1]->position + 1;

        foreach (\array_slice($calls, $from) as $offset => $operation) {
            foreach (FaultMode::cases() as $mode) {
                foreach ($this->failures === [] ? ['' => null] : $this->failures as $name => $throw) {
                    yield new PlannedFault(position: $from + $offset, operation: $operation, mode: $mode, failure: $name, throw: $throw);
                }
            }
        }
    }

    /**
     * @param Closure(Faults): void $scenario
     * @param list<PlannedFault> $plan
     *
     * @return array{Faults, \Throwable|null}
     */
    private function attempt(Closure $scenario, array $plan): array
    {
        $faults = new Faults();

        foreach ($plan as $fault) {
            $faults->armCall($fault->position, $fault->mode, $fault->throw);
        }

        try {
            $scenario($faults);
        } catch (\Throwable $thrown) {
            return [$faults, $thrown];
        }

        return [$faults, null];
    }

    private function describe(\Throwable $thrown): string
    {
        return match (true) {
            $thrown instanceof SimulationViolation => $thrown->getMessage(),
            $thrown instanceof InjectedFault => \sprintf('the injected %s failure was not caught', $thrown->operation),
            default => \sprintf('%s: %s', $thrown::class, $thrown->getMessage()),
        };
    }

    /**
     * @param array<string, non-empty-list<string>> $broken
     */
    private function summary(array $broken, int $cases): string
    {
        $lines = [\sprintf('%d of %d fault cases broke the scenario', array_sum(array_map(\count(...), $broken)), $cases)];

        foreach ($broken as $what => $where) {
            $lines[] = \sprintf('- %s [%d, first: %s]', $what, \count($where), $where[0]);
        }

        return implode("\n", $lines);
    }
}
