<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * An invariant of the simulated system broke. The message carries the trace,
 * so the shrunk counterexample reads as a story and not only as rule names.
 *
 * @api
 */
final class SimulationViolation extends \RuntimeException
{
    /** @var list<string> */
    public readonly array $steps;

    public function __construct(string $message, ?Trace $trace = null, ?\Throwable $previous = null)
    {
        $this->steps = $trace?->steps() ?? [];

        parent::__construct(message: $this->steps === [] ? $message : $message . '; trace: ' . implode(' | ', $this->steps), previous: $previous);
    }
}
