<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * The other side of an at-least-once protocol: a webhook provider, a client
 * paying under an idempotency key. It resends under one key until it gets a
 * final answer, and once it has one it never sends again.
 *
 * A reply nobody waits for any more (the client timed out on it) does not
 * count. Two different final answers for one key break the run: the client
 * would have acted on both.
 *
 * @api
 */
final class RetryingClient
{
    /** @var array<non-empty-string, string> key => the final answer it accepted */
    private array $answers = [];

    public function __construct(private readonly Trace $trace) {}

    /**
     * Whether the client sends for $key now: it has no final answer and is
     * not already waiting for a call in flight.
     *
     * @param non-empty-string $key
     */
    public function wants(string $key, InFlight $inFlight): bool
    {
        return !isset($this->answers[$key]) && !$inFlight->awaits($key);
    }

    /**
     * The reply to $completion reached the client. Returns true when it
     * accepted it as the final answer for the key.
     *
     * @throws SimulationViolation when a final answer differs from the one already accepted
     */
    public function receive(Completion $completion, bool $final, string $answer = ''): bool
    {
        $key = $completion->call->key;

        if (!$completion->call->awaited || !$final) {
            return false;
        }

        if (isset($this->answers[$key]) && $this->answers[$key] !== $answer) {
            throw new SimulationViolation(
                \sprintf('Client %s got "%s" after "%s"', $key, $answer, $this->answers[$key]),
                $this->trace,
            );
        }

        $this->answers[$key] = $answer;

        return true;
    }

    /**
     * @param non-empty-string $key
     */
    public function isAnswered(string $key): bool
    {
        return isset($this->answers[$key]);
    }

    /**
     * @return array<non-empty-string, string>
     */
    public function answers(): array
    {
        return $this->answers;
    }

    /**
     * @param list<non-empty-string> $keys
     *
     * @return list<non-empty-string> the keys still without a final answer
     */
    public function unanswered(array $keys): array
    {
        return array_values(array_filter($keys, fn(string $key): bool => !isset($this->answers[$key])));
    }
}
