<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use MysqlSqliteBridge\Engine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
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

    /**
     * "composer mutation" leaves this one out: it runs nearly all the code and it is slow, so Infection would skip most
     * of the mutants.
     */
    #[DataProvider('groupProvider')]
    #[Group('slow')]
    public function testAnswersLikeTheServers(string $name, bool $passthrough): void
    {
        self::assertAnswers($name, $passthrough, 1);
    }

    /** A few of each group, for "composer mutation". */
    public function testSomeAnswersAreLikeTheOnesOfTheServers(): void
    {
        foreach (self::groupProvider() as [$name, $passthrough]) {
            self::assertAnswers($name, $passthrough, 23);
        }
    }

    private static function assertAnswers(string $name, bool $passthrough, int $step): void
    {
        $group = (require __DIR__ . '/reference/dates.php')[$name];
        $expected = json_decode((string) file_get_contents(__DIR__ . '/reference/dates.json'), true, 512, JSON_THROW_ON_ERROR)[$name];
        self::assertCount(count($group['statements']), $expected, 'Run tests/reference/record-dates.php.');
        $group['statements'] = array_filter($group['statements'], static fn (int $i): bool => $i % $step === 0, ARRAY_FILTER_USE_KEY);

        $engine = Engine::open(':memory:', ['translator' => MYSQL_SHIM_TRANSLATOR, 'database' => 'shim_dates', 'passthrough' => $passthrough]);
        $answers = (require __DIR__ . '/reference/answers.php')(static fn (string $sql): array => $engine->query($sql)->rows, $group);

        $wrong = [];
        foreach (array_combine(array_keys($group['statements']), $answers) as $i => $answer) {
            if ($expected[$i] !== null && $expected[$i] !== $answer) {
                $wrong[implode('; ', (array) $group['statements'][$i])] = [$expected[$i], $answer];
            }
        }
        self::assertSame([], $wrong, 'What the servers answered, and what the engine did.');
    }
}
