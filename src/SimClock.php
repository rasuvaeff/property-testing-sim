<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * Virtual time for a simulation: whole seconds since the Unix epoch that move
 * only when the test advances them.
 *
 * Hand the same instance to every component under test, so a rule that waits
 * is the only thing that ever moves time and a run replays exactly from its
 * seed.
 *
 * @api
 */
final class SimClock implements ClockInterface
{
    private int $seconds;

    public function __construct(int $startSeconds = 1_000_000_000)
    {
        if ($startSeconds < 0) {
            throw new InvalidArgumentException(\sprintf('Start must not be negative, got %d', $startSeconds));
        }

        $this->seconds = $startSeconds;
    }

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->seconds);
    }

    public function seconds(): int
    {
        return $this->seconds;
    }

    public function advance(int $seconds): void
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException(\sprintf('Time only moves forward, got %d seconds', $seconds));
        }

        $this->seconds += $seconds;
    }

    /**
     * Advances by up to $seconds while staying strictly before every deadline
     * that is still ahead, and returns how far time actually moved.
     *
     * The way to run a simulation inside an assumption — "a lease outlives the
     * slowest attempt" — rather than around it: pass the expiry of every lease
     * still in flight, and no step of this kind lets one run out.
     *
     * @param iterable<int> $deadlines Unix seconds
     */
    public function advanceBefore(int $seconds, iterable $deadlines): int
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException(\sprintf('Time only moves forward, got %d seconds', $seconds));
        }

        foreach ($deadlines as $deadline) {
            if ($deadline > $this->seconds) {
                $seconds = min($seconds, $deadline - $this->seconds - 1);
            }
        }

        $this->seconds += $seconds;

        return $seconds;
    }
}
