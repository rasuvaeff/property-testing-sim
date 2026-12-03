<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * One actor's belief that it owns a key until a point in time.
 *
 * @api
 */
final readonly class Lease
{
    /**
     * @param non-empty-string $key
     * @param non-empty-string $holder
     */
    public function __construct(
        public string $key,
        public string $holder,
        public int $grantedAt,
        public int $expiresAt,
    ) {}

    /**
     * A lease stops protecting its holder at $expiresAt: from that second on
     * another actor may take the key.
     */
    public function isValidAt(int $now): bool
    {
        return $now < $this->expiresAt;
    }
}
