<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Closure;
use Fiber;
use LogicException;
use Throwable;

/**
 * Calls that started and have not finished: a request a worker is still
 * handling, a webhook whose processing has not returned.
 *
 * {@see self::start()} runs the call in a Fiber. The code under test marks
 * where it may be caught in flight with {@see self::pause()}; the call stops
 * there and waits until a rule finishes it, the caller gives up on it, or its
 * worker dies. A call that never pauses completes inside start().
 *
 * @api
 */
final class InFlight
{
    /** @var list<array{call: InFlightCall, fiber: Fiber}> oldest first */
    private array $entries = [];

    /**
     * Fibers of crashed calls, kept so PHP never unwinds them: destroying a
     * suspended Fiber runs its pending `finally` blocks, and a worker killed
     * mid-request runs no cleanup.
     *
     * @var list<Fiber>
     */
    private array $dead = [];

    /**
     * The point where a call can be caught in flight. Suspends the running
     * call under {@see self::start()}, and does nothing outside a simulation,
     * so the same code runs unchanged in an ordinary test.
     *
     * It suspends whatever Fiber is current: do not reach it from inside a
     * Fiber of your own (an event loop in the code under test), which
     * InFlight would never resume.
     */
    public static function pause(): void
    {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend();
        }
    }

    /**
     * Starts $call at $now. Returns its completion when it ran to the end (or
     * threw) without pausing; null when it paused and is now in flight.
     *
     * @param non-empty-string $key
     * @param Closure(): mixed $call
     * @param non-empty-string|null $owner
     */
    public function start(string $key, Closure $call, int $now, string $label = '', ?string $owner = null): ?Completion
    {
        $entry = [
            'call' => new InFlightCall(key: $key, label: $label === '' ? $key : $label, owner: $owner, startedAt: $now, awaited: true),
            'fiber' => new Fiber($call),
        ];

        try {
            $entry['fiber']->start();
        } catch (Throwable $e) {
            return new Completion(call: $entry['call'], value: null, error: $e);
        }

        if ($entry['fiber']->isTerminated()) {
            return new Completion(call: $entry['call'], value: $entry['fiber']->getReturn(), error: null);
        }

        $this->entries[] = $entry;

        return null;
    }

    /**
     * Lets the $n-th call in flight (modulo their number) run to its end.
     * A call that pauses again stays in flight, and null is returned.
     */
    public function finish(int $n): ?Completion
    {
        $i = $this->index($n);
        $entry = $this->entries[$i];

        try {
            $entry['fiber']->resume();
        } catch (Throwable $e) {
            $this->remove($i);

            return new Completion(call: $entry['call'], value: null, error: $e);
        }

        if (!$entry['fiber']->isTerminated()) {
            return null;
        }

        $this->remove($i);

        return new Completion(call: $entry['call'], value: $entry['fiber']->getReturn(), error: null);
    }

    /**
     * The caller stops waiting for the $n-th awaited call (modulo their
     * number) once it has run for $after seconds; the worker keeps running
     * it. Returns that call, or null when nothing is awaited or it is too
     * early to give up.
     */
    public function timeOut(int $n, int $now, int $after): ?InFlightCall
    {
        $awaited = array_keys(array_filter($this->entries, static fn(array $e): bool => $e['call']->awaited));

        if ($awaited === []) {
            return null;
        }

        $i = $awaited[$this->modulo($n, \count($awaited))];
        $entry = $this->entries[$i];

        if ($now - $entry['call']->startedAt < $after) {
            return null;
        }

        $call = $entry['call']->abandoned();
        $this->entries = array_map(
            static fn(array $e): array => $e['fiber'] === $entry['fiber'] ? ['call' => $call, 'fiber' => $e['fiber']] : $e,
            $this->entries,
        );

        return $call;
    }

    /**
     * The worker running the $n-th call (modulo their number) dies: the call
     * is dropped where it stands and never finishes, and none of its
     * `finally` blocks runs.
     */
    public function crash(int $n): InFlightCall
    {
        $i = $this->index($n);
        $call = $this->entries[$i]['call'];
        $this->dead[] = $this->entries[$i]['fiber'];
        $this->remove($i);

        return $call;
    }

    /**
     * $owner dies: every call it was running is dropped.
     *
     * @param non-empty-string $owner
     *
     * @return list<InFlightCall> the calls it was running
     */
    public function crashOwner(string $owner): array
    {
        $dropped = [];
        $kept = [];

        foreach ($this->entries as $entry) {
            if ($entry['call']->owner === $owner) {
                $dropped[] = $entry['call'];
                $this->dead[] = $entry['fiber'];
            } else {
                $kept[] = $entry;
            }
        }

        $this->entries = $kept;

        return $dropped;
    }

    /**
     * Whether a call for $key is in flight and its caller still waits for it.
     */
    public function awaits(string $key): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['call']->key === $key && $entry['call']->awaited) {
                return true;
            }
        }

        return false;
    }

    public function hasAwaited(): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['call']->awaited) {
                return true;
            }
        }

        return false;
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    /**
     * @return int<0, max>
     */
    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * @return list<InFlightCall> oldest first
     */
    public function calls(): array
    {
        return array_map(static fn(array $e): InFlightCall => $e['call'], $this->entries);
    }

    /**
     * The moment each call in flight outlives $ttl: pass to
     * {@see SimClock::advanceBefore()} to keep every call shorter than a
     * lease or a claim TTL.
     *
     * @return list<int>
     */
    public function deadlines(int $ttl): array
    {
        return array_map(static fn(array $e): int => $e['call']->startedAt + $ttl, $this->entries);
    }

    private function index(int $n): int
    {
        if ($this->entries === []) {
            throw new LogicException('No call is in flight');
        }

        return $this->modulo($n, \count($this->entries));
    }

    /**
     * @param positive-int $count
     */
    private function modulo(int $n, int $count): int
    {
        return (($n % $count) + $count) % $count;
    }

    private function remove(int $i): void
    {
        array_splice($this->entries, $i, 1);
    }
}
