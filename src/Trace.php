<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Countable;
use Stringable;

/**
 * The steps a simulation took, for the message of the violation that ends it.
 *
 * A shrunk counterexample names the rules that ran; the trace says what they
 * did — which worker claimed what, which fault fired, how far time moved.
 *
 * @api
 */
final class Trace implements Countable, Stringable
{
    /** @var list<string> */
    private array $steps = [];

    public function add(string $step): void
    {
        $this->steps[] = $step;
    }

    /**
     * @return list<string>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    #[\Override]
    public function count(): int
    {
        return \count($this->steps);
    }

    #[\Override]
    public function __toString(): string
    {
        return implode(' | ', $this->steps);
    }
}
