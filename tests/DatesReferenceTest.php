<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use MysqlShim\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Compares dates in many ways and places, and looks for what MariaDB and MySQL answered: see reference/dates.php.
 */
final class DatesReferenceTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function groupProvider(): iterable
    {
        foreach (array_keys(require __DIR__ . '/reference/dates.php') as $name) {
            yield $name => [$name, true];
            yield 'translated: ' . $name => [$name, false];
        }
    }

    #[DataProvider('groupProvider')]
    public function testAnswersLikeTheServers(string $name, bool $passthrough): void
    {
        $group = (require __DIR__ . '/reference/dates.php')[$name];
        $expected = json_decode((string) file_get_contents(__DIR__ . '/reference/dates.json'), true, 512, JSON_THROW_ON_ERROR)[$name];
        self::assertCount(count($group['statements']), $expected, 'Run tests/reference/record-dates.php.');

        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'database' => 'shim_dates', 'passthrough' => $passthrough]);
        $answers = (require __DIR__ . '/reference/answers.php')(static fn (string $sql): array => $engine->query($sql)->rows, $group);

        $wrong = [];
        foreach ($group['statements'] as $i => $statement) {
            if ($expected[$i] !== null && $expected[$i] !== $answers[$i]) {
                $wrong[implode('; ', (array) $statement)] = [$expected[$i], $answers[$i]];
            }
        }
        self::assertSame([], $wrong, 'What the servers answered, and what the engine did.');
    }
}
