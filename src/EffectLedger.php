<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * Counts an external effect per id — a POST the receiver accepted, a message
 * the consumer got — so a test can check delivery guarantees against what
 * actually happened rather than against what the storage says.
 *
 * @api
 */
final class EffectLedger
{
    /** @var array<non-empty-string, positive-int> */
    private array $counts = [];

    /**
     * @param non-empty-string $id
     */
    public function record(string $id): void
    {
        $this->counts[$id] = ($this->counts[$id] ?? 0) + 1;
    }

    /**
     * @param non-empty-string $id
     *
     * @return int<0, max>
     */
    public function count(string $id): int
    {
        return $this->counts[$id] ?? 0;
    }

    /**
     * Ids that took effect more than once.
     *
     * @return list<non-empty-string>
     */
    public function duplicates(): array
    {
        return array_keys(array_filter($this->counts, static fn(int $count): bool => $count > 1));
    }

    /**
     * Ids from $expected that never took effect.
     *
     * @param iterable<non-empty-string> $expected
     *
     * @return list<non-empty-string>
     */
    public function missing(iterable $expected): array
    {
        $missing = [];

        foreach ($expected as $id) {
            if (!isset($this->counts[$id])) {
                $missing[] = $id;
            }
        }

        return $missing;
    }

    /**
     * @return array<non-empty-string, positive-int>
     */
    public function all(): array
    {
        return $this->counts;
    }
}
