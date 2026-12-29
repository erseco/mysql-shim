<?php

declare(strict_types=1);

/**
 * What an audit of FacturaScripts on the engine found: the words that tell the time now. The tables and the values are made up.
 *
 * The time is never an answer of its own, which would not be the same twice: it is compared with CURDATE(), or its length is.
 */
return [
    'seed rows that take the day from a bare CURRENT_DATE' => [
        'origin' => 'A FacturaScripts plugin that inserts its seed rows with a bare CURRENT_DATE, and the other words that MySQL has for the time now',
        'steps' => [
            // Columns may have the name of one of the words, and then they are quoted.
            'CREATE TABLE fees (id INT PRIMARY KEY, name VARCHAR(30), since DATE, hour TIME, stamp DATETIME, `CURRENT_DATE` INT, `utc_date` VARCHAR(20))',
            "INSERT INTO fees (id, name, since, hour, stamp, `CURRENT_DATE`, `utc_date`) VALUES (1, 'general', CURRENT_DATE, CURRENT_TIME, CURRENT_TIMESTAMP, 7, 'UTC_DATE')",
            "INSERT INTO fees (id, name, since, hour, stamp) VALUES (2, 'reduced', UTC_DATE, UTC_TIME, UTC_TIMESTAMP), (3, 'old', '2001-02-03', '04:05:06', '2001-02-03 04:05:06')",
            "INSERT INTO fees (id, name, since, hour, stamp) VALUES (4, 'calls', CURRENT_DATE(), CURRENT_TIME(), UTC_TIMESTAMP()), (5, 'more calls', UTC_DATE(), CURTIME(), SYSDATE()),"
                . " (6, 'local', CURDATE(), UTC_TIME(), LOCALTIMESTAMP)",
            'INSERT INTO fees (id, name, since, hour, stamp) SELECT id + 10, name, CURRENT_DATE, CURRENT_TIME, UTC_TIMESTAMP FROM fees WHERE since < CURRENT_DATE',
            "INSERT INTO fees (id, name, since) SELECT 20, 'no table', UTC_DATE",
            'SELECT id, name, since = CURDATE() AS today, LENGTH(since) AS day, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp, stamp >= since AS later, `CURRENT_DATE`, `utc_date` FROM fees ORDER BY id',
            'UPDATE fees SET since = CURRENT_DATE, hour = UTC_TIME, stamp = UTC_TIMESTAMP, `CURRENT_DATE` = 8 WHERE id = 3 AND since < CURRENT_DATE',
            'UPDATE fees SET `CURRENT_DATE` = `CURRENT_DATE` + 1, since = CURRENT_DATE WHERE id = 3',
            'SELECT id, `CURRENT_DATE`, since = CURRENT_DATE AS today, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp FROM fees WHERE `CURRENT_DATE` IS NOT NULL ORDER BY id',
            'SELECT COUNT(*) AS total FROM fees WHERE since = CURRENT_DATE AND since = UTC_DATE AND since <= UTC_TIMESTAMP AND hour IS NOT NULL',
            'SELECT COUNT(*) AS total FROM fees WHERE stamp <= CURRENT_TIMESTAMP AND stamp > CURRENT_DATE - INTERVAL 1 DAY AND since < CURRENT_DATE + INTERVAL 1 DAY',
            'SELECT CURRENT_DATE = CURDATE() AS a, UTC_DATE = CURDATE() AS b, CURRENT_DATE() = UTC_DATE() AS c, LENGTH(CURRENT_TIME) AS d, LENGTH(UTC_TIME) AS e, LENGTH(CURTIME()) AS f,'
                . ' LENGTH(UTC_TIMESTAMP) AS g, LENGTH(SYSDATE()) AS h, LENGTH(LOCALTIMESTAMP) AS i, CURRENT_TIMESTAMP IS NOT NULL AS j',
            // No row, for the names of the columns.
            'SELECT CURRENT_DATE, current_time, UTC_DATE, UTC_TIME(), UTC_TIMESTAMP, CURRENT_DATE() FROM fees WHERE id = 0',
            // In a text and in a comment they are not the time.
            "SELECT 'CURRENT_DATE' AS word, `utc_date` /* CURRENT_TIME */ FROM fees WHERE id = 1 AND name <> 'UTC_TIMESTAMP'",
            'SELECT DATEDIFF(CURRENT_DATE, since) AS days, YEAR(CURRENT_DATE) = YEAR(CURDATE()) AS year, DATE(UTC_TIMESTAMP) = since AS day FROM fees WHERE id = 1',
            'DELETE FROM fees WHERE since = UTC_DATE AND id > 10',
            'SELECT COUNT(*) AS total FROM fees',
        ],
    ],
    'a column whose default is the day' => [
        'origin' => 'The same audit: the same words as the default of a column, which MySQL takes in parentheses',
        'steps' => [
            'CREATE TABLE notes (id INT PRIMARY KEY, made DATE DEFAULT (CURRENT_DATE), hour TIME DEFAULT (CURRENT_TIME), stamp DATETIME DEFAULT CURRENT_TIMESTAMP,'
                . ' utc DATETIME DEFAULT (UTC_TIMESTAMP), due DATE DEFAULT (CURRENT_DATE + INTERVAL 1 DAY))',
            'INSERT INTO notes (id) VALUES (1)',
            "INSERT INTO notes (id, made) VALUES (2, '2001-02-03')",
            'SELECT id, made = CURDATE() AS today, LENGTH(hour) AS hour, LENGTH(stamp) AS stamp, utc IS NOT NULL AS utc, DATEDIFF(due, CURDATE()) AS days FROM notes ORDER BY id',
        ],
    ],
    'what the audit found and is as it was' => [
        'origin' => 'The same audit: the drop of a column that is not there, the user of the connection, and the time now with a precision',
        'gaps' => ['drop-missing', 'current-user', 'time-precision', 'servers-disagree'],
        'steps' => [
            'CREATE TABLE taxes (id INT PRIMARY KEY, name VARCHAR(30))',
            "INSERT INTO taxes (id, name) VALUES (1, 'general')",
            'ALTER TABLE taxes DROP COLUMN nosuch',
            'SELECT id, name FROM taxes',
            'SELECT CURRENT_USER AS who',
            'SELECT CURRENT_USER() AS who',
            'SELECT LENGTH(NOW(3)) AS a, LENGTH(CURRENT_TIMESTAMP(3)) AS b, LENGTH(CURTIME(3)) AS c, LENGTH(CURRENT_TIME(3)) AS d, LENGTH(UTC_TIME(3)) AS e, LENGTH(UTC_TIMESTAMP(3)) AS f,'
                . ' LENGTH(SYSDATE(3)) AS g, LENGTH(LOCALTIMESTAMP(3)) AS h',
            // For MariaDB, LOCALTIME is a time without its day, and a default needs no parentheses.
            'SELECT LENGTH(LOCALTIME) AS a, LENGTH(LOCALTIME()) AS b',
            'CREATE TABLE plain (id INT PRIMARY KEY, made DATE DEFAULT CURRENT_DATE)',
        ],
    ],
];
