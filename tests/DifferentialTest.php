<?php

declare(strict_types=1);

namespace MysqlSqliteBridge\Tests;

use Doctrine\DBAL\ParameterType;
use MysqlSqliteBridge\Doctrine\Dbal2;
use MysqlSqliteBridge\Engine;
use MysqlSqliteBridge\Mysqli\Connection;
use MysqlSqliteBridge\Numbers;
use MysqlSqliteBridge\ParameterBinder;
use MysqlSqliteBridge\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/differential/harness.php';
require_once __DIR__ . '/differential/report.php';

/**
 * Compares the engine with what MySQL and MariaDB answered to the statements of the Playgrounds: see
 * differential/README.md. A difference that differential/baseline.json does not tell fails, and so does one
 * that it tells and is no longer there. differential/collations.json is the same for an engine that was opened with
 * "mysql_collations".
 */
final class DifferentialTest extends TestCase
{
    private const HOW = 'If the change is meant, run "php tests/differential/baseline.php --write" and read what it changes in baseline.json and BASELINE.md.';

    /** @return iterable<string, array{string, array{base: string, origin: string, gaps: list<string>, mode: string, steps: list<string|array{string, list<int|string>}>}}> */
    public static function scenarioProvider(): iterable
    {
        foreach (Differential\scenarios() as $name => $scenario) {
            yield $name => [$name, $scenario];
        }
    }

    /** @param array{base: string, origin: string, gaps: list<string>, mode: string, steps: list<string|array{string, list<int|string>}>} $scenario */
    #[DataProvider('scenarioProvider')]
    public function testDiffersFromTheServersOnlyWhereTheBaselineTells(string $name, array $scenario): void
    {
        $recorded = [];
        foreach (Differential\recorded() as $server => $answers) {
            self::assertArrayHasKey($name, $answers['scenarios'], 'Record the scenario with tests/differential/record.php on ' . Differential\SERVERS[$server] . '.');
            self::assertCount(count($scenario['steps']), $answers['scenarios'][$name], 'The scenario changed after ' . Differential\SERVERS[$server] . ' answered it: record it again.');
            $recorded[$server] = $answers['scenarios'][$name];
        }
        foreach (Differential\BASELINES as $file => $options) {
            // Through JSON, as the baseline is read.
            $found = json_decode(json_encode(Differential\mismatches($scenario, $recorded, $options), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(self::baseline($file)[$name] ?? [], $found, $file . ': ' . self::HOW);
        }
    }

    /**
     * The applications do not call the engine: Moodle and FacturaScripts read texts from the mysqli adapter, and
     * Omeka S the values of the Doctrine one. Both give what the engine gives.
     *
     * @param array{base: string, origin: string, gaps: list<string>, mode: string, steps: list<string|array{string, list<int|string>}>} $scenario
     */
    #[DataProvider('scenarioProvider')]
    public function testTheAdaptersAnswerLikeTheEngine(string $name, array $scenario): void
    {
        foreach ([true, false] as $passthrough) {
            $engine = Differential\onEngine($scenario, $passthrough, static fn (Engine $engine): Engine => $engine, static function (Engine $engine, string $sql, array $params): array {
                try {
                    $result = $engine->query($params === [] ? $sql : ParameterBinder::bind($sql, $params));
                } catch (QueryException $e) {
                    return ['error' => $e->errno, 'state' => $e->sqlState];
                }

                return $result->hasRows ? ['rows' => $result->rows, 'computed' => $result->computed] : ['affected' => $result->affectedRows, 'id' => $result->insertId];
            });

            $mysqli = Differential\onEngine($scenario, $passthrough, static fn (Engine $engine): Connection => new Connection($engine, '8.4.0'), static function (Connection $connection, string $sql, array $params): array {
                $result = $connection->query($params === [] ? $sql : ParameterBinder::bind($sql, $params));
                if (is_bool($result)) {
                    return $result ? ['affected' => $connection->affected_rows, 'id' => $connection->insert_id] : ['error' => $connection->errno, 'state' => $connection->sqlstate];
                }

                return ['rows' => $result->fetch_all()];
            });
            self::assertSame(array_map(self::asTexts(...), $engine), $mysqli, 'The mysqli adapter, ' . ($passthrough ? 'direct' : 'translated'));

            $doctrine = Differential\onEngine($scenario, $passthrough, static fn (Engine $engine): Dbal2\Connection => new Dbal2\Connection($engine), static function (Dbal2\Connection $connection, string $sql, array $params): array {
                try {
                    $statement = $connection->prepare($sql);
                    foreach ($params as $i => $value) {
                        $statement->bindValue($i + 1, $value, is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
                    }
                    $statement->execute();
                } catch (Dbal2\Exception $e) {
                    return ['error' => $e->getErrorCode(), 'state' => $e->getSQLState()];
                }

                return $statement->columnCount() > 0 ? ['rows' => $statement->fetchAllNumeric()] : ['affected' => $statement->rowCount(), 'id' => (int) $connection->lastInsertId()];
            });
            self::assertSame(array_map(static fn (array $answer): array => array_diff_key($answer, ['computed' => true]), $engine), $doctrine, 'The Doctrine adapter, ' . ($passthrough ? 'direct' : 'translated'));
        }
    }

    public function testBothServersAnsweredTheScenariosThereAre(): void
    {
        foreach (Differential\recorded() as $server => $answers) {
            self::assertSame(array_keys(Differential\scenarios()), array_keys($answers['scenarios']), 'Record ' . Differential\SERVERS[$server] . ' again with tests/differential/record.php.');
        }
        foreach (array_keys(Differential\BASELINES) as $file) {
            self::assertSame([], array_diff_key(self::baseline($file), Differential\scenarios()), $file . ' tells of scenarios that are gone. ' . self::HOW);
        }
    }

    public function testEveryDifferenceHasAReason(): void
    {
        $gaps = require __DIR__ . '/differential/gaps.php';
        $used = [];
        foreach (Differential\scenarios() as $scenario) {
            $differs = array_filter(array_keys(self::baseline()), static fn (string $name): bool => Differential\scenarios()[$name]['base'] === $scenario['base']) !== [];
            self::assertSame($differs, $scenario['gaps'] !== [], '"' . $scenario['base'] . '" names the reasons of gaps.php for its differences, and none when it has no difference.');
            self::assertSame([], array_diff($scenario['gaps'], array_keys($gaps)), '"' . $scenario['base'] . '" names a reason that gaps.php does not have.');
            $used += array_flip($scenario['gaps']);
        }
        self::assertSame([], array_values(array_diff(array_keys($gaps), array_keys($used))), 'gaps.php has reasons that no scenario shows any more.');
    }

    public function testTheReportIsTheOneOfTheBaseline(): void
    {
        self::assertSame(Differential\report(self::baseline(), Differential\recorded(), self::baseline('collations.json')), file_get_contents(__DIR__ . '/differential/BASELINE.md'), self::HOW);
    }

    /**
     * What the mysqli adapter makes of the values of the engine: see Connection::run().
     *
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private static function asTexts(array $answer): array
    {
        if (!isset($answer['rows'])) {
            return $answer;
        }
        foreach ($answer['rows'] as $r => $row) {
            foreach ($row as $i => $value) {
                if ($value !== null) {
                    $answer['rows'][$r][$i] = is_float($value) ? Numbers::text($value, !($answer['computed'][$i] ?? true)) : (string) $value;
                }
            }
        }

        return ['rows' => $answer['rows']];
    }

    /** @return array<string, array<int, array<string, array<string, array{is: mixed, unlike: list<string>}>>>> */
    private static function baseline(string $file = 'baseline.json'): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/differential/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }
}
