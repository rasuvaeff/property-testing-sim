<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * What a {@see FaultSweep} that found nothing went through. Assert on
 * `operations` when the test must reach a certain call: a sweep says nothing
 * about a call the scenario never makes.
 *
 * @api
 */
final readonly class FaultSweepReport
{
    /**
     * @param int<0, max> $cases runs with a fault, the run without one aside
     * @param list<string> $operations operations that failed at least once, in the order they were reached
     */
    public function __construct(
        public int $cases,
        public array $operations,
    ) {}
}
