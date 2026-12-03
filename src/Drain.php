<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Closure;
use InvalidArgumentException;

/**
 * The fault-free end of a run: keep stepping the system until it settles.
 *
 * Liveness — "every message is eventually published or failed" — cannot be
 * checked after an arbitrary prefix of steps; it can after the faults stop
 * and time is allowed to pass every backoff and lease.
 *
 * @api
 */
final readonly class Drain
{
    public function __construct(
        private int $maxRounds,
    ) {
        if ($maxRounds < 1) {
            throw new InvalidArgumentException(\sprintf('Max rounds must be positive, got %d', $maxRounds));
        }
    }

    /**
     * Calls $step until $settled answers true, and returns the number of
     * rounds it took. Throws when the system has not settled after the
     * configured number of rounds — a liveness violation.
     *
     * @param Closure(): bool $settled
     * @param Closure(int): void $step receives the round number
     *
     * @throws SimulationViolation
     */
    public function run(Closure $settled, Closure $step, ?Trace $trace = null): int
    {
        for ($round = 0; $round < $this->maxRounds; ++$round) {
            if ($settled()) {
                return $round;
            }

            $step($round);
        }

        if ($settled()) {
            return $this->maxRounds;
        }

        throw new SimulationViolation(\sprintf('The system did not settle within %d rounds', $this->maxRounds), $trace);
    }
}
