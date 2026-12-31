<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Sim\Tests;

use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * Runs every example in a PHP process of its own, and holds both READMEs to
 * the output they show.
 */
#[Test]
#[CoversNothing]
final class ExamplesTest
{
    #[DataProvider('exampleProvider')]
    public function runsWithoutAWord(string $example): void
    {
        [$exit, , $errors] = self::run($example);

        Assert::same($errors, '');
        Assert::same($exit, 0);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exampleProvider(): iterable
    {
        foreach (glob(__DIR__ . '/../examples/*.php') ?: [] as $file) {
            yield basename($file) => [basename($file)];
        }
    }

    #[DataProvider('exampleProvider')]
    public function isListedInTheExamplesReadme(string $example): void
    {
        Assert::true(str_contains(self::read('examples/README.md'), '| `' . $example . '` |'));
    }

    #[DataProvider('shownProvider')]
    public function printsWhatTheReadmeShows(string $readme, string $example): void
    {
        [, $output] = self::run($example);

        Assert::same(preg_match('/^php examples\/' . preg_quote($example, '/') . '\n(.*?)^```$/ms', self::read($readme), $shown), 1);
        Assert::same($output, $shown[1]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shownProvider(): iterable
    {
        foreach (['README.md', 'README.ru.md'] as $readme) {
            foreach (['fault_sweep.php', 'outbox_stranded_message.php', 'webhook_lease_overrun.php'] as $example) {
                yield $readme . ': ' . $example => [$readme, $example];
            }
        }
    }

    private static function read(string $file): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__ . '/../' . $file));
    }

    /**
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private static function run(string $example): array
    {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', __DIR__ . '/../examples/' . $example],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        \assert(\is_resource($process));
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
