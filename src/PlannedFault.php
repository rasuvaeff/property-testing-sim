<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Closure;

/**
 * One fault of a {@see FaultSweep} case.
 *
 * @internal
 */
final readonly class PlannedFault implements \Stringable
{
    /**
     * @param (Closure(string, FaultMode): (\Throwable|ErrorReply))|null $throw
     */
    public function __construct(
        public int $position,
        public string $operation,
        public FaultMode $mode,
        public string $failure,
        public ?Closure $throw,
    ) {}

    #[\Override]
    public function __toString(): string
    {
        return \sprintf('%s #%d (%s)', $this->operation, $this->position, $this->failure === '' ? $this->mode->value : $this->mode->value . ', ' . $this->failure);
    }
}
