<?php

declare(strict_types=1);

/**
 * Runs the statements of a group of dates.php, and gives each answer as a text: the rows without
 * the zeros at the end of a number, sorted when the statement does not say how, or "error".
 *
 * @param \Closure(string): list<list<mixed>> $query
 * @param array{setup: list<string>, statements: list<string|array{string, string}>} $group
 *
 * @return list<string>
 */
return static function (\Closure $query, array $group): array {
    foreach ($group['setup'] as $sql) {
        $query($sql);
    }
    $answers = [];
    foreach ($group['statements'] as $statement) {
        [$write, $read] = is_array($statement) ? $statement : [null, $statement];
        try {
            if ($write !== null) {
                $query('START TRANSACTION');
                $query($write);
            }
            $rows = array_map(static fn (array $row): string => implode(':', array_map(
                static fn (mixed $value): string => $value === null ? '~' : (is_numeric($value) ? (string) (float) $value : (string) $value),
                $row,
            )), $query($read));
            if (!str_contains($read, 'ORDER BY')) {
                sort($rows, SORT_STRING);
            }
            $answers[] = implode(',', $rows);
        } catch (\RuntimeException) {
            $answers[] = 'error';
        }
        if ($write !== null) {
            $query('ROLLBACK');
        }
    }

    return $answers;
};
