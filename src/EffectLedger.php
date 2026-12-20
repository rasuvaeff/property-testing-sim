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
    /**
     * Each entry keeps its id: PHP turns a numeric-string array key such as '12345' into an int.
     *
     * @var array<array-key, array{id: non-empty-string, count: positive-int}>
     */
    private array $counts = [];

    /**
     * @param non-empty-string $id
     */
    public function record(string $id): void
    {
        $this->counts[$id] = ['id' => $id, 'count' => ($this->counts[$id]['count'] ?? 0) + 1];
    }

    /**
     * @param non-empty-string $id
     *
     * @return int<0, max>
     */
    public function count(string $id): int
    {
        return $this->counts[$id]['count'] ?? 0;
    }

    /**
     * Ids that took effect more than once.
     *
     * @return list<non-empty-string>
     */
    public function duplicates(): array
    {
        $duplicates = [];

        foreach ($this->counts as $entry) {
            if ($entry['count'] > 1) {
                $duplicates[] = $entry['id'];
            }
        }

        return $duplicates;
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
     * Id => count. PHP turns a numeric id used as an array key into an int
     * ('12345' => 12345); {@see self::duplicates()} and {@see self::missing()}
     * always return the ids as the strings that were recorded.
     *
     * @return array<array-key, positive-int>
     */
    public function all(): array
    {
        return array_map(static fn(array $entry): int => $entry['count'], $this->counts);
    }
}
