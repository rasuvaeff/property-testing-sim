<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Throwable;

/**
 * How a call ended: the value it returned or the exception it threw.
 * `$call->awaited` says whether anyone was still waiting for it.
 *
 * @api
 */
final readonly class Completion
{
    public function __construct(
        public InFlightCall $call,
        public mixed $value,
        public ?Throwable $error,
    ) {}

    public function failed(): bool
    {
        return $this->error instanceof Throwable;
    }
}
