<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * One call held in flight by {@see InFlight}: what it is for, who runs it,
 * when it started and whether the caller still waits for its reply.
 *
 * @api
 */
final readonly class InFlightCall
{
    /**
     * @param non-empty-string $key what the call is about: a delivery id, an idempotency key
     * @param non-empty-string|null $owner the worker running it, for {@see InFlight::crashOwner()}
     */
    public function __construct(
        public string $key,
        public string $label,
        public ?string $owner,
        public int $startedAt,
        public bool $awaited,
    ) {}

    public function abandoned(): self
    {
        return new self(key: $this->key, label: $this->label, owner: $this->owner, startedAt: $this->startedAt, awaited: false);
    }
}
