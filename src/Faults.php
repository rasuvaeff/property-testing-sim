<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

use Closure;
use InvalidArgumentException;

/**
 * One-shot fault injection for a decorator around a dependency.
 *
 * A rule arms a fault on a named operation; the next call of that operation
 * through {@see self::around()} fails, and every later call succeeds again —
 * the transient failure (a deadlock, a serialization failure, a dropped
 * connection) that a retry would get past. The decorator itself stays in the
 * consuming test suite, one method per interface method:
 *
 * ```php
 * public function save(Message $message): void
 * {
 *     $this->faults->around('save', fn() => $this->inner->save($message));
 * }
 * ```
 *
 * @api
 */
final class Faults
{
    /** @var array<string, array{mode: FaultMode, throw: (Closure(string, FaultMode): (\Throwable|ErrorReply))|null}> */
    private array $armed = [];

    /** @var array<int, array{mode: FaultMode, throw: (Closure(string, FaultMode): (\Throwable|ErrorReply))|null}> */
    private array $armedCalls = [];

    /** @var list<string> */
    private array $calls = [];

    /** @var list<string> */
    private array $fired = [];

    /** @var list<int> */
    private array $firedAt = [];

    /**
     * Arms the next call of $operation. Arming an operation that is already
     * armed replaces the earlier fault.
     *
     * @param (Closure(string, FaultMode): (\Throwable|ErrorReply))|null $throw builds the exception, or the {@see ErrorReply} to
     *                                                                        return instead; null throws {@see InjectedFault}
     */
    public function arm(string $operation, FaultMode $mode = FaultMode::Fail, ?Closure $throw = null): void
    {
        if ($operation === '') {
            throw new InvalidArgumentException('Operation must not be empty');
        }

        $this->armed[$operation] = ['mode' => $mode, 'throw' => $throw];
    }

    /**
     * Arms one call by its position among all calls that go through
     * {@see self::around()}, counted from 0, whatever its operation is. It
     * goes before a fault armed for the operation, which then waits for the
     * next call. A position already passed never fires.
     *
     * @param (Closure(string, FaultMode): (\Throwable|ErrorReply))|null $throw builds the exception, or the {@see ErrorReply} to
     *                                                                        return instead; null throws {@see InjectedFault}
     */
    public function armCall(int $position, FaultMode $mode = FaultMode::Fail, ?Closure $throw = null): void
    {
        if ($position < 0) {
            throw new InvalidArgumentException(\sprintf('Position must not be negative, got %d', $position));
        }

        $this->armedCalls[$position] = ['mode' => $mode, 'throw' => $throw];
    }

    public function isArmed(string $operation): bool
    {
        return \array_key_exists($operation, $this->armed);
    }

    /**
     * Clears every armed fault, for the fault-free part of a run (a drain).
     */
    public function disarm(): void
    {
        $this->armed = [];
        $this->armedCalls = [];
    }

    /**
     * Runs $call, or fails it if $operation is armed.
     *
     * With {@see FaultMode::FailAfterWrite}, $call runs and its result is
     * passed to $onLostReply before the fault reaches the caller — the only place
     * the simulation learns what the caller never will (the ids a lost claim
     * took, for instance). One armed fault covers exactly the next call: if
     * $call itself throws, the fault is spent, the exception propagates as is
     * and $operation is not recorded in {@see self::fired()}; if $onLostReply
     * throws, the fault counts as fired and that exception propagates.
     *
     * A factory that gives an {@see ErrorReply} makes the call return its
     * value, whatever T is: the caller gets what a client that does not throw
     * would give it.
     *
     * @template T
     *
     * @param Closure(): T $call
     * @param (Closure(T): void)|null $onLostReply
     *
     * @return T
     */
    public function around(string $operation, Closure $call, ?Closure $onLostReply = null): mixed
    {
        $position = \count($this->calls);
        $this->calls[] = $operation;

        if (\array_key_exists($position, $this->armedCalls)) {
            $fault = $this->armedCalls[$position];
            unset($this->armedCalls[$position]);
        } elseif (\array_key_exists($operation, $this->armed)) {
            $fault = $this->armed[$operation];
            unset($this->armed[$operation]);
        } else {
            return $call();
        }

        if ($fault['mode'] === FaultMode::FailAfterWrite) {
            $result = $call();
            $this->fired[] = $operation;
            $this->firedAt[] = $position;

            if ($onLostReply instanceof \Closure) {
                $onLostReply($result);
            }
        } else {
            $this->fired[] = $operation;
            $this->firedAt[] = $position;
        }

        $failure = $fault['throw'] !== null
            ? ($fault['throw'])($operation, $fault['mode'])
            : new InjectedFault($operation, $fault['mode']);

        if ($failure instanceof ErrorReply) {
            /** @psalm-var T $reply */
            $reply = $failure->value;

            return $reply;
        }

        throw $failure;
    }

    /**
     * Operations of every call made so far, failed or not, in order.
     *
     * @return list<string>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * Positions in {@see self::calls()} whose fault has fired, in order.
     *
     * @return list<int>
     */
    public function firedAt(): array
    {
        return $this->firedAt;
    }

    /**
     * Operations whose fault has fired, in order.
     *
     * @return list<string>
     */
    public function fired(): array
    {
        return $this->fired;
    }
}
