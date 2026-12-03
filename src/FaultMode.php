<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim;

/**
 * How an armed fault fails its call.
 *
 * @api
 */
enum FaultMode: string
{
    /** The call throws before doing anything: a refused connection, a deadlock. */
    case Fail = 'fail';

    /**
     * The call does its work, then throws: the write committed and the reply
     * was lost. The case at-least-once delivery exists for.
     */
    case FailAfterWrite = 'fail after write';
}
