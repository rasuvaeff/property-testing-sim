<?php

declare(strict_types=1);

/**
 * Example: a reply that arrives after the client gave up.
 *
 * A toy endpoint charges a card and answers with the charge number. The first
 * request is caught in flight, the client times out on it and resends; the
 * endpoint has no idempotency, so the retry charges again. RetryingClient
 * accepts the retry's answer and ignores the late one, and EffectLedger shows
 * the double charge. In a property test the steps come from rules; here they
 * are scripted so the run is easy to follow.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Sim\EffectLedger;
use Rasuvaeff\PropertyTesting\Sim\InFlight;
use Rasuvaeff\PropertyTesting\Sim\RetryingClient;
use Rasuvaeff\PropertyTesting\Sim\SimClock;
use Rasuvaeff\PropertyTesting\Sim\Trace;

$clock = new SimClock();
$trace = new Trace();
$charged = new EffectLedger();
$inFlight = new InFlight();
$client = new RetryingClient($trace);
$charges = 0;

$charge = static function () use ($charged, &$charges): string {
    InFlight::pause();
    $charged->record('k1');

    return 'charge #' . ++$charges;
};

$inFlight->start('k1', $charge, now: $clock->seconds(), label: 'request #1');
$trace->add('request #1 in flight');

$clock->advance(15);
$abandoned = $inFlight->timeOut(0, now: $clock->seconds(), after: 10);
$trace->add('client gives up on ' . $abandoned?->label);
echo 'Client resends: ' . ($client->wants('k1', $inFlight) ? 'yes' : 'no') . "\n";

$inFlight->start('k1', $charge, now: $clock->seconds(), label: 'request #2');
$retry = $inFlight->finish(1);
$late = $inFlight->finish(0);

foreach ([$retry, $late] as $done) {
    if ($done !== null) {
        $accepted = $client->receive($done, final: true, answer: (string) $done->value);
        echo $done->call->label . ' → ' . $done->value . ($accepted ? ' (accepted)' : ' (nobody waits)') . "\n";
    }
}

echo 'Client holds: ' . json_encode(array_column($client->answers(), "answer", "key")) . "\n";
echo 'Charged twice: ' . json_encode($charged->duplicates()) . "\n";
