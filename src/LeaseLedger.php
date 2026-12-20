<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use InvalidArgumentException;

/**
 * What each simulated worker believes it holds, in the order it took it.
 *
 * The ledger is the workers' side of a lease protocol, kept next to the real
 * storage so a test can compare them: a claim the storage hands out while the
 * ledger still shows a valid lease for someone else is a preemption, and a
 * worker that finishes after its own lease ran out is an overrun. It doubles
 * as the in-flight queue — {@see self::take()} gives a worker its oldest
 * lease back to finish.
 *
 * @api
 */
final class LeaseLedger
{
    /** @var array<array-key, list<Lease>> holder => leases, oldest first; a numeric holder becomes an int key */
    private array $byHolder = [];

    /**
     * Records that $holder took $key at $now for $ttl seconds.
     *
     * Returns the lease of another holder that was still valid at $now — the
     * preemption, which a test usually turns into a violation — or null when
     * the key was free or every earlier lease on it had expired. With several
     * foreign leases still valid on the key, the earliest one (by grantedAt)
     * is returned, a tie going to the holder that first appeared in the
     * ledger; the ledger is not pruned, expired entries stay for
     * {@see self::take()} and audits. Numeric ids such as "7" are compared as
     * strings, so a holder retaking its own key is never a preemption.
     *
     * @param non-empty-string $key
     * @param non-empty-string $holder
     */
    public function grant(string $key, string $holder, int $now, int $ttl): ?Lease
    {
        if ($ttl < 1) {
            throw new InvalidArgumentException(\sprintf('Lease TTL must be positive, got %d', $ttl));
        }

        $preempted = null;

        foreach ($this->byHolder as $other => $leases) {
            if ((string) $other === $holder) {
                continue;
            }

            foreach ($leases as $lease) {
                if ($lease->key === $key && $lease->isValidAt($now) && ($preempted === null || $lease->grantedAt < $preempted->grantedAt)) {
                    $preempted = $lease;
                }
            }
        }

        $this->byHolder[$holder][] = new Lease(key: $key, holder: $holder, grantedAt: $now, expiresAt: $now + $ttl);

        return $preempted;
    }

    /**
     * Removes and returns $holder's oldest lease, or null when it holds none.
     *
     * @param non-empty-string $holder
     */
    public function take(string $holder): ?Lease
    {
        if (!isset($this->byHolder[$holder])) {
            return null;
        }

        return array_shift($this->byHolder[$holder]);
    }

    /**
     * Drops everything $holder believed it held: the worker crashed.
     *
     * @param non-empty-string $holder
     *
     * @return list<Lease> what it held
     */
    public function forget(string $holder): array
    {
        $leases = $this->byHolder[$holder] ?? [];
        unset($this->byHolder[$holder]);

        return $leases;
    }

    /**
     * @param non-empty-string $holder
     *
     * @return list<Lease>
     */
    public function heldBy(string $holder): array
    {
        return $this->byHolder[$holder] ?? [];
    }

    /**
     * Expiry of every lease still held, for {@see SimClock::advanceBefore()}.
     *
     * @return list<int>
     */
    public function deadlines(): array
    {
        $deadlines = [];

        foreach ($this->byHolder as $leases) {
            foreach ($leases as $lease) {
                $deadlines[] = $lease->expiresAt;
            }
        }

        return $deadlines;
    }

    public function isEmpty(): bool
    {
        foreach ($this->byHolder as $leases) {
            if ($leases !== []) {
                return false;
            }
        }

        return true;
    }
}
