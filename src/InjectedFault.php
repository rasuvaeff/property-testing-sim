<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * What {@see Faults} throws when no exception factory was given: a failure the
 * simulation planted, distinct from anything the code under test throws.
 *
 * @api
 */
final class InjectedFault extends \RuntimeException
{
    public function __construct(
        public readonly string $operation,
        public readonly FaultMode $mode,
    ) {
        parent::__construct(\sprintf('Injected %s failure (%s)', $operation, $mode->value));
    }
}
