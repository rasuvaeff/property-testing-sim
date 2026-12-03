<?php

declare(strict_types=1);

/**
 * Example: telling a lease overrun from a preemption.
 *
 * Worker w0 is slow and runs past its lease, so w1 may take the job — that is
 * the documented cost of a short lease. If w0's late release then frees w1's
 * fresh lease and w2 takes the job too, the ledger reports a preemption: w2
 * claimed inside a lease that was still valid.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Sim\LeaseLedger;
use Rasuvaeff\PropertyTesting\Sim\SimClock;

$clock = new SimClock(startSeconds: 0);
$leases = new LeaseLedger();

$leases->grant('job-1', 'w0', now: $clock->seconds(), ttl: 300);
$clock->advance(300);

$overrun = $leases->grant('job-1', 'w1', now: $clock->seconds(), ttl: 300);
echo 'w1 takes job-1 at 300s: ' . ($overrun === null ? 'w0\'s lease had expired, no preemption' : 'preempted ' . $overrun->holder) . "\n";

$clock->advance(10);
$preempted = $leases->grant('job-1', 'w2', now: $clock->seconds(), ttl: 300);
echo 'w2 takes job-1 at 310s: ' . ($preempted === null
    ? 'no preemption'
    : \sprintf('preempted %s with %ds of its lease left', $preempted->holder, $preempted->expiresAt - $clock->seconds())) . "\n";

$moved = $clock->advanceBefore(1000, $leases->deadlines());
echo \sprintf("advanceBefore(1000) moved %ds: every held lease is still valid at %ds\n", $moved, $clock->seconds());
