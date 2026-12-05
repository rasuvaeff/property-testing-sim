<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Rasuvaeff\PropertyTesting\Sim\Completion;
use Rasuvaeff\PropertyTesting\Sim\InFlight;
use Rasuvaeff\PropertyTesting\Sim\InFlightCall;
use Rasuvaeff\PropertyTesting\Sim\RetryingClient;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\PropertyTesting\Sim\Trace;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(RetryingClient::class)]
final class RetryingClientTest
{
    public function aFinalAnswerIsAcceptedOnceAndStopsTheResends(): void
    {
        $client = new RetryingClient(new Trace());

        Assert::true($client->wants('k1', new InFlight()));
        Assert::true($client->receive($this->reply('k1'), final: true, answer: 'charge #1'));

        Assert::false($client->wants('k1', new InFlight()));
        Assert::true($client->isAnswered('k1'));
        Assert::same($client->answers(), [['key' => 'k1', 'answer' => 'charge #1']]);
        Assert::same($client->unanswered(['k1', 'k2']), ['k2']);
    }

    public function aRetryableOrUnawaitedReplyIsNotAnAnswer(): void
    {
        $client = new RetryingClient(new Trace());

        Assert::false($client->receive($this->reply('k1'), final: false, answer: '503'));
        Assert::false($client->receive($this->reply('k1', awaited: false), final: true, answer: 'charge #1'));

        Assert::false($client->isAnswered('k1'));
        Assert::same($client->answers(), []);
    }

    public function theClientDoesNotResendWhileItWaitsForACallInFlight(): void
    {
        $client = new RetryingClient(new Trace());
        $inFlight = new InFlight();
        $inFlight->start('k1', static fn() => InFlight::pause(), now: 0);

        Assert::false($client->wants('k1', $inFlight));
        Assert::true($client->wants('k2', $inFlight));

        $inFlight->timeOut(0, now: 30, after: 10);
        Assert::true($client->wants('k1', $inFlight));
    }

    public function theSameFinalAnswerAgainIsFine(): void
    {
        $client = new RetryingClient(new Trace());
        $client->receive($this->reply('k1'), final: true, answer: 'charge #1');

        Assert::true($client->receive($this->reply('k1'), final: true, answer: 'charge #1'));
    }

    public function aDifferentFinalAnswerIsAViolationWithTheTrace(): void
    {
        $trace = new Trace();
        $trace->add('send k1');
        $client = new RetryingClient($trace);
        $client->receive($this->reply('k1'), final: true, answer: 'charge #1');

        Expect::exception(SimulationViolation::class)->withMessage('Client k1 got "charge #2" after "charge #1"; trace: send k1');

        $client->receive($this->reply('k1'), final: true, answer: 'charge #2');
    }

    public function aNumericKeyStaysAString(): void
    {
        $client = new RetryingClient(new Trace());
        $client->receive($this->reply('7'), final: true, answer: 'a');

        Assert::true($client->isAnswered('7'));
        Assert::false($client->isAnswered('07'));
        Assert::same($client->answers(), [['key' => '7', 'answer' => 'a']]);
        Assert::same($client->unanswered(['7', '07']), ['07']);
    }

    private function reply(string $key, bool $awaited = true): Completion
    {
        \assert($key !== '');

        return new Completion(
            call: new InFlightCall(key: $key, label: $key, owner: null, startedAt: 0, awaited: $awaited),
            value: null,
            error: null,
        );
    }
}
