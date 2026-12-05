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
    /**
     * Each entry keeps its key: PHP turns a numeric-string array key such as '7' into an int.
     *
     * @var array<array-key, array{key: non-empty-string, answer: string}>
     */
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
        return !$this->isAnswered($key) && !$inFlight->awaits($key);
    }

    /**
     * The reply to $completion reached the client. Returns true when it
     * accepted it as the final answer for the key. $answer is what the client
     * acts on (a response body, a charge id): two final replies for one key
     * must carry the same one.
     *
     * @throws SimulationViolation when a final answer differs from the one already accepted
     */
    public function receive(Completion $completion, bool $final, string $answer): bool
    {
        $key = $completion->call->key;

        if (!$completion->call->awaited || !$final) {
            return false;
        }

        $previous = $this->answers[$key]['answer'] ?? null;

        if ($previous !== null && $previous !== $answer) {
            throw new SimulationViolation(
                \sprintf('Client %s got "%s" after "%s"', $key, $answer, $previous),
                $this->trace,
            );
        }

        $this->answers[$key] = ['key' => $key, 'answer' => $answer];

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
     * @return list<array{key: non-empty-string, answer: string}> in the order they were accepted
     */
    public function answers(): array
    {
        return array_values($this->answers);
    }

    /**
     * @param list<non-empty-string> $keys
     *
     * @return list<non-empty-string> the keys still without a final answer
     */
    public function unanswered(array $keys): array
    {
        return array_values(array_filter($keys, fn(string $key): bool => !$this->isAnswered($key)));
    }
}
