<?php

declare(strict_types=1);

/**
 * Example: fail every call of a dependency in turn.
 *
 * A cache decorator promises that an unavailable cache costs time, not
 * answers. The defective one catches the exception its author had in mind;
 * the sweep fails each cache call before and after its effect, and shows that
 * reads break and that a write reports an error after it was stored.
 */

require __DIR__ . '/../vendor/autoload.php';

use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;

final class Cache
{
    /** @var array<string, string> */
    private array $entries = [];

    public function __construct(private readonly Faults $faults) {}

    public function get(string $key): ?string
    {
        return $this->faults->around('cache.get', fn(): ?string => $this->entries[$key] ?? null);
    }

    public function set(string $key, string $value): void
    {
        $this->faults->around('cache.set', function () use ($key, $value): void {
            $this->entries[$key] = $value;
        });
    }

    public function delete(string $key): void
    {
        $this->faults->around('cache.delete', function () use ($key): void {
            unset($this->entries[$key]);
        });
    }
}

final class CachedSettings
{
    /** @var array<string, string> */
    public array $stored = ['currency' => 'USD'];

    /** @param class-string<\Throwable> $tolerated */
    public function __construct(private readonly Cache $cache, private readonly string $tolerated) {}

    public function read(string $key): string
    {
        $value = $this->tolerate(fn(): ?string => $this->cache->get($key)) ?? $this->stored[$key];
        $this->tolerate(fn() => $this->cache->set($key, $value));

        return $value;
    }

    public function write(string $key, string $value): void
    {
        $this->stored[$key] = $value;
        $this->tolerate(fn() => $this->cache->delete($key));
    }

    private function tolerate(Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $e) {
            return $e instanceof $this->tolerated ? null : throw $e;
        }
    }
}

foreach (['Bad key only: ' => InvalidArgumentException::class, 'Any failure:  ' => Throwable::class] as $label => $tolerated) {
    try {
        $report = (new FaultSweep())->run(static function (Faults $faults) use ($tolerated): void {
            $settings = new CachedSettings(new Cache($faults), $tolerated);

            if ($settings->read('currency') !== 'USD') {
                throw new SimulationViolation('wrong value');
            }

            $settings->write('currency', 'EUR');

            if ($settings->stored['currency'] !== 'EUR') {
                throw new SimulationViolation('the write is lost');
            }
        });

        echo $label . $report->cases . ' cases passed: ' . implode(', ', $report->operations) . "\n";
    } catch (SimulationViolation $violation) {
        echo $label . $violation->getMessage() . "\n";
    }
}
