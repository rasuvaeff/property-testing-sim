<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * Makes an armed fault return an error value instead of throwing: `false` from
 * `apcu_store()`, a `Predis\Response\Error` from a client that does not throw.
 * Return it from the factory given to {@see Faults::arm()},
 * {@see Faults::armCall()} or {@see FaultSweep}.
 *
 * The value reaches the code under test through the decorator, so it must fit
 * the return type of the decorated method.
 *
 * @api
 */
final readonly class ErrorReply
{
    public function __construct(
        public mixed $value,
    ) {}
}
