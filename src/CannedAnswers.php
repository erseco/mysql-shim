<?php

declare(strict_types=1);

namespace MysqlSqliteBridge;

/**
 * Answers the questions a single-user, in-process database can answer without
 * running anything: server variables and isolation levels.
 */
final class CannedAnswers
{
    /** The tables of information_schema that are always empty here, and their columns. */
    private const EMPTY_TABLES = [
        'events' => 'EVENT_CATALOG EVENT_SCHEMA EVENT_NAME DEFINER TIME_ZONE EVENT_BODY EVENT_DEFINITION EVENT_TYPE EXECUTE_AT'
            . ' INTERVAL_VALUE INTERVAL_FIELD SQL_MODE STARTS ENDS STATUS ON_COMPLETION CREATED LAST_ALTERED LAST_EXECUTED'
            . ' EVENT_COMMENT ORIGINATOR CHARACTER_SET_CLIENT COLLATION_CONNECTION DATABASE_COLLATION',
        'parameters' => 'SPECIFIC_CATALOG SPECIFIC_SCHEMA SPECIFIC_NAME ORDINAL_POSITION PARAMETER_MODE PARAMETER_NAME DATA_TYPE'
            . ' CHARACTER_MAXIMUM_LENGTH CHARACTER_OCTET_LENGTH NUMERIC_PRECISION NUMERIC_SCALE DATETIME_PRECISION'
            . ' CHARACTER_SET_NAME COLLATION_NAME DTD_IDENTIFIER ROUTINE_TYPE',
        'routines' => 'SPECIFIC_NAME ROUTINE_CATALOG ROUTINE_SCHEMA ROUTINE_NAME ROUTINE_TYPE DATA_TYPE CHARACTER_MAXIMUM_LENGTH'
            . ' CHARACTER_OCTET_LENGTH NUMERIC_PRECISION NUMERIC_SCALE DATETIME_PRECISION CHARACTER_SET_NAME COLLATION_NAME'
            . ' DTD_IDENTIFIER ROUTINE_BODY ROUTINE_DEFINITION EXTERNAL_NAME EXTERNAL_LANGUAGE PARAMETER_STYLE IS_DETERMINISTIC'
            . ' SQL_DATA_ACCESS SQL_PATH SECURITY_TYPE CREATED LAST_ALTERED SQL_MODE ROUTINE_COMMENT DEFINER CHARACTER_SET_CLIENT'
            . ' COLLATION_CONNECTION DATABASE_COLLATION',
        'triggers' => 'TRIGGER_CATALOG TRIGGER_SCHEMA TRIGGER_NAME EVENT_MANIPULATION EVENT_OBJECT_CATALOG EVENT_OBJECT_SCHEMA'
            . ' EVENT_OBJECT_TABLE ACTION_ORDER ACTION_CONDITION ACTION_STATEMENT ACTION_ORIENTATION ACTION_TIMING'
            . ' ACTION_REFERENCE_OLD_TABLE ACTION_REFERENCE_NEW_TABLE ACTION_REFERENCE_OLD_ROW ACTION_REFERENCE_NEW_ROW CREATED'
            . ' SQL_MODE DEFINER CHARACTER_SET_CLIENT COLLATION_CONNECTION DATABASE_COLLATION',
        'views' => 'TABLE_CATALOG TABLE_SCHEMA TABLE_NAME VIEW_DEFINITION CHECK_OPTION IS_UPDATABLE DEFINER SECURITY_TYPE'
            . ' CHARACTER_SET_CLIENT COLLATION_CONNECTION',
    ];

    /** The SHOW statements that have nothing to show, and their columns. */
    private const EMPTY_LISTS = [
        '(?:FULL\s+)?TRIGGERS' => ['Trigger', 'Event', 'Table', 'Statement', 'Timing', 'Created', 'sql_mode', 'Definer',
            'character_set_client', 'collation_connection', 'Database Collation'],
        'EVENTS' => ['Db', 'Name', 'Definer', 'Time zone', 'Type', 'Execute at', 'Interval value', 'Interval field', 'Starts', 'Ends',
            'Status', 'Originator', 'character_set_client', 'collation_connection', 'Database Collation'],
        '(?:PROCEDURE|FUNCTION)\s+STATUS' => ['Db', 'Name', 'Type', 'Definer', 'Modified', 'Created', 'Security_type', 'Comment',
            'character_set_client', 'collation_connection', 'Database Collation'],
        '(?:(?:GLOBAL|SESSION)\s+)?STATUS' => ['Variable_name', 'Value'],
        '(?:WARNINGS|ERRORS)' => ['Level', 'Code', 'Message'],
    ];

    /** What FullText does, for an application that leaves out of a search what the index does not have, as Moodle. */
    private const SEARCH = ['innodb_ft_min_token_size' => 3, 'innodb_ft_max_token_size' => 84, 'innodb_ft_enable_stopword' => 1];

    /** One system variable and its optional alias, up to the comma or the end of the statement. */
    private const VARIABLE = '(@@(?:(SESSION|LOCAL|GLOBAL)\.)?([A-Za-z0-9_]+))(?:\s+(?:AS\s+)?(`?)([A-Za-z0-9_]+)\4)?\s*(,|(?:;\s*)?$)';

    /** @var array<string, string> */
    private array $variables = [];

    /** @param array<string, string|int> $variables Server variables, by name. */
    public function __construct(array $variables = [])
    {
        foreach ($variables as $name => $value) {
            $this->variables[strtolower($name)] = (string) $value;
        }
    }

    public function answer(string $sql, ScannedSql $scan): ?Result
    {
        $skeleton = $scan->skeleton;

        if (preg_match('~^\s*SELECT\s+' . self::VARIABLE . '~i', $skeleton, $match) === 1) {
            $columns = $values = [];
            $offset = 0;
            do {
                $name = strtolower($match[3]);
                $value = $this->variables[$name] ?? self::SEARCH[$name] ?? null;
                if ($value === null) {
                    return null;
                }
                if ($match[2] !== '' && strcasecmp($match[2], 'GLOBAL') !== 0
                    && in_array($name, ['innodb_ft_min_token_size', 'innodb_ft_max_token_size'], true)) {
                    throw new QueryException("Variable '$name' is a GLOBAL variable", 'HY000', 1238);
                }
                $columns[] = $match[5] !== '' ? $match[5] : $match[1];
                $values[] = $value;
                if ($match[6] !== ',') {
                    return Result::rows($columns, [$values]);
                }
                $offset += strlen($match[0]);
            } while (preg_match('~\G\s*' . self::VARIABLE . '~i', $skeleton, $match, 0, $offset) === 1);

            return null;
        }

        if (preg_match('~^\s*(?:SHOW\s|(?<transaction>SET)\s+(?:(?:SESSION|GLOBAL)\s+)?TRANSACTION\s)~i', $skeleton, $statement) !== 1) {
            return null;
        }
        // There is one connection, so there is nothing to isolate from.
        if (isset($statement['transaction'])) {
            return Result::done();
        }

        if (
            preg_match('~^\s*SHOW\s+(?:(?:SESSION|GLOBAL)\s+)?VARIABLES\s+LIKE\s*\?\s*;?\s*$~i', $skeleton) === 1
        ) {
            $name = strtolower(str_replace('\\', '', $scan->literals[0]));
            $value = $this->variables[$name] ?? self::SEARCH[$name] ?? null;

            return $value === null ? null : Result::rows(['Variable_name', 'Value'], [[$name, $value === 1 ? 'ON' : (string) $value]]);
        }

        foreach (self::EMPTY_LISTS as $what => $columns) {
            if (preg_match('~^\s*SHOW\s+' . $what . '\b~i', $skeleton) === 1) {
                return Result::rows($columns, []);
            }
        }

        return null;
    }

    /**
     * A table of information_schema about views, triggers, routines or events, which cannot be created here.
     *
     * @return string|null A subquery without rows, or null for any other table.
     */
    public static function emptyTable(string $name): ?string
    {
        if (!isset(self::EMPTY_TABLES[$name])) {
            return null;
        }

        return '(SELECT NULL AS ' . str_replace(' ', ', NULL AS ', self::EMPTY_TABLES[$name]) . ' WHERE 0)';
    }
}
