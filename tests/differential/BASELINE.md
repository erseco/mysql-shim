# How the engine differs from the servers in the scenarios of the Playgrounds

`php tests/differential/baseline.php --write` wrote this from `cases/`, `answers/` and the engine. Do not edit it:
`README.md` tells how it is made and what each part of an answer is.

The answers are those of MySQL 8.4 (8.4.13) and MariaDB 11.8 (11.8.10-MariaDB-ubu2404). Of 2368 statements in 128 scenarios, the engine answers 469 in another way than at least one of the two, in 84 scenarios. It answers every other one as both do, with and without its direct path.

## By reason

| Reason | Scenarios | Told in `docs/known-differences.md` |
| --- | ---: | --- |
| <a id="unicode-equality"></a>`=`, `<>`, `IN`, `GROUP BY`, `DISTINCT`, `UNION` and unique keys take two texts for the same one only when they differ in the case of ASCII letters | 20 | Under "`LIKE` and `ORDER BY` ignore the case and the accents" |
| <a id="letter-order"></a>`<`, `>`, `BETWEEN`, `MIN()` and `MAX()` put a letter with an accent, or one such as `ø`, after `z` | 1 | Under "With the option `mysql_collations`" |
| <a id="trailing-spaces"></a>Spaces at the end of a text count in a comparison and in a unique key | 10 | Under "Trailing spaces count" |
| <a id="column-limits"></a>The range of a number is not enforced on a write, nor the bytes of a `TEXT` or a `BLOB`, nor a text after a NUL character, and an `ALTER TABLE` to fewer decimals does not round the rows | 2 | Under "The range of a number is not enforced when it is written" |
| <a id="copied-text"></a>MySQL answers 1265, and not 1406, to a text that it copies from a column, or from the temporary table of a query, into a shorter column, also when only the spaces at its end do not fit. MariaDB answers as for any other text, and so does the engine | 1 | Under "MySQL, and not MariaDB, answers 1265 and not 1406" |
| <a id="cut-then-read"></a>When the mode is not strict and an `UPDATE` cuts a text to its column, the assignments after it read the whole text | 1 | Under "When the mode is not strict and an `UPDATE` cuts a text" |
| <a id="number-as-text"></a>A number with decimals or an exponent that is written into a text column is measured, and kept, as SQLite writes it | 1 | Under "A text that is longer than its" |
| <a id="check-constraint-error"></a>A row that breaks a `CHECK` constraint is error 19 with SQLSTATE 23000, which are the ones of SQLite. MySQL answers 3819 with HY000, and MariaDB 4025 with 23000 | 1 | Under "A row that breaks a `CHECK` constraint" |
| <a id="new-check-unseen"></a>An `ALTER TABLE` that cuts a text, when the mode is not strict, and adds a `CHECK` constraint in the same statement does not look at the rows for the new constraint | 1 | Under "An `ALTER TABLE` that makes a column smaller" |
| <a id="spatial-functions"></a>The spatial functions that measure or build geometries, such as `ST_Distance()`, `ST_Contains()` and `ST_Collect()`, are errors, and so are `ST_Buffer()` of anything but a point and, with a reference system other than 0, both it and `ST_Intersects()` | 6 | Under "These fail with an error" |
| <a id="fulltext-prefix"></a>A word with `*` counts the first, in alphabetical order, of the words of a row that start like it, and it is also found in a search that has a phrase | 1 | Under "`MATCH … AGAINST` searches and ranks as InnoDB does" |
| <a id="fulltext-deleted-rows"></a>The weight of a word comes from the rows that have it now: InnoDB also counts a row that was deleted, and one as it was before an `UPDATE`, unless the search is one word | 1 | Under "`MATCH … AGAINST` searches and ranks as InnoDB does" |
| <a id="fulltext-first-rows"></a>A boolean search with a `LIMIT` and no order gives the best rows, as MariaDB does. MySQL sorts the first rows that its index gives | 1 | Under "`MATCH … AGAINST` searches and ranks as InnoDB does" |
| <a id="fulltext-unsupported"></a>`WITH QUERY EXPANSION`, and a distance after a phrase of a boolean search, are errors | 1 | Under "`MATCH … AGAINST` searches and ranks as InnoDB does" |
| <a id="decimal-display"></a>A `DECIMAL` has no zeros of its scale when it becomes a text inside the statement, as in `CONCAT()`, `CAST(… AS CHAR)` and `GROUP_CONCAT()`; with more than 15 digits it is the number that SQLite keeps; `IF()` and `CASE` show every row with their longest scale, as MariaDB does; next to a text in `IFNULL()`, `IF()`, `CASE` or a `UNION`, and as a subquery in a calculation, it is a number; and with `ANSI_QUOTES` or an executable comment it is a number without its scale | 3 | Under "A `DECIMAL` is read with the digits of its scale" |
| <a id="result-types"></a>A `DECIMAL` without digits after the point, and what the servers compute as one, such as the `SUM()` of integers and `ROUND(x)`, is a number in PHP and not a text | 3 | Under "A `DECIMAL` is read with the digits of its scale" |
| <a id="affected-rows"></a>An `UPDATE` counts the rows it matched, also the ones it left as they were, when a new value may not be the same if it is worked out twice, and with `ORDER BY`, `LIMIT`, `IGNORE`, an alias, a column given twice, a `BLOB`, the spaces that a `CHAR` drops, and a date, a time or a year that is given anything but `NULL` or a literal in the form of its type | 2 | Under "Affected rows are the rows that changed" |
| <a id="upsert-affected-rows"></a>`ON DUPLICATE KEY UPDATE` counts 2, and gives its id, for a row that it leaves as it was, when a new value may not be the same if it is worked out twice | 1 | Under "Affected rows are the rows that changed" |
| <a id="replace-affected-rows"></a>`REPLACE` counts 1 for each row that it writes, and not the rows that it deletes too | 3 | Under "Affected rows are the rows that changed" |
| <a id="alter-affected-rows"></a>An `ALTER TABLE` that rewrites a table counts no rows | 10 | No |
| <a id="insert-id"></a>`LAST_INSERT_ID()` keeps its value after an `INSERT` of several rows that fails, or whose first row brings an id that is not a plain number, and it may be the id of another row after an `INSERT IGNORE` of which some rows bring their own | 2 | Under "The id of an `INSERT` is the first one that it generated" |
| <a id="refused-row-id"></a>A row that a unique key refuses takes no `AUTO_INCREMENT` id, and the next row gets the one that the servers skip | 9 | Under "A row that a unique key refuses" |
| <a id="upsert-insert-id"></a>`ON DUPLICATE KEY UPDATE` gives no id for the row when it gives the `AUTO_INCREMENT` column a value that is built from another assignment | 1 | Under "`ON DUPLICATE KEY UPDATE` that updates a row leaves an `insert_id` of 0" |
| <a id="unused-ids"></a>The ids that are taken and not used are not the same ones, so the next id may be another number: the servers lose some after rows that bring their own id and keep the ones of a `ROLLBACK`, and the engine loses the one of a row that is ignored or updated | 4 | Under "The id of an `INSERT` is the first one that it generated" |
| <a id="text-functions"></a>`STRCMP()`, `FIELD()`, `MIN()` and `MAX()` of a text, and a `LIKE` between two literals on the direct path, compare byte by byte | 4 | No |
| <a id="servers-disagree"></a>MySQL and MariaDB do not give the same answer, and the engine gives the one of MySQL | 24 | No |
| <a id="warnings"></a>`SHOW WARNINGS` never has rows | 3 | No |
| <a id="drop-missing"></a>`ALTER TABLE … DROP COLUMN` of a column that the table does not have is not an error | 1 | Under "`ADD COLUMN … AFTER` and `FIRST` put the column at the end" |
| <a id="current-user"></a>`CURRENT_USER` is an error, with and without parentheses: the engine has no users | 1 | Under "`GROUP BY … WITH ROLLUP` is refused" |
| <a id="time-precision"></a>The time now has no fraction of a second, also when one is asked for, as in `NOW(3)` | 1 | Under "`DATETIME`, `TIMESTAMP` and `TIME` columns do not keep the fraction of a second" |
| <a id="missing-parent-table"></a>A foreign key to a table that does not exist is taken, in `CREATE TABLE` and in `ALTER TABLE`. Until that table is there, a row for the table with the key is error 1146, also when the key is `NULL` | 1 | Under "A foreign key to a table that does not exist" |
| <a id="session-variables"></a>A system variable that the engine does not keep is `NULL` until a `SET` gives it a value, as `@@autocommit`, `@@time_zone` and `@@collation_connection` are, and so is one that no server has, which is error 1193 there, also in a `SET` | 1 | Under "A system variable that the library does not keep" |
| <a id="show-create-table"></a>`SHOW CREATE TABLE` writes a `SPATIAL KEY` with a length, and before the keys that were declared before it. Like MariaDB, and unlike MySQL, it leaves out the collation of a text column that has the one of its table | 1 | Under "`SHOW CREATE TABLE` writes a `SPATIAL KEY`" |
| <a id="decimal-digits"></a>A `DECIMAL` is a `REAL` of SQLite, which has 15 digits: a longer number is read, compared and added as the nearest one that fits | 1 | Under "A `DECIMAL` is read with the digits of its scale" |
| <a id="letters-order"></a>`ORDER BY` puts a letter that is not another one with an accent, such as `ß`, `œ`, `æ`, `đ`, `ł` and `ø`, after the `z`, and `utf8mb4_unicode_ci` puts it with `ss`, `oe`, `ae`, `d`, `l` and `o` | 1 | Under "A letter that is not another one with an accent" |
| <a id="accents-by-name"></a>`ORDER BY` minds the accents when its name is also an alias of the statement, or comes after an operator that is a word, such as `BINARY`; `LIKE` ignores them with any `COLLATE` but a `_bin` one, and shows `mysql_fold()` in the name of its column | 1 | Under "`ORDER BY` minds the accents when the name that it sorts by is also an alias" |
| <a id="autocommit-transaction"></a>With `SET autocommit = 0` a transaction is open after the next statement, whatever it does. For the servers it opens with the first one that reads or writes a table | 1 | Under "`autocommit(false)` of the global `mysqli` class does nothing" |

## Where MySQL and MariaDB do not agree

The engine can be like one of them at most. Each has its own file in `answers/`.

| Scenario | Statement | Part | MySQL 8.4 | MariaDB 11.8 |
| --- | --- | --- | --- | --- |
| audit: a time and an interval of days | 2 <code>SELECT id, start + INTERVAL 1 DAY = CONCAT(CURDATE() + INTERVAL 1 DAY,…</code> | rows | <code>&#91;&#91;"1","1","1"],&#91;"2",null,null]]</code> | <code>&#91;&#91;"1","0",null],&#91;"2",null,null]]</code> |
| audit: what the audit found and is as it was | 7 <code>SELECT LENGTH(LOCALTIME) AS a, LENGTH(LOCALTIME()) AS b</code> | rows | <code>&#91;&#91;"19","19"]]</code> | <code>&#91;&#91;"8","8"]]</code> |
| audit: what the audit found and is as it was | 8 <code>CREATE TABLE plain (id INT PRIMARY KEY, made DATE DEFAULT CURRENT&#95;DATE…</code> | answer | error 1064 (42000) | 0 affected, id 0 |
| audit: a foreign key to a table that is made later | 0 <code>CREATE TABLE order&#95;lines (id INT PRIMARY KEY, order&#95;id INT, CONSTRAINT…</code> | error | <code>1824</code> | <code>1005</code> |
| audit: a foreign key to a table that is made later | 14 <code>ALTER TABLE authors ADD COLUMN editor&#95;id INT, ADD CONSTRAINT authors&#95;e…</code> | error | <code>1824</code> | <code>1005</code> |
| audit: what a session answers about its variables | 2 <code>SELECT @@collation&#95;connection AS collation</code> | rows | <code>&#91;&#91;"utf8mb4&#95;general&#95;ci"]]</code> | <code>&#91;&#91;"utf8mb4&#95;uca1400&#95;ai&#95;ci"]]</code> |
| audit: how SHOW CREATE TABLE writes a spatial index and a text column | 1 <code>SHOW CREATE TABLE shapes</code> | rows | <code>&#91;&#91;"shapes","CREATE TABLE &#96;shapes&#96; (\n &#96;id&#96; int NOT NULL AUTO&#95;INCREMENT,\n &#96;owner&#95;id&#96; int NOT NULL,\n &#96;shape&#96; geometry NOT NULL,\n PRIMARY KEY (&#96;id&#96;),\…</code> | <code>&#91;&#91;"shapes","CREATE TABLE &#96;shapes&#96; (\n &#96;id&#96; int(11) NOT NULL AUTO&#95;INCREMENT,\n &#96;owner&#95;id&#96; int(11) NOT NULL,\n &#96;shape&#96; geometry NOT NULL,\n PRIMARY KEY …</code> |
| audit: how SHOW CREATE TABLE writes a spatial index and a text column | 3 <code>SHOW CREATE TABLE labels</code> | rows | <code>&#91;&#91;"labels","CREATE TABLE &#96;labels&#96; (\n &#96;code&#96; varchar(20) COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL,\n &#96;label&#96; varchar(255) COLLATE utf8mb4&#95;unicode&#95;ci DEFAUL…</code> | <code>&#91;&#91;"labels","CREATE TABLE &#96;labels&#96; (\n &#96;code&#96; varchar(20) NOT NULL,\n &#96;label&#96; varchar(255) DEFAULT NULL,\n &#96;exact&#96; varchar(20) CHARACTER SET utf8mb4 CO…</code> |
| audit: what measures a geometry or builds one, asked one by one | 2 <code>SELECT id, ST&#95;Length(shape) AS length FROM shapes ORDER BY id</code> | rows | <code>&#91;&#91;"1",null],&#91;"2","5"],&#91;"3",null]]</code> | <code>&#91;&#91;"1","0"],&#91;"2","5"],&#91;"3",null]]</code> |
| audit: what measures a geometry or builds one, asked one by one | 4 <code>SELECT ST&#95;Area(shape) AS area FROM shapes WHERE id = 1</code> | answer | error 3516 (22S01) | <code>&#91;&#91;"0"]]</code> |
| audit: what measures a geometry or builds one, asked one by one | 7 <code>SELECT ST&#95;AsGeoJSON(shape) AS json FROM shapes WHERE id = 1</code> | rows | <code>&#91;&#91;"{\"type\": \"Point\", \"coordinates\": &#91;1.0, 2.0]}"]]</code> | <code>&#91;&#91;"{\"type\": \"Point\", \"coordinates\": &#91;1, 2]}"]]</code> |
| audit: what measures a geometry or builds one, asked one by one | 8 <code>SELECT ST&#95;AsText(ST&#95;ConvexHull(shape)) AS hull FROM shapes WHERE id = …</code> | rows | <code>&#91;&#91;"POLYGON((0 0,4 0,4 4,0 4,0 0))"]]</code> | <code>&#91;&#91;"POLYGON((0 0,0 4,4 4,4 0,0 0))"]]</code> |
| audit: a distance and a box on the globe, with the latitude first and the longitude first | 6 <code>SELECT ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(1 1)', 4326), ST&#95;Geom…</code> | error | <code>3618</code> | <code>3034</code> |
| audit: a distance and a box on the globe, with the latitude first and the longitude first | 6 <code>SELECT ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(1 1)', 4326), ST&#95;Geom…</code> | state | <code>"22S00"</code> | <code>"HY000"</code> |
| facturascripts: the totals of an invoice | 10 <code>SELECT ROUND(pvptotal &#42; iva / 100, 2) AS cuota, ROUND(cantidad &#42; pvpun…</code> | rows | <code>&#91;&#91;"11.33","53.973"],&#91;"0.12","1.23457"],&#91;"-0.6","-15"],&#91;"0.02","0.1"],&#91;"0.04","0.2"]]</code> | <code>&#91;&#91;"11.33","53.97300"],&#91;"0.12","1.23457"],&#91;"-0.60","-15.00000"],&#91;"0.02","0.10000"],&#91;"0.04","0.20000"]]</code> |
| facturascripts: amounts in DECIMAL columns keep their scale | 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cade…</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.00 …</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0.00"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.…</code> |
| fulltext: a boolean search and its operators | 57 <code>SELECT id, ROUND(MATCH (title, body) AGAINST (? IN BOOLEAN MODE), 4) A…</code> | rows | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"2","0.3999"],&#91;"7","0.3999"],&#91;"8","0.2"]]</code> | <code>&#91;&#91;"1","1.2950"],&#91;"3","0.9998"],&#91;"2","0.3999"],&#91;"7","0.3999"],&#91;"8","0.2000"]]</code> |
| fulltext: what a boolean search takes for a word | 26 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | rows | <code>&#91;]</code> | <code>&#91;&#91;"5","1.3136094808578491"]]</code> |
| fulltext: what a boolean search takes for a word | 27 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | rows | <code>&#91;&#91;"8","0.8880301117897034"],&#91;"2","0.5920200943946838"],&#91;"4","0.5920200943946838"],&#91;"5","0.2960100471973419"]]</code> | <code>&#91;&#91;"5","0.7141907215118408"]]</code> |
| fulltext: a search in natural language, sorted by its relevance | 48 <code>SELECT id, ROUND(MATCH (title, body) AGAINST (?), 4) AS score FROM art…</code> | rows | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"4","0.8951"]]</code> | <code>&#91;&#91;"1","1.2950"],&#91;"3","0.9998"],&#91;"4","0.8951"]]</code> |
| fulltext: the mistakes of a search | 50 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | answer | error 209 (HY000) | <code>&#91;&#91;"3","5.739017486572266"],&#91;"1","2.295606851577759"],&#91;"2","2.295606851577759"],&#91;"7","2.295606851577759"],&#91;"8","1.1478034257888794"]]</code> |
| fulltext: the mistakes of a search | 51 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | error | <code>209</code> | <code>128</code> |
| fulltext: the start of a word that a row has in several words | 19 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | rows | <code>&#91;&#91;"1","1.5674073696136475"]]</code> | <code>&#91;&#91;"9","1.6311430931091309"],&#91;"1","1.5674073696136475"],&#91;"4","0.8155715465545654"]]</code> |
| fulltext: the start of a word that a row has in several words | 20 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FR…</code> | rows | <code>&#91;&#91;"3","1.2758824825286865"],&#91;"1","0.5103530287742615"],&#91;"2","0.5103530287742615"],&#91;"7","0.5103530287742615"],&#91;"8","0.25517651438713074"]]</code> | <code>&#91;&#91;"3","1.2758824825286865"],&#91;"1","0.5103530287742615"],&#91;"7","0.5103530287742615"]]</code> |
| fulltext: the columns that a search cannot have | 27 <code>SELECT id FROM posts WHERE EXISTS (SELECT 1 FROM plain WHERE plain.id …</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"1"],&#91;"3"]]</code> |
| fulltext: a boolean search with a limit and without an order | 9 <code>SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) L…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"8"]]</code> |
| limits: a text that is copied from a column into a shorter one | 2 <code>UPDATE drafts SET short = title WHERE id = 1</code> | answer | error 1265 (01000) | 1 affected, id 0 |
| limits: a text that is copied from a column into a shorter one | 3 <code>UPDATE drafts SET short = title WHERE id = 2</code> | error | <code>1265</code> | <code>1406</code> |
| limits: a text that is copied from a column into a shorter one | 3 <code>UPDATE drafts SET short = title WHERE id = 2</code> | state | <code>"01000"</code> | <code>"22001"</code> |
| limits: a text that is copied from a column into a shorter one | 4 <code>INSERT INTO drafts (id, short) SELECT id + 10, title FROM drafts WHERE…</code> | error | <code>1265</code> | <code>1406</code> |
| limits: a text that is copied from a column into a shorter one | 4 <code>INSERT INTO drafts (id, short) SELECT id + 10, title FROM drafts WHERE…</code> | state | <code>"01000"</code> | <code>"22001"</code> |
| limits: a text that is copied from a column into a shorter one | 6 <code>INSERT INTO drafts (id, short) SELECT id + 30, CONCAT(title, 'x') FROM…</code> | error | <code>1265</code> | <code>1406</code> |
| limits: a text that is copied from a column into a shorter one | 6 <code>INSERT INTO drafts (id, short) SELECT id + 30, CONCAT(title, 'x') FROM…</code> | state | <code>"01000"</code> | <code>"22001"</code> |
| limits: a text that is copied from a column into a shorter one | 7 <code>SELECT id, CONCAT('&#91;', short, ']') AS short FROM drafts ORDER BY id</code> | rows | <code>&#91;&#91;"1",null],&#91;"2",null]]</code> | <code>&#91;&#91;"1","&#91;abcde]"],&#91;"2",null]]</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 2 <code>ALTER TABLE stock MODIFY n TINYINT</code> | error | <code>3819</code> | <code>4025</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 2 <code>ALTER TABLE stock MODIFY n TINYINT</code> | state | <code>"HY000"</code> | <code>"23000"</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 6 <code>INSERT INTO stock VALUES (3, -1, 'x')</code> | error | <code>3819</code> | <code>4025</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 6 <code>INSERT INTO stock VALUES (3, -1, 'x')</code> | state | <code>"HY000"</code> | <code>"23000"</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 12 <code>ALTER TABLE stock MODIFY name VARCHAR(2), ADD CONSTRAINT small CHECK (…</code> | error | <code>3819</code> | <code>4025</code> |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 12 <code>ALTER TABLE stock MODIFY name VARCHAR(2), ADD CONSTRAINT small CHECK (…</code> | state | <code>"HY000"</code> | <code>"23000"</code> |
| limits: a default that is longer than its column is refused | 12 <code>CREATE TABLE spaced (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abc …</code> | answer | 0 affected, id 0 | error 1067 (42000) |
| limits: a default that is longer than its column is refused | 13 <code>INSERT INTO spaced (id) VALUES (1)</code> | answer | 1 affected, id 0 | error 1146 (42S02) |
| limits: a default that is longer than its column is refused | 14 <code>SELECT CONCAT('&#91;', name, ']') AS name FROM spaced</code> | answer | <code>&#91;&#91;"&#91;abc]"]]</code> | error 1146 (42S02) |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 0 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS…</code> | rows | <code>&#91;&#91;"POLYGON","33"]]</code> | <code>&#91;&#91;"POLYGON","127"]]</code> |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 1 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;G…</code> | rows | <code>&#91;&#91;"0","1","0"]]</code> | <code>&#91;&#91;"1","1","0"]]</code> |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 2 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 0)) AS no&#95;ra…</code> | rows | <code>&#91;&#91;"POINT(1 2)","4326"]]</code> | <code>&#91;&#91;"POINT(1 2)","0"]]</code> |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1)) AS nega…</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"GEOMETRYCOLLECTION EMPTY"]]</code> |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 4 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('P…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"]]</code> |
| shared: two literals are equal under the collation of the connection | 0 <code>SELECT 'José' = 'jose' AS accent, 'a' = 'A' AS letter&#95;case, 'ß' = 'ss'…</code> | rows | <code>&#91;&#91;"1","1","0","0","1","1"]]</code> | <code>&#91;&#91;"1","1","1","1","0","1"]]</code> |
| shared: the names and the types of the columns of a result | 4 <code>SELECT COUNT(&#42;) AS total, MIN(made) AS first, DATE(made) AS day, YEAR(…</code> | types | <code>&#91;"int","string","string","string","string","string","string","int"]</code> | <code>&#91;"int","string","string","int","string","string","string","int"]</code> |
| spatial: the polygon around a point has 32 corners in MySQL | 0 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS corne…</code> | rows | <code>&#91;&#91;"POLYGON((1 0,0.9807852804032312 0.19509032201612436,0.9238795325112882 0.3826834323650863,0.8314696123025472 0.5555702330195993,0.7071067811865499 …</code> | <code>&#91;&#91;"POLYGON((0 -1,-0.04906767432741802 -0.9987954562051724,-0.0980171403295606 -0.9951847266721968,-0.1467304744553618 -0.989176509964781,-0.1950903220…</code> |
| spatial: the polygon around a point has 32 corners in MySQL | 1 <code>SELECT HEX(ST&#95;AsBinary(ST&#95;Buffer(ST&#95;GeomFromText('POINT(-16.2507843 28…</code> | rows | <code>&#91;&#91;"01030000000100000021000000788C7B00351230C0236937FA98773C40D1445F3E171330C0AFD76A0C92803C40DEE94946B51530C031C72DD832893C4035BE8258F51930C05CBB817B2…</code> | <code>&#91;&#91;"0103000000010000007F000000AAD95E66334030C0F11B54949A493C40C9F46724754230C0BDA61EC3A8493C4002F8217EB54430C0AE12BF46D3493C40338A1910F34630C06B27FD041…</code> |
| spatial: the polygon around a point has 32 corners in MySQL | 2 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS…</code> | rows | <code>&#91;&#91;"POLYGON","33","0","545"]]</code> | <code>&#91;&#91;"POLYGON","127","0","2049"]]</code> |
| spatial: the polygon around a point has 32 corners in MySQL | 3 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;G…</code> | rows | <code>&#91;&#91;"1","1","1","1","0","0","0"]]</code> | <code>&#91;&#91;"1","0","0","1","1","1","0"]]</code> |
| spatial: the polygon around a point has 32 corners in MySQL | 4 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;G…</code> | rows | <code>&#91;&#91;"1","0","1","1","0","0"]]</code> | <code>&#91;&#91;"1","1","1","1","1","0"]]</code> |
| spatial: the radius of a buffer | 0 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText(?), ?) = ST&#95;Buffer(ST&#95;GeomFromText('P…</code> | rows | <code>&#91;&#91;"1","33"]]</code> | <code>&#91;&#91;"1","127"]]</code> |
| spatial: the radius of a buffer | 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 1e-11)) AS a…</code> | rows | <code>&#91;&#91;"POINT(1 2)"]]</code> | <code>&#91;&#91;"POLYGON((1 1.99999999999,0.9999999999995093 1.999999999990012,0.9999999999990198 1.9999999999900482,0.9999999999985327 1.9999999999901081,0.9999999…</code> |
| spatial: the radius of a buffer | 4 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1e-11)) AS …</code> | rows | <code>&#91;&#91;"POINT(1 2)"]]</code> | <code>&#91;&#91;"GEOMETRYCOLLECTION EMPTY"]]</code> |
| spatial: the radius of a buffer | 5 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 1.1e-1…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> |
| spatial: the radius of a buffer | 6 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 8.434e…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> |
| spatial: the radius of a buffer | 8 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText(?), ?)) AS the&#95;last&#95;w…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> |
| spatial: the radius of a buffer | 10 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(100000000000 1…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"MULTILINESTRING"]]</code> |
| spatial: the radius of a buffer | 12 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1) AS negative</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> |
| spatial: the radius of a buffer | 13 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText(?), ?) AS negative</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> |
| spatial: the radius of a buffer | 16 <code>SELECT ST&#95;Buffer(x'00', 1) AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: two numbers that differ in their last bit are the same for MySQL | 20 <code>SELECT id, ST&#95;Intersects(a, b) AS a&#95;b, ST&#95;Intersects(b, a) AS b&#95;a FROM…</code> | rows | <code>&#91;&#91;"1","1","1"],&#91;"2","0","0"],&#91;"3","1","1"],&#91;"4","0","0"],&#91;"5","1","1"],&#91;"6","0","0"],&#91;"7","1","1"],&#91;"8","0","0"],&#91;"9","1","1"],&#91;"10","0","0"],&#91;"11","1…</code> | <code>&#91;&#91;"1","0","0"],&#91;"2","0","0"],&#91;"3","0","0"],&#91;"4","0","0"],&#91;"5","0","0"],&#91;"6","0","0"],&#91;"7","0","0"],&#91;"8","0","0"],&#91;"9","0","0"],&#91;"10","0","0"],&#91;"11","1…</code> |
| spatial: features and a place in two reference systems | 3 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?)…</code> | answer | error 3033 (HY000) | <code>&#91;]</code> |
| spatial: features and a place in two reference systems | 4 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;GeomFromText(?), g) = 1 O…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"]]</code> |
| spatial: features and a place in two reference systems | 5 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY'), ST&#95;G…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;null]]</code> |
| spatial: features and a place in two reference systems | 8 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?, …</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| spatial: features and a place in two reference systems | 9 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?,…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| spatial: features and a place in two reference systems | 12 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?),…</code> | answer | error 3037 (22023) | <code>&#91;]</code> |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 2 affected, id 0 | error 1582 (42000) |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 6 <code>SELECT ST&#95;SRID(value), COUNT(&#42;) FROM data&#95;type&#95;geography GROUP BY ST&#95;S…</code> | rows | <code>&#91;&#91;"0","1"],&#91;"4326","2"]]</code> | <code>&#91;&#91;"0","3"]]</code> |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 0 affected, id 0 | error 1582 (42000) |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 8 <code>SELECT id, ST&#95;SRID(value) AS srid, ST&#95;AsText(value) AS as&#95;text, HEX(ST…</code> | rows | <code>&#91;&#91;"1","4326","POINT(28.4636 -16.2518)","0101000000F46C567DAE763C40FF21FDF6754030C0"],&#91;"2","4326","POLYGON((28.4 -16.4,28.4 -16.2,28.6 -16.2,28.6 -16.4…</code> | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)","0101000000FF21FDF6754030C0F46C567DAE763C40"],&#91;"2","0","POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4…</code> |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 9 <code>SELECT ST&#95;X(value) AS x, ST&#95;Y(value) AS y FROM data&#95;type&#95;geography WHE…</code> | rows | <code>&#91;&#91;"28.4636","-16.2518"]]</code> | <code>&#91;&#91;"-16.2518","28.4636"]]</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | error | <code>3732</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | state | <code>"22S03"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 6 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 1 affected, id 0 | error 1582 (42000) |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | error | <code>3731</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | state | <code>"22S02"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 8 <code>SELECT id, ST&#95;SRID(value) AS srid, ST&#95;AsText(value) AS as&#95;text FROM da…</code> | rows | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)"],&#91;"2","0","POINT(100 200)"],&#91;"3","4326","POINT(90 180)"],&#91;"4","0","LINESTRING(0 0,200 0)"]]</code> | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)"],&#91;"2","0","POINT(100 200)"],&#91;"3","0","POINT(180 90)"],&#91;"4","0","LINESTRING(0 0,200 0)"]]</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 9 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(180.00000000000017 90.000000…</code> | answer | <code>&#91;&#91;"E6100000010100000006000000008066400600000000805640","E6100000010100000000000000008066C000000000008056C0"]]</code> | error 1582 (42000) |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 10 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(180.0000000000002 0)'), 4326) AS…</code> | error | <code>3731</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 10 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(180.0000000000002 0)'), 4326) AS…</code> | state | <code>"22S02"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 11 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(-180.00000000000017 0)'), 4326) …</code> | error | <code>3731</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 11 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(-180.00000000000017 0)'), 4326) …</code> | state | <code>"22S02"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 12 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 90.000000000000099)'), 4326) A…</code> | error | <code>3732</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 12 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 90.000000000000099)'), 4326) A…</code> | state | <code>"22S03"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 13 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 -90.000000000000099)'), 4326) …</code> | error | <code>3732</code> | <code>1582</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 13 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 -90.000000000000099)'), 4326) …</code> | state | <code>"22S03"</code> | <code>"42000"</code> |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 14 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(100 200)'), 3857)) AS of&#95;the…</code> | answer | <code>&#91;&#91;"110F0000010100000000000000000059400000000000006940"]]</code> | error 1582 (42000) |
| spatial: the reference system, the points of a line and the ring of a polygon | 3 <code>SELECT ST&#95;NumPoints(x'00') AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 4 <code>SELECT ST&#95;ExteriorRing(x'00') AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 5 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4326)) AS bytes, ST&#95;…</code> | answer | <code>&#91;&#91;"E61000000101000000000000000000F03F0000000000000040","3857","POINT(2 1)","0"]]</code> | error 1582 (42000) |
| spatial: the reference system, the points of a line and the ring of a polygon | 6 <code>SELECT ST&#95;SRID(ST&#95;SRID(ST&#95;GeomFromText(?), ?)) AS as&#95;a&#95;text, ST&#95;SRID(S…</code> | answer | <code>&#91;&#91;"4326","4326"]]</code> | error 1582 (42000) |
| spatial: the reference system, the points of a line and the ring of a polygon | 7 <code>SELECT ST&#95;SRID(NULL, 4326) AS of&#95;nothing, ST&#95;SRID(ST&#95;GeomFromText('POI…</code> | answer | <code>&#91;&#91;null,null]]</code> | error 1582 (42000) |
| spatial: the reference system, the points of a line and the ring of a polygon | 8 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), -1) AS under&#95;zero</code> | error | <code>1690</code> | <code>1582</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 8 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), -1) AS under&#95;zero</code> | state | <code>"22003"</code> | <code>"42000"</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 9 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4294967296) AS too&#95;large</code> | error | <code>1690</code> | <code>1582</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 9 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4294967296) AS too&#95;large</code> | state | <code>"22003"</code> | <code>"42000"</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 10 <code>SELECT ST&#95;SRID(NULL, -1) AS under&#95;zero&#95;of&#95;nothing</code> | error | <code>1690</code> | <code>1582</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 10 <code>SELECT ST&#95;SRID(NULL, -1) AS under&#95;zero&#95;of&#95;nothing</code> | state | <code>"22003"</code> | <code>"42000"</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 11 <code>SELECT ST&#95;SRID(x'00', 4326) AS no&#95;geometry</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: the reference system, the points of a line and the ring of a polygon | 11 <code>SELECT ST&#95;SRID(x'00', 4326) AS no&#95;geometry</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 0 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('POINT(1e-15 1e-16)')) AS small, ST&#95;A…</code> | rows | <code>&#91;&#91;"POINT(0.000000000000001 1e-16)","POINT(0.00000000000000123456789 1.234567891e-15)","POINT(-1.23456789e-15 -0.0000000000000012345678)","POINT(1.2345…</code> | <code>&#91;&#91;"POINT(0.000000000000001 1e-16)","POINT(0.00000000000000123456789 0.000000000000001234567891)","POINT(-0.00000000000000123456789 -0.0000000000000012…</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 2 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('POINT(0 -0)')) AS zero, ST&#95;AsText(ST…</code> | rows | <code>&#91;&#91;"POINT(0 -0)","POINT(0.1 100)","POINT(5e-324 1e100)"]]</code> | <code>&#91;&#91;"POINT(0 0)","POINT(0.1 100)","POINT(5e-324 1e100)"]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 4 <code>SELECT ST&#95;GeometryType(ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY')) AS…</code> | rows | <code>&#91;&#91;"GEOMCOLLECTION"]]</code> | <code>&#91;&#91;"GEOMETRYCOLLECTION"]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 5 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTIO…</code> | rows | <code>&#91;&#91;"GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))"]]</code> | <code>&#91;&#91;null]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 6 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLE…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;null]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 7 <code>SELECT ST&#95;GeomFromText('GEOMETRYCOLLECTIONEMPTY') AS no&#95;space</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 8 <code>SELECT ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY x') AS something&#95;afte…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 9 <code>SELECT ST&#95;GeomFromText('POINT EMPTY') AS a&#95;point</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 0 <code>SELECT ST&#95;AsText(x'00000000010200000000000000') AS a&#95;line&#95;with&#95;no&#95;poin…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 1 <code>SELECT ST&#95;AsText(x'00000000010300000000000000') AS a&#95;polygon&#95;with&#95;no&#95;r…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"POLYGON)"]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 2 <code>SELECT ST&#95;AsText(x'00000000010400000000000000') AS no&#95;points&#95;in&#95;many</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT)"]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 3 <code>SELECT ST&#95;Intersects(x'00000000010200000000000000', ST&#95;GeomFromText('P…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 4 <code>SELECT ST&#95;Intersects(x'0000000001030000000100000000000000', ST&#95;GeomFro…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 6 <code>SELECT ST&#95;Intersects(x'00000000010300000001000000030000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"1"]]</code> |
| spatial: bytes with too few points are no geometry for MySQL | 7 <code>SELECT ST&#95;Intersects(x'00000000010200000001000000000000000000F03F00000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 3 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 4 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 5 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 6 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 8 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a ring that bytes leave open has its last side | 10 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersect…</code> | rows | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> |
| spatial: a multi-geometry with a member of another kind | 0 <code>SELECT ST&#95;Intersects(x'00000000010400000001000000010400000001000000010…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> |
| spatial: a multi-geometry with a member of another kind | 1 <code>SELECT ST&#95;GeometryType(x'000000000104000000010000000104000000010000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> |
| spatial: a multi-geometry with a member of another kind | 2 <code>SELECT ST&#95;NumPoints(x'000000000104000000010000000104000000010000000101…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 3 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010400000001000000010100000…</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: a multi-geometry with a member of another kind | 3 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010400000001000000010100000…</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: a multi-geometry with a member of another kind | 4 <code>SELECT ST&#95;AsText(x'000000000104000000010000000104000000010000000101000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(5.453529182786e-312 -3.105036184601418e231)"]]</code> |
| spatial: a multi-geometry with a member of another kind | 5 <code>SELECT ST&#95;Intersects(x'00000000010400000001000000010200000002000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> |
| spatial: a multi-geometry with a member of another kind | 6 <code>SELECT ST&#95;GeometryType(x'000000000104000000010000000102000000020000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> |
| spatial: a multi-geometry with a member of another kind | 7 <code>SELECT ST&#95;NumPoints(x'000000000104000000010000000102000000020000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 8 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010200000002000000000000000…</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: a multi-geometry with a member of another kind | 8 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010200000002000000000000000…</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: a multi-geometry with a member of another kind | 9 <code>SELECT ST&#95;AsText(x'000000000104000000010000000102000000020000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(1e-323 0)"]]</code> |
| spatial: a multi-geometry with a member of another kind | 10 <code>SELECT ST&#95;Intersects(x'00000000010400000001000000010300000001000000040…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> |
| spatial: a multi-geometry with a member of another kind | 11 <code>SELECT ST&#95;GeometryType(x'000000000104000000010000000103000000010000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> |
| spatial: a multi-geometry with a member of another kind | 12 <code>SELECT ST&#95;NumPoints(x'000000000104000000010000000103000000010000000400…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 13 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010300000001000000040000000…</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: a multi-geometry with a member of another kind | 13 <code>SELECT ST&#95;SRID(x'00000000010400000001000000010300000001000000040000000…</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: a multi-geometry with a member of another kind | 14 <code>SELECT ST&#95;AsText(x'000000000104000000010000000103000000010000000400000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(8.4879831644e-314 0)"]]</code> |
| spatial: a multi-geometry with a member of another kind | 15 <code>SELECT ST&#95;Intersects(x'00000000010600000001000000010700000001000000010…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 16 <code>SELECT ST&#95;GeometryType(x'000000000106000000010000000107000000010000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON"]]</code> |
| spatial: a multi-geometry with a member of another kind | 17 <code>SELECT ST&#95;NumPoints(x'000000000106000000010000000107000000010000000101…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 18 <code>SELECT ST&#95;SRID(x'00000000010600000001000000010700000001000000010100000…</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: a multi-geometry with a member of another kind | 18 <code>SELECT ST&#95;SRID(x'00000000010600000001000000010700000001000000010100000…</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: a multi-geometry with a member of another kind | 19 <code>SELECT ST&#95;AsText(x'000000000106000000010000000107000000010000000101000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 20 <code>SELECT ST&#95;Intersects(x'00000000010600000001000000010200000002000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 21 <code>SELECT ST&#95;GeometryType(x'000000000106000000010000000102000000020000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON"]]</code> |
| spatial: a multi-geometry with a member of another kind | 22 <code>SELECT ST&#95;NumPoints(x'000000000106000000010000000102000000020000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> |
| spatial: a multi-geometry with a member of another kind | 23 <code>SELECT ST&#95;SRID(x'00000000010600000001000000010200000002000000000000000…</code> | error | <code>3037</code> | <code>1582</code> |
| spatial: a multi-geometry with a member of another kind | 23 <code>SELECT ST&#95;SRID(x'00000000010600000001000000010200000002000000000000000…</code> | state | <code>"22023"</code> | <code>"42000"</code> |
| spatial: a multi-geometry with a member of another kind | 24 <code>SELECT ST&#95;AsText(x'000000000106000000010000000102000000020000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON((),)))"]]</code> |
| spatial: the searches of DataTypeGeometry are refused | 3 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 1 affected, id 0 | error 1582 (42000) |
| spatial: the searches of DataTypeGeometry are refused | 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 1 affected, id 0 | error 1582 (42000) |
| spatial: the searches of DataTypeGeometry are refused | 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHER…</code> | answer | 1 affected, id 0 | error 1582 (42000) |
| spatial: the searches of DataTypeGeometry are refused | 9 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE ST&#95;D…</code> | rows | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| spatial: the searches of DataTypeGeometry are refused | 10 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE MBRC…</code> | rows | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| spatial: the searches of DataTypeGeometry are refused | 11 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE ST&#95;C…</code> | rows | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| spatial: the searches of DataTypeGeometry are refused | 14 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geography&#96; AS &#96;g&#96; WH…</code> | answer | error 3618 (22S00) | <code>&#91;]</code> |
| spatial: the searches of DataTypeGeometry are refused | 15 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geometry&#96; AS &#96;g&#96; WHE…</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 5 <code>SELECT ST&#95;COLLECT(null)</code> | answer | <code>&#91;&#91;null]]</code> | error 1305 (42000) |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 6 <code>SELECT COUNT(DISTINCT item&#95;id) AS count, ST&#95;AsGeoJSON(ST&#95;ConvexHull(ST…</code> | answer | <code>&#91;&#91;"4","{\"type\": \"Polygon\", \"coordinates\": &#91;&#91;&#91;-21.9426, 64.1466], &#91;-16.4, 28.4], &#91;-16.2, 28.4], &#91;-3.7, 40.42], &#91;-21.9426, 64.1466]]]}"]]</code> | error 1305 (42000) |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 7 <code>SELECT COUNT(DISTINCT item&#95;id) AS count, ST&#95;AsGeoJSON(ST&#95;Centroid(ST&#95;C…</code> | answer | <code>&#91;&#91;"4","{\"type\": \"Point\", \"coordinates\": &#91;-14.005401400502054, 44.2674303805222]}"]]</code> | error 1305 (42000) |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 11 <code>SELECT ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;Buffer(ST&#95;GeomFromText('LINESTR…</code> | rows | <code>&#91;&#91;"36"]]</code> | <code>&#91;&#91;"130"]]</code> |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 12 <code>SELECT ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;Buffer(ST&#95;GeomFromText('POLYGON…</code> | rows | <code>&#91;&#91;"37"]]</code> | <code>&#91;&#91;"133"]]</code> |
| unicode: a table that changes keeps the collation of its columns | 18 <code>ALTER TABLE pages MODIFY title VARCHAR(40) COLLATE utf8mb4&#95;bin NOT NUL…</code> | affected | <code>2</code> | <code>0</code> |
| writes: what a DECIMAL still shows in another way | 13 <code>SELECT IF(price &gt; 0, price, 0), IF(price &gt; 0, price, rate), CASE WHEN …</code> | rows | <code>&#91;&#91;"53.97","53.97","53.97"],&#91;"0","7.500000","0"],&#91;"0.10","0.10","0.10"]]</code> | <code>&#91;&#91;"53.97","53.970000","53.97"],&#91;"0.00","7.500000","0.00"],&#91;"0.10","0.100000","0.10"]]</code> |
| writes: what a DECIMAL still shows in another way | 14 <code>SELECT ROUND(price, 4), TRUNCATE(price, 4), ROUND(1.2, 3) FROM amounts…</code> | rows | <code>&#91;&#91;"53.97","53.97","1.2"],&#91;"-15.00","-15.00","1.2"],&#91;"0.10","0.10","1.2"]]</code> | <code>&#91;&#91;"53.9700","53.9700","1.200"],&#91;"-15.0000","-15.0000","1.200"],&#91;"0.1000","0.1000","1.200"]]</code> |

## By scenario

### audit: a time and an interval of days

The same review: for MySQL it is a time of today that gets a date, and for MariaDB a longer time.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id, start + INTERVAL 1 DAY = CONCAT(CURDATE() + INTERVAL 1 DAY, ' 10:20:30') AS a, DATE&#95;SUB(start, INTE…</code> | rows | <code>&#91;&#91;"1","1","1"],&#91;"2",null,null]]</code> | <code>&#91;&#91;"1","0",null],&#91;"2",null,null]]</code> | <code>&#91;&#91;"1","1","1"],&#91;"2",null,null]]</code> (as MySQL 8.4) |

### audit: what the audit found and is as it was

The same audit: the drop of a column that is not there, the user of the connection, and the time now with a precision.

Reasons: [drop-missing](#drop-missing), [current-user](#current-user), [time-precision](#time-precision), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>ALTER TABLE taxes DROP COLUMN nosuch</code> | answer | error 1091 (42000) | error 1091 (42000) | 0 affected, id 0 |
| 4 <code>SELECT CURRENT&#95;USER AS who</code> | answer | <code>&#91;&#91;"root@%"]]</code> | <code>&#91;&#91;"root@%"]]</code> | error 1054 (42S22) |
| 5 <code>SELECT CURRENT&#95;USER() AS who</code> | answer | <code>&#91;&#91;"root@%"]]</code> | <code>&#91;&#91;"root@%"]]</code> | error 1305 (42000) |
| 6 <code>SELECT LENGTH(NOW(3)) AS a, LENGTH(CURRENT&#95;TIMESTAMP(3)) AS b, LENGTH(CURTIME(3)) AS c, LENGTH(CURRENT&#95;TIME(3)…</code> | rows | <code>&#91;&#91;"23","23","12","12","12","23","23","23"]]</code> | <code>&#91;&#91;"23","23","12","12","12","23","23","23"]]</code> | <code>&#91;&#91;"19","19","8","8","8","19","19","19"]]</code> |
| 7 <code>SELECT LENGTH(LOCALTIME) AS a, LENGTH(LOCALTIME()) AS b</code> | rows | <code>&#91;&#91;"19","19"]]</code> | <code>&#91;&#91;"8","8"]]</code> | <code>&#91;&#91;"19","19"]]</code> (as MySQL 8.4) |
| 8 <code>CREATE TABLE plain (id INT PRIMARY KEY, made DATE DEFAULT CURRENT&#95;DATE)</code> | answer | error 1064 (42000) | 0 affected, id 0 | error 1064 (42000) (as MySQL 8.4) |

### audit: a foreign key to a table that is made later

FacturaScripts 2026.85 with the plugins POS 2.91, Proyectos 5.32 and Servicios 4.5, which create a table with a foreign key to a table that a later statement creates. MySQL answers error 1824 and MariaDB 1005.

Reasons: [missing-parent-table](#missing-parent-table).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>CREATE TABLE order&#95;lines (id INT PRIMARY KEY, order&#95;id INT, CONSTRAINT lines&#95;order FOREIGN KEY (order&#95;id) REFE…</code> | answer | error 1824 (HY000) | error 1005 (HY000) | 0 affected, id 0 |
| 1 <code>SELECT COUNT(&#42;) AS tables FROM information&#95;schema.tables WHERE table&#95;schema = DATABASE() AND table&#95;name = 'ord…</code> | rows | <code>&#91;&#91;"0"]]</code> | <code>&#91;&#91;"0"]]</code> | <code>&#91;&#91;"1"]]</code> |
| 10 <code>INSERT INTO notes VALUES (1, NULL)</code> | answer | 1 affected, id 0 | 1 affected, id 0 | error 1146 (42S02) |
| 11 <code>INSERT INTO notes VALUES (2, 5)</code> | error | <code>1452</code> | <code>1452</code> | <code>1146</code> |
| 11 <code>INSERT INTO notes VALUES (2, 5)</code> | state | <code>"23000"</code> | <code>"23000"</code> | <code>"42S02"</code> |
| 14 <code>ALTER TABLE authors ADD COLUMN editor&#95;id INT, ADD CONSTRAINT authors&#95;editor FOREIGN KEY (editor&#95;id) REFERENCES…</code> | answer | error 1824 (HY000) | error 1005 (HY000) | 0 affected, id 0 |

### audit: what a session answers about its variables

FacturaScripts 2026.85, whose connection was asked for the variables of its session. The collation is the one of the connection of the recorder: PDO asks for the charset utf8mb4, for which MySQL 8.4 takes utf8mb4_general_ci, and utf8mb4_0900_ai_ci only after a SET NAMES.

Reasons: [session-variables](#session-variables).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT @@autocommit</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;null]]</code> |
| 1 <code>SELECT @@character&#95;set&#95;connection AS charset</code> | rows | <code>&#91;&#91;"utf8mb4"]]</code> | <code>&#91;&#91;"utf8mb4"]]</code> | <code>&#91;&#91;null]]</code> |
| 2 <code>SELECT @@collation&#95;connection AS collation</code> | rows | <code>&#91;&#91;"utf8mb4&#95;general&#95;ci"]]</code> | <code>&#91;&#91;"utf8mb4&#95;uca1400&#95;ai&#95;ci"]]</code> | <code>&#91;&#91;null]]</code> |
| 3 <code>SELECT @@time&#95;zone</code> | rows | <code>&#91;&#91;"+00:00"]]</code> | <code>&#91;&#91;"+00:00"]]</code> | <code>&#91;&#91;null]]</code> |
| 7 <code>SELECT @@nosuch&#95;variable</code> | answer | error 1193 (HY000) | error 1193 (HY000) | <code>&#91;&#91;null]]</code> |
| 8 <code>SET nosuch&#95;variable = 1</code> | answer | error 1193 (HY000) | error 1193 (HY000) | 0 affected, id 0 |

### audit: how SHOW CREATE TABLE writes a spatial index and a text column

Omeka S 4.3.0 with DataTypeGeometry 3.4.10 and Mapping 2.4.2: the tables of the two modules, reduced, as SHOW CREATE TABLE gives them back. No module read that text. MariaDB writes int(11) where MySQL writes int, and no collation for a column that has the one of its table.

Reasons: [show-create-table](#show-create-table), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 1 <code>SHOW CREATE TABLE shapes</code> | rows | <code>&#91;&#91;"shapes","CREATE TABLE &#96;shapes&#96; (\n &#96;id&#96; int NOT NULL AUTO&#95;INCREMENT,\n &#96;owner&#95;id&#96; int NOT NULL,\n &#96;shape&#96; geometry NOT NULL,\n PRIMARY KEY (&#96;id&#96;),\…</code> | <code>&#91;&#91;"shapes","CREATE TABLE &#96;shapes&#96; (\n &#96;id&#96; int(11) NOT NULL AUTO&#95;INCREMENT,\n &#96;owner&#95;id&#96; int(11) NOT NULL,\n &#96;shape&#96; geometry NOT NULL,\n PRIMARY KEY …</code> | <code>&#91;&#91;"shapes","CREATE TABLE &#96;shapes&#96; (\n &#96;id&#96; int NOT NULL AUTO&#95;INCREMENT,\n &#96;owner&#95;id&#96; int NOT NULL,\n &#96;shape&#96; geometry NOT NULL,\n PRIMARY KEY (&#96;id&#96;),\…</code> |
| 3 <code>SHOW CREATE TABLE labels</code> | rows | <code>&#91;&#91;"labels","CREATE TABLE &#96;labels&#96; (\n &#96;code&#96; varchar(20) COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL,\n &#96;label&#96; varchar(255) COLLATE utf8mb4&#95;unicode&#95;ci DEFAUL…</code> | <code>&#91;&#91;"labels","CREATE TABLE &#96;labels&#96; (\n &#96;code&#96; varchar(20) NOT NULL,\n &#96;label&#96; varchar(255) DEFAULT NULL,\n &#96;exact&#96; varchar(20) CHARACTER SET utf8mb4 CO…</code> | <code>&#91;&#91;"labels","CREATE TABLE &#96;labels&#96; (\n &#96;code&#96; varchar(20) NOT NULL,\n &#96;label&#96; varchar(255) DEFAULT NULL,\n &#96;exact&#96; varchar(20) CHARACTER SET utf8mb4 CO…</code> (as MariaDB 11.8) |

### audit: what measures a geometry or builds one, asked one by one

Omeka S 4.3.0 with Mapping 2.4.2 and DataTypeGeometry 3.4.10: the functions that the survey of the modules asked for one by one, and that no other scenario asks on their own. For the length and the area of a point the two servers do not agree.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id, ST&#95;Length(shape) AS length FROM shapes ORDER BY id</code> | answer | <code>&#91;&#91;"1",null],&#91;"2","5"],&#91;"3",null]]</code> | <code>&#91;&#91;"1","0"],&#91;"2","5"],&#91;"3",null]]</code> | error 1305 (42000) |
| 3 <code>SELECT id, ST&#95;Area(shape) AS area FROM shapes WHERE id = 3</code> | answer | <code>&#91;&#91;"3","16"]]</code> | <code>&#91;&#91;"3","16"]]</code> | error 1305 (42000) |
| 4 <code>SELECT ST&#95;Area(shape) AS area FROM shapes WHERE id = 1</code> | error | <code>3516</code> | <code>—</code> | <code>1305</code> (as MariaDB 11.8) |
| 4 <code>SELECT ST&#95;Area(shape) AS area FROM shapes WHERE id = 1</code> | state | <code>"22S01"</code> | <code>—</code> | <code>"42000"</code> (as MariaDB 11.8) |
| 4 <code>SELECT ST&#95;Area(shape) AS area FROM shapes WHERE id = 1</code> | answer | error 3516 (22S01) | <code>&#91;&#91;"0"]]</code> | error 1305 (42000) (as MySQL 8.4) |
| 5 <code>SELECT id FROM shapes WHERE MBRIntersects(ST&#95;GeomFromText('POINT(1 2)'), shape) = 1 ORDER BY id</code> | answer | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | error 1305 (42000) |
| 6 <code>SELECT ST&#95;AsText(Point(1, 2)) AS made</code> | answer | <code>&#91;&#91;"POINT(1 2)"]]</code> | <code>&#91;&#91;"POINT(1 2)"]]</code> | error 1305 (42000) |
| 7 <code>SELECT ST&#95;AsGeoJSON(shape) AS json FROM shapes WHERE id = 1</code> | answer | <code>&#91;&#91;"{\"type\": \"Point\", \"coordinates\": &#91;1.0, 2.0]}"]]</code> | <code>&#91;&#91;"{\"type\": \"Point\", \"coordinates\": &#91;1, 2]}"]]</code> | error 1305 (42000) |
| 8 <code>SELECT ST&#95;AsText(ST&#95;ConvexHull(shape)) AS hull FROM shapes WHERE id = 3</code> | answer | <code>&#91;&#91;"POLYGON((0 0,4 0,4 4,0 4,0 0))"]]</code> | <code>&#91;&#91;"POLYGON((0 0,0 4,4 4,4 0,0 0))"]]</code> | error 1305 (42000) |

### audit: a number of more than 15 digits in a DECIMAL column

Omeka S 4.3.0 with NumericDataTypes 1.15.0, which keeps its integers in a NUMERIC(32,16) column: one above 2^53 came back as the number before it.

Reasons: [decimal-digits](#decimal-digits), [decimal-display](#decimal-display).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id, value FROM measures ORDER BY id</code> | types | <code>&#91;"int","string"]</code> | <code>&#91;"int","string"]</code> | <code>&#91;"int","float"]</code> |
| 2 <code>SELECT id, value FROM measures ORDER BY id</code> | rows | <code>&#91;&#91;"1","9007199254740993.0000000000000000"],&#91;"2","1234567890123456.1234567890123456"]]</code> | <code>&#91;&#91;"1","9007199254740993.0000000000000000"],&#91;"2","1234567890123456.1234567890123456"]]</code> | <code>&#91;&#91;"1","9007199254740992"],&#91;"2","1234567890123456"]]</code> |
| 3 <code>SELECT id FROM measures WHERE value = 9007199254740993</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;]</code> |
| 4 <code>SELECT id FROM measures WHERE value &gt; 9007199254740992 ORDER BY id</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;]</code> |
| 5 <code>SELECT value + 1 AS next, value = 9007199254740992 AS one&#95;less FROM measures WHERE id = 1</code> | types | <code>&#91;"string","int"]</code> | <code>&#91;"string","int"]</code> | <code>&#91;"float","int"]</code> |
| 5 <code>SELECT value + 1 AS next, value = 9007199254740992 AS one&#95;less FROM measures WHERE id = 1</code> | rows | <code>&#91;&#91;"9007199254740994.0000000000000000","0"]]</code> | <code>&#91;&#91;"9007199254740994.0000000000000000","0"]]</code> | <code>&#91;&#91;"9007199254740992","1"]]</code> |

### audit: letters that are not another one with an accent, in the order of a list

Omeka S 4.3.0, a list of items sorted by title: Straße came after Strasse, although it was added before it. For utf8mb4_unicode_ci the two are the same text, and the id then decides.

Reasons: [letters-order](#letters-order).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id, title FROM titles ORDER BY title, id</code> | rows | <code>&#91;&#91;"7","cod"],&#91;"5","cœur"],&#91;"6","coeur"],&#91;"8","cof"],&#91;"3","Strasa"],&#91;"1","Straße"],&#91;"2","Strasse"],&#91;"4","Strast"]]</code> | <code>&#91;&#91;"7","cod"],&#91;"5","cœur"],&#91;"6","coeur"],&#91;"8","cof"],&#91;"3","Strasa"],&#91;"1","Straße"],&#91;"2","Strasse"],&#91;"4","Strast"]]</code> | <code>&#91;&#91;"7","cod"],&#91;"6","coeur"],&#91;"8","cof"],&#91;"5","cœur"],&#91;"3","Strasa"],&#91;"2","Strasse"],&#91;"4","Strast"],&#91;"1","Straße"]]</code> |
| 3 <code>SELECT id, title FROM titles ORDER BY title DESC, id DESC</code> | rows | <code>&#91;&#91;"4","Strast"],&#91;"2","Strasse"],&#91;"1","Straße"],&#91;"3","Strasa"],&#91;"8","cof"],&#91;"6","coeur"],&#91;"5","cœur"],&#91;"7","cod"]]</code> | <code>&#91;&#91;"4","Strast"],&#91;"2","Strasse"],&#91;"1","Straße"],&#91;"3","Strasa"],&#91;"8","cof"],&#91;"6","coeur"],&#91;"5","cœur"],&#91;"7","cod"]]</code> | <code>&#91;&#91;"1","Straße"],&#91;"4","Strast"],&#91;"2","Strasse"],&#91;"3","Strasa"],&#91;"5","cœur"],&#91;"8","cof"],&#91;"6","coeur"],&#91;"7","cod"]]</code> |
| 4 <code>SELECT id, title FROM titles ORDER BY title, id LIMIT 3 OFFSET 3</code> | rows | <code>&#91;&#91;"8","cof"],&#91;"3","Strasa"],&#91;"1","Straße"]]</code> | <code>&#91;&#91;"8","cof"],&#91;"3","Strasa"],&#91;"1","Straße"]]</code> | <code>&#91;&#91;"5","cœur"],&#91;"3","Strasa"],&#91;"2","Strasse"]]</code> |
| 7 <code>SELECT letter FROM letters ORDER BY letter, id</code> | rows | <code>&#91;&#91;"æ"],&#91;"b"],&#91;"đ"],&#91;"e"],&#91;"é"],&#91;"f"],&#91;"ł"],&#91;"m"],&#91;"n"],&#91;"ñ"],&#91;"ø"],&#91;"p"],&#91;"z"]]</code> | <code>&#91;&#91;"æ"],&#91;"b"],&#91;"đ"],&#91;"e"],&#91;"é"],&#91;"f"],&#91;"ł"],&#91;"m"],&#91;"n"],&#91;"ñ"],&#91;"ø"],&#91;"p"],&#91;"z"]]</code> | <code>&#91;&#91;"b"],&#91;"e"],&#91;"é"],&#91;"f"],&#91;"m"],&#91;"n"],&#91;"ñ"],&#91;"p"],&#91;"z"],&#91;"æ"],&#91;"ø"],&#91;"đ"],&#91;"ł"]]</code> |

### audit: a distance and a box on the globe, with the latitude first and the longitude first

Omeka S 4.3.0 with DataTypeGeometry 3.4.10, which asks longitude first for places that are of the reference system 4326, and finds nothing on MySQL. With the latitude first the servers find them. Neither measures the distance to a polygon.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM places WHERE ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(28.5 -16.25)', 4326), g) &lt;= '20000' ORDE…</code> | answer | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1305 (42000) |
| 3 <code>SELECT id FROM places WHERE ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(-16.25 28.5)', 4326), g) &lt;= '20000' ORDE…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |
| 4 <code>SELECT id FROM places WHERE MBRContains(ST&#95;GeomFromText('POLYGON((28 -17,28 -16,29 -16,29 -17,28 -17))', 4326)…</code> | answer | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1305 (42000) |
| 5 <code>SELECT id FROM places WHERE MBRContains(ST&#95;GeomFromText('POLYGON((-17 28,-16 28,-16 29,-17 29,-17 28))', 4326)…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |
| 6 <code>SELECT ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(1 1)', 4326), ST&#95;GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 4…</code> | error | <code>3618</code> | <code>3034</code> | <code>1305</code> |
| 6 <code>SELECT ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText('POINT(1 1)', 4326), ST&#95;GeomFromText('POLYGON((0 0,1 0,1 1,0 0))', 4…</code> | state | <code>"22S00"</code> | <code>"HY000"</code> | <code>"42000"</code> |

### audit: a write that nobody commits with autocommit off

FacturaScripts 2026.85, which turns autocommit off when it connects and commits its own work: a write without a COMMIT is lost when the connection ends.

Reasons: [autocommit-transaction](#autocommit-transaction).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT @@autocommit</code> | tx | <code>false</code> | <code>false</code> | <code>true</code> |

### audit: a name that is an alias too, and what comes after an operator that is a word

Shared: lists of names in a report, such as the authors of an item or the groups of a user, under the name of their column.

Reasons: [accents-by-name](#accents-by-name).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT GROUP&#95;CONCAT(name ORDER BY name) AS name FROM people</code> | rows | <code>&#91;&#91;"alba,Álvaro,Zoe"]]</code> | <code>&#91;&#91;"alba,Álvaro,Zoe"]]</code> | <code>&#91;&#91;"alba,Zoe,Álvaro"]]</code> |
| 5 <code>SELECT id, BINARY name FROM people ORDER BY name</code> | rows | <code>&#91;&#91;"3","alba"],&#91;"2","Álvaro"],&#91;"1","Zoe"]]</code> | <code>&#91;&#91;"3","alba"],&#91;"2","Álvaro"],&#91;"1","Zoe"]]</code> | <code>&#91;&#91;"3","alba"],&#91;"1","Zoe"],&#91;"2","Álvaro"]]</code> |
| 8 <code>SELECT id FROM people WHERE name LIKE 'zóe' COLLATE utf8mb4&#95;0900&#95;as&#95;ci</code> | rows | <code>&#91;]</code> | <code>&#91;]</code> | <code>&#91;&#91;"1"]]</code> |
| 11 <code>SELECT 'José' LIKE 'jose'</code> | columns | <code>&#91;"'José' LIKE 'jose'"]</code> | <code>&#91;"'José' LIKE 'jose'"]</code> | <code>&#91;"mysql&#95;fold('José') LIKE 'jose'"]</code> |

### facturascripts: the reference of a product is unique whatever its case and its accents [unique]

FacturaScripts 2026.85, Core/Table/variantes.xml (uniq_variantes_referencia) and Variante::test(), with the collation of the installer.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,0,'camiseta-ñu'…</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 2 |
| 4 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,0,'Camiseta-Nu'…</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 6 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,0,'cafe-01',0);</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 5 |
| 9 <code>SELECT idvariante, referencia FROM variantes ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"4","CAFÉ-01"],&#91;"6","CAFE-02"]]</code> | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"4","CAFÉ-01"],&#91;"6","CAFE-02"]]</code> | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"2","camiseta-ñu"],&#91;"3","Camiseta-Nu"],&#91;"4","CAFÉ-01"],&#91;"5","cafe-01"],&#91;"6","CAFE-02"]]</code> |
| 10 <code>SELECT &#42; FROM variantes WHERE referencia = 'camiseta-nu';</code> | rows | <code>&#91;&#91;null,"0","1","1","12.5","CAMISETA-ÑU","0"]]</code> | <code>&#91;&#91;null,"0","1","1","12.5","CAMISETA-ÑU","0"]]</code> | <code>&#91;&#91;null,"0","1","3","0","Camiseta-Nu","0"]]</code> |
| 11 <code>SELECT referencia FROM variantes WHERE referencia IN ('cafe-01','CAFE-02') ORDER BY referencia ASC;</code> | rows | <code>&#91;&#91;"CAFÉ-01"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAFÉ-01"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"cafe-01"],&#91;"CAFE-02"]]</code> |
| 12 <code>SELECT referencia FROM variantes WHERE referencia != 'CAFE-01' ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"camiseta-ñu"],&#91;"Camiseta-Nu"],&#91;"CAFÉ-01"],&#91;"CAFE-02"]]</code> |
| 13 <code>SELECT COUNT(DISTINCT referencia) as total FROM variantes;</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 14 <code>UPDATE variantes SET precio = 4 WHERE referencia = 'café-01';</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 15 <code>SELECT referencia, precio FROM variantes ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"CAFÉ-01","4"],&#91;"CAFE-02","0"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"CAFÉ-01","4"],&#91;"CAFE-02","0"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"camiseta-ñu","0"],&#91;"Camiseta-Nu","0"],&#91;"CAFÉ-01","3.2"],&#91;"cafe-01","0"],&#91;"CAFE-02","0"]]</code> |

### facturascripts: the reference of a product is unique whatever its case and its accents [scan]

FacturaScripts 2026.85, Core/Table/variantes.xml (uniq_variantes_referencia) and Variante::test(), with the collation of the installer.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 10 <code>SELECT &#42; FROM variantes WHERE referencia = 'camiseta-nu';</code> | rows | <code>&#91;&#91;null,"0","1","1","12.5","CAMISETA-ÑU","0"],&#91;null,"0","1","2","0","camiseta-ñu","0"],&#91;null,"0","1","3","0","Camiseta-Nu","0"]]</code> | <code>&#91;&#91;null,"0","1","1","12.5","CAMISETA-ÑU","0"],&#91;null,"0","1","2","0","camiseta-ñu","0"],&#91;null,"0","1","3","0","Camiseta-Nu","0"]]</code> | <code>&#91;&#91;null,"0","1","3","0","Camiseta-Nu","0"]]</code> |
| 11 <code>SELECT referencia FROM variantes WHERE referencia IN ('cafe-01','CAFE-02') ORDER BY referencia ASC;</code> | rows | <code>&#91;&#91;"CAFÉ-01"],&#91;"cafe-01"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAFÉ-01"],&#91;"cafe-01"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"cafe-01"],&#91;"CAFE-02"]]</code> |
| 12 <code>SELECT referencia FROM variantes WHERE referencia != 'CAFE-01' ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"camiseta-ñu"],&#91;"Camiseta-Nu"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"camiseta-ñu"],&#91;"Camiseta-Nu"],&#91;"CAFE-02"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU"],&#91;"camiseta-ñu"],&#91;"Camiseta-Nu"],&#91;"CAFÉ-01"],&#91;"CAFE-02"]]</code> |
| 13 <code>SELECT COUNT(DISTINCT referencia) as total FROM variantes;</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 14 <code>UPDATE variantes SET precio = 4 WHERE referencia = 'café-01';</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 15 <code>SELECT referencia, precio FROM variantes ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"camiseta-ñu","0"],&#91;"Camiseta-Nu","0"],&#91;"CAFÉ-01","4"],&#91;"cafe-01","4"],&#91;"CAFE-02","0"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"camiseta-ñu","0"],&#91;"Camiseta-Nu","0"],&#91;"CAFÉ-01","4"],&#91;"cafe-01","4"],&#91;"CAFE-02","0"]]</code> | <code>&#91;&#91;"CAMISETA-ÑU","12.5"],&#91;"camiseta-ñu","0"],&#91;"Camiseta-Nu","0"],&#91;"CAFÉ-01","3.2"],&#91;"cafe-01","0"],&#91;"CAFE-02","0"]]</code> |

### facturascripts: a reference that is longer than its column

FacturaScripts 2026.85, Core/Table/variantes.xml: referencia is character varying(30) and codbarras character varying(20).

Reasons: [warnings](#warnings), [insert-id](#insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 8 <code>INSERT INTO variantes (idproducto,referencia) VALUES (1,'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC ');</code> | id | <code>6</code> | <code>6</code> | <code>3</code> |
| 9 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Note","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Note","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 10 <code>INSERT IGNORE INTO variantes (idproducto,referencia) VALUES (1,'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD');</code> | id | <code>7</code> | <code>7</code> | <code>4</code> |
| 11 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 12 <code>SELECT idvariante, referencia, CHAR&#95;LENGTH(referencia) AS chars, LENGTH(referencia) AS bytes FROM variantes OR…</code> | rows | <code>&#91;&#91;"1","REF-0001","8","8"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"6","CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC","30","30"],&#91;"7","DDDDDDDDDDDDDDDDDDDD…</code> | <code>&#91;&#91;"1","REF-0001","8","8"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"6","CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC","30","30"],&#91;"7","DDDDDDDDDDDDDDDDDDDD…</code> | <code>&#91;&#91;"1","REF-0001","8","8"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"3","CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC","30","30"],&#91;"4","DDDDDDDDDDDDDDDDDDDD…</code> |

### facturascripts: what does not fit is cut when the mode is not strict

FacturaScripts 2026.85, the same table on a server without STRICT_TRANS_TABLES, which hosting providers still have.

Reasons: [warnings](#warnings), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 5 <code>ALTER TABLE variantes MODIFY &#96;referencia&#96; varchar(10) NOT NULL;</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |

### facturascripts: the totals of an invoice

FacturaScripts 2026.85, Core/Table/lineasfacturascli.xml, whose amounts are double precision, and the sums of Calculator and Subcuenta.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 10 <code>SELECT ROUND(pvptotal &#42; iva / 100, 2) AS cuota, ROUND(cantidad &#42; pvpunitario &#42; (100 - dtopor) / 100, 5) AS tot…</code> | rows | <code>&#91;&#91;"11.33","53.973"],&#91;"0.12","1.23457"],&#91;"-0.6","-15"],&#91;"0.02","0.1"],&#91;"0.04","0.2"]]</code> | <code>&#91;&#91;"11.33","53.97300"],&#91;"0.12","1.23457"],&#91;"-0.60","-15.00000"],&#91;"0.02","0.10000"],&#91;"0.04","0.20000"]]</code> | <code>&#91;&#91;"11.33","53.973"],&#91;"0.12","1.23457"],&#91;"-0.6","-15"],&#91;"0.02","0.1"],&#91;"0.04","0.2"]]</code> (as MySQL 8.4) |

### facturascripts: amounts in DECIMAL columns keep their scale

FacturaScripts 2026.85 plugins that declare numeric(12,2) amounts, and any application that stores money in DECIMAL.

Reasons: [decimal-display](#decimal-display), [result-types](#result-types), [column-limits](#column-limits).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>SELECT ROUND(importe &#42; tasaconv, 2) AS convertido, ROUND(importe / 3, 2) AS tercio, ROUND(importe) AS entero, …</code> | types | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","int","string"]</code> |
| 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cadena, COALESCE(gastos, 0) AS gastos, IF(im…</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.00 …</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0.00"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.…</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.0 EUR","-15.0","2.50","0.00"],&#91;"0.1 EUR","0.1","0.10","0.10"],&#91;"100.0 EU…</code> |
| 9 <code>SELECT ROUND(2.5) AS a, ROUND(-2.5) AS b, ROUND(1.005, 2) AS c, ROUND(2.675, 2) AS d, ROUND(1.45, 1) AS e, TRU…</code> | types | <code>&#91;"string","string","string","string","string","string","string","string","string"]</code> | <code>&#91;"string","string","string","string","string","string","string","string","string"]</code> | <code>&#91;"int","int","string","string","string","string","string","string","string"]</code> |
| 12 <code>INSERT INTO pagos (importe) VALUES (12345678901.23);</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 9 |
| 13 <code>UPDATE pagos SET gastos = 99999999999 WHERE id = 1;</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 14 <code>SELECT COUNT(&#42;) AS total, SUM(importe) AS importe FROM pagos;</code> | rows | <code>&#91;&#91;"8","147.09"]]</code> | <code>&#91;&#91;"8","147.09"]]</code> | <code>&#91;&#91;"9","12345679048.32"]]</code> |

### fulltext: a boolean search and its operators

Shared: MATCH (…) AGAINST (? IN BOOLEAN MODE) as a filter and as a value, as Moodle and a search form send it.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 57 <code>SELECT id, ROUND(MATCH (title, body) AGAINST (? IN BOOLEAN MODE), 4) AS score FROM articles WHERE MATCH (title…</code> | rows | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"2","0.3999"],&#91;"7","0.3999"],&#91;"8","0.2"]]</code> | <code>&#91;&#91;"1","1.2950"],&#91;"3","0.9998"],&#91;"2","0.3999"],&#91;"7","0.3999"],&#91;"8","0.2000"]]</code> | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"2","0.3999"],&#91;"7","0.3999"],&#91;"8","0.2"]]</code> (as MySQL 8.4) |

### fulltext: what a boolean search takes for a word

Shared: the texts that a visitor types in a search box, with their punctuation, digits and other alphabets.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 26 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | rows | <code>&#91;]</code> | <code>&#91;&#91;"5","1.3136094808578491"]]</code> | <code>&#91;]</code> (as MySQL 8.4) |
| 27 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | rows | <code>&#91;&#91;"8","0.8880301117897034"],&#91;"2","0.5920200943946838"],&#91;"4","0.5920200943946838"],&#91;"5","0.2960100471973419"]]</code> | <code>&#91;&#91;"5","0.7141907215118408"]]</code> | <code>&#91;&#91;"8","0.8880301117897034"],&#91;"2","0.5920200943946838"],&#91;"4","0.5920200943946838"],&#91;"5","0.2960100471973419"]]</code> (as MySQL 8.4) |

### fulltext: a search in natural language, sorted by its relevance

Omeka S and a site of its own: MATCH (…) AGAINST (?) in the WHERE and in the ORDER BY, with the id to break a tie.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 48 <code>SELECT id, ROUND(MATCH (title, body) AGAINST (?), 4) AS score FROM articles WHERE MATCH (title, body) AGAINST …</code> | rows | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"4","0.8951"]]</code> | <code>&#91;&#91;"1","1.2950"],&#91;"3","0.9998"],&#91;"4","0.8951"]]</code> | <code>&#91;&#91;"1","1.295"],&#91;"3","0.9998"],&#91;"4","0.8951"]]</code> (as MySQL 8.4) |

### fulltext: the mistakes of a search

Shared: what the servers refuse of a search, also when no row is looked at.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 50 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | answer | error 209 (HY000) | <code>&#91;&#91;"3","5.739017486572266"],&#91;"1","2.295606851577759"],&#91;"2","2.295606851577759"],&#91;"7","2.295606851577759"],&#91;"8","1.1478034257888794"]]</code> | error 209 (HY000) (as MySQL 8.4) |
| 51 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | error | <code>209</code> | <code>128</code> | <code>209</code> (as MySQL 8.4) |

### fulltext: the relevance after each write

Omeka S, FulltextSearch::save() and delete(): the same search before and after the rows of the table change.

Reasons: [fulltext-deleted-rows](#fulltext-deleted-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 15 <code>SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY …</code> | rows | <code>&#91;&#91;"2","0.7249524593353271"],&#91;"4","0.0906190574169159"]]</code> | <code>&#91;&#91;"2","0.7249524593353271"],&#91;"4","0.0906190574169159"]]</code> | <code>&#91;&#91;"2","0.7249524593353271"],&#91;"4","0.3624762296676636"]]</code> |
| 18 <code>SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY …</code> | rows | <code>&#91;&#91;"2","0.45528939366340637"],&#91;"1","0.000000003771856604828372"],&#91;"4","0.000000001885928302414186"]]</code> | <code>&#91;&#91;"2","0.45528939366340637"],&#91;"1","0.000000003771856604828372"],&#91;"4","0.000000001885928302414186"]]</code> | <code>&#91;&#91;"2","0.45528939366340637"],&#91;"1","0.062016263604164124"],&#91;"4","0.031008131802082062"]]</code> |

### fulltext: the start of a word that a row has in several words

Shared: word* on rows with several words that start like that, and in a search that also has a phrase.

Reasons: [fulltext-prefix](#fulltext-prefix).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 17 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | rows | <code>&#91;&#91;"16","0.7655295133590698"],&#91;"15","0.25517651438713074"]]</code> | <code>&#91;&#91;"16","0.7655295133590698"],&#91;"15","0.25517651438713074"]]</code> | <code>&#91;&#91;"15","0.25517651438713074"],&#91;"16","0.25517651438713074"]]</code> |
| 19 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | rows | <code>&#91;&#91;"1","1.5674073696136475"]]</code> | <code>&#91;&#91;"9","1.6311430931091309"],&#91;"1","1.5674073696136475"],&#91;"4","0.8155715465545654"]]</code> | <code>&#91;&#91;"9","1.6311430931091309"],&#91;"1","1.5674073696136475"],&#91;"4","0.8155715465545654"]]</code> (as MariaDB 11.8) |
| 20 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | rows | <code>&#91;&#91;"3","1.2758824825286865"],&#91;"1","0.5103530287742615"],&#91;"2","0.5103530287742615"],&#91;"7","0.5103530287742615"],&#91;"8","0.25517651438713074"]]</code> | <code>&#91;&#91;"3","1.2758824825286865"],&#91;"1","0.5103530287742615"],&#91;"7","0.5103530287742615"]]</code> | <code>&#91;&#91;"3","1.2758824825286865"],&#91;"1","0.5103530287742615"],&#91;"7","0.5103530287742615"]]</code> (as MariaDB 11.8) |

### fulltext: the columns that a search cannot have

Shared: a table or a column that is not there, one that two tables have, the columns of two tables, an expression, and the rows of a subquery that are not the ones of a table.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 27 <code>SELECT id FROM posts WHERE EXISTS (SELECT 1 FROM plain WHERE plain.id = posts.id AND MATCH (posts.title) AGAIN…</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"1"],&#91;"3"]]</code> | error 1210 (HY000) (as MySQL 8.4) |

### fulltext: a boolean search with a limit and without an order

Shared: MySQL 8.4 gives the rows that it indexed first when the search is all the WHERE and has no "+", "-" or phrase, and MariaDB the best ones.

Reasons: [fulltext-first-rows](#fulltext-first-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 9 <code>SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) LIMIT 1 ← &#91;"apple"]</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"8"]]</code> | <code>&#91;&#91;"8"]]</code> (as MariaDB 11.8) |

### fulltext: what a search cannot do yet

Shared: the words that a search adds on its own, and the words that only have to be near each other.

Reasons: [fulltext-unsupported](#fulltext-unsupported).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 15 <code>SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? WITH QUERY EXPANSION) ORDER BY id ← &#91;"kiwi"]</code> | answer | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"],&#91;"5"],&#91;"8"],&#91;"9"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"],&#91;"5"],&#91;"8"],&#91;"9"],&#91;"13"]]</code> | error 1235 (42000) |
| 16 <code>SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN NATURAL LANGUAGE MODE WITH QUERY EXPANSION) OR…</code> | answer | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"],&#91;"5"],&#91;"8"],&#91;"9"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"],&#91;"5"],&#91;"8"],&#91;"9"],&#91;"13"]]</code> | error 1235 (42000) |
| 17 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | answer | <code>&#91;&#91;"1","1.2950408458709717"]]</code> | <code>&#91;&#91;"1","1.2950408458709717"]]</code> | error 1235 (42000) |
| 18 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | answer | <code>&#91;&#91;"1","1.114091396331787"]]</code> | <code>&#91;&#91;"1","1.114091396331787"]]</code> | error 1235 (42000) |
| 19 <code>SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AG…</code> | answer | <code>&#91;&#91;"7","3.0271196365356445"]]</code> | <code>&#91;&#91;"7","3.0271196365356445"]]</code> | error 1235 (42000) |

### limits: spaces after the length are cut, and IGNORE cuts the rest

Limits: a form field that is pasted with spaces, and the INSERT IGNORE of an import.

Reasons: [warnings](#warnings).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SHOW WARNINGS</code> | rows | <code>&#91;&#91;"Note","1265","Data truncated for column 'title' at row 1"]]</code> | <code>&#91;&#91;"Note","1265","Data truncated for column 'title' at row 1"]]</code> | <code>&#91;]</code> |
| 10 <code>SHOW WARNINGS</code> | rows | <code>&#91;&#91;"Warning","1265","Data truncated for column 'hash' at row 1"],&#91;"Warning","1265","Data truncated for column 'title' at row 1"]]</code> | <code>&#91;&#91;"Warning","1265","Data truncated for column 'hash' at row 1"],&#91;"Warning","1265","Data truncated for column 'title' at row 1"]]</code> | <code>&#91;]</code> |

### limits: a text that is copied from a column into a shorter one

Limits: MySQL copies a column into another one, and the rows of a temporary table into the table that a query reads and fills, without looking at what it cuts.

Reasons: [copied-text](#copied-text).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>UPDATE drafts SET short = title WHERE id = 1</code> | answer | error 1265 (01000) | 1 affected, id 0 | 1 affected, id 0 (as MariaDB 11.8) |
| 3 <code>UPDATE drafts SET short = title WHERE id = 2</code> | error | <code>1265</code> | <code>1406</code> | <code>1406</code> (as MariaDB 11.8) |
| 3 <code>UPDATE drafts SET short = title WHERE id = 2</code> | state | <code>"01000"</code> | <code>"22001"</code> | <code>"22001"</code> (as MariaDB 11.8) |
| 4 <code>INSERT INTO drafts (id, short) SELECT id + 10, title FROM drafts WHERE id = 2</code> | error | <code>1265</code> | <code>1406</code> | <code>1406</code> (as MariaDB 11.8) |
| 4 <code>INSERT INTO drafts (id, short) SELECT id + 10, title FROM drafts WHERE id = 2</code> | state | <code>"01000"</code> | <code>"22001"</code> | <code>"22001"</code> (as MariaDB 11.8) |
| 6 <code>INSERT INTO drafts (id, short) SELECT id + 30, CONCAT(title, 'x') FROM drafts WHERE id &lt; 3</code> | error | <code>1265</code> | <code>1406</code> | <code>1406</code> (as MariaDB 11.8) |
| 6 <code>INSERT INTO drafts (id, short) SELECT id + 30, CONCAT(title, 'x') FROM drafts WHERE id &lt; 3</code> | state | <code>"01000"</code> | <code>"22001"</code> | <code>"22001"</code> (as MariaDB 11.8) |
| 7 <code>SELECT id, CONCAT('&#91;', short, ']') AS short FROM drafts ORDER BY id</code> | rows | <code>&#91;&#91;"1",null],&#91;"2",null]]</code> | <code>&#91;&#91;"1","&#91;abcde]"],&#91;"2",null]]</code> | <code>&#91;&#91;"1","&#91;abcde]"],&#91;"2",null]]</code> (as MariaDB 11.8) |

### limits: a text is cut to its column when the mode is not strict

Limits: the same writes on a server without STRICT_TRANS_TABLES.

Reasons: [cut-then-read](#cut-then-read).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 15 <code>SELECT title, body FROM notes WHERE id = 4</code> | rows | <code>&#91;&#91;"longt","longt"]]</code> | <code>&#91;&#91;"longt","longt"]]</code> | <code>&#91;&#91;"longt","longtoolo"]]</code> |

### limits: a column is not made smaller than what it holds

Limits: what xmldb, DbUpdater and a Doctrine migration write to change the size of a column, with rows that do not fit it.

Reasons: [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>ALTER TABLE people MODIFY name VARCHAR(12) NOT NULL</code> | affected | <code>3</code> | <code>3</code> | <code>0</code> |
| 8 <code>ALTER TABLE people MODIFY age SMALLINT</code> | affected | <code>3</code> | <code>3</code> | <code>0</code> |
| 11 <code>ALTER TABLE people MODIFY balance DECIMAL(6,3)</code> | affected | <code>3</code> | <code>3</code> | <code>0</code> |
| 30 <code>ALTER TABLE empty&#95;one CHANGE name label CHAR(1), MODIFY n TINYINT UNSIGNED</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |

### limits: a column that is made smaller cuts what it holds when the mode is not strict

Limits: the same changes on a server without STRICT_TRANS_TABLES.

Reasons: [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>ALTER TABLE people MODIFY age TINYINT, MODIFY points SMALLINT UNSIGNED, MODIFY balance DECIMAL(4,2), MODIFY ha…</code> | affected | <code>3</code> | <code>3</code> | <code>0</code> |
| 8 <code>ALTER TABLE people CHANGE name short VARCHAR(3) NOT NULL</code> | affected | <code>3</code> | <code>3</code> | <code>0</code> |

### limits: what is not measured

Limits: the range of a number, the bytes of a TEXT and what a text has after a NUL character, which the engine does not look at, so that the baseline tells it.

Reasons: [column-limits](#column-limits), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO counts (id, small) VALUES (2, 128)</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 3 <code>INSERT INTO counts (id, positive) VALUES (3, -1)</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 4 <code>INSERT INTO counts (id, price) VALUES (4, 1000)</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 5 <code>UPDATE counts SET small = small + 1 WHERE id = 1</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 6 <code>INSERT INTO counts (id, short) VALUES (5, REPEAT('a', 256))</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 7 <code>INSERT INTO counts (id, raw) VALUES (6, REPEAT('b', 256))</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 8 <code>SELECT id, small, positive, CHAR&#95;LENGTH(short) AS short, LENGTH(raw) AS raw FROM counts ORDER BY id</code> | rows | <code>&#91;&#91;"1","127","0","255","255"]]</code> | <code>&#91;&#91;"1","127","0","255","255"]]</code> | <code>&#91;&#91;"1","128","0","255","255"],&#91;"2","128",null,null,null],&#91;"3",null,"-1",null,null],&#91;"4",null,null,null,null],&#91;"5",null,null,"256",null],&#91;"6",null,null,…</code> |
| 9 <code>ALTER TABLE counts MODIFY price DECIMAL(6,1)</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 10 <code>SELECT price = 1000 AS rounded, price = 999.99 AS kept FROM counts WHERE id = 1</code> | rows | <code>&#91;&#91;"1","0"]]</code> | <code>&#91;&#91;"1","0"]]</code> | <code>&#91;&#91;"0","1"]]</code> |
| 12 <code>INSERT INTO codes VALUES (1, CONCAT('a', CHAR(0), 'bcdef'))</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 13 <code>SELECT id, HEX(code) AS code FROM codes</code> | rows | <code>&#91;]</code> | <code>&#91;]</code> | <code>&#91;&#91;"1","61006263646566"]]</code> |

### limits: an ALTER TABLE looks at the rows only of a column that it makes smaller

Limits: the upgrades of the three applications rename columns and give them longer types with CHANGE and MODIFY.

Reasons: [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 4 <code>ALTER TABLE people CHANGE AGE years BIGINT</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 5 <code>ALTER TABLE people MODIFY code VARCHAR(4), MODIFY hash VARBINARY(8)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 15 <code>ALTER TABLE people CHANGE bio summary VARCHAR(5), MODIFY years VARCHAR(2), CHANGE code label CHAR(4) NOT NULL</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |

### limits: an ALTER TABLE on a table with CHECK constraints of its own

Limits: the constraints that an application declares have to hold for the rows that an ALTER TABLE cuts.

Reasons: [check-constraint-error](#check-constraint-error), [new-check-unseen](#new-check-unseen), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>ALTER TABLE stock MODIFY n TINYINT</code> | error | <code>3819</code> | <code>4025</code> | <code>19</code> |
| 2 <code>ALTER TABLE stock MODIFY n TINYINT</code> | state | <code>"HY000"</code> | <code>"23000"</code> | <code>"23000"</code> (as MariaDB 11.8) |
| 4 <code>ALTER TABLE stock MODIFY name VARCHAR(3), ADD CONSTRAINT positive CHECK (n &gt;= 0)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 6 <code>INSERT INTO stock VALUES (3, -1, 'x')</code> | error | <code>3819</code> | <code>4025</code> | <code>19</code> |
| 6 <code>INSERT INTO stock VALUES (3, -1, 'x')</code> | state | <code>"HY000"</code> | <code>"23000"</code> | <code>"23000"</code> (as MariaDB 11.8) |
| 12 <code>ALTER TABLE stock MODIFY name VARCHAR(2), ADD CONSTRAINT small CHECK (n &lt; 1000)</code> | answer | error 3819 (HY000) | error 4025 (23000) | 0 affected, id 0 |
| 13 <code>SELECT id, name, n FROM stock ORDER BY id</code> | rows | <code>&#91;&#91;"1","abc","300"],&#91;"2","ab","3000"]]</code> | <code>&#91;&#91;"1","abc","300"],&#91;"2","ab","3000"]]</code> | <code>&#91;&#91;"1","ab","300"],&#91;"2","ab","3000"]]</code> |

### limits: a default that is longer than its column is refused

Limits: both servers answer 1067 to the CREATE TABLE and to the ALTER TABLE, and MariaDB also when only the spaces at the end of the default of a VARCHAR are too many.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 12 <code>CREATE TABLE spaced (id INT PRIMARY KEY, name VARCHAR(3) DEFAULT 'abc ')</code> | answer | 0 affected, id 0 | error 1067 (42000) | 0 affected, id 0 (as MySQL 8.4) |
| 13 <code>INSERT INTO spaced (id) VALUES (1)</code> | answer | 1 affected, id 0 | error 1146 (42S02) | 1 affected, id 0 (as MySQL 8.4) |
| 14 <code>SELECT CONCAT('&#91;', name, ']') AS name FROM spaced</code> | answer | <code>&#91;&#91;"&#91;abc]"]]</code> | error 1146 (42S02) | <code>&#91;&#91;"&#91;abc]"]]</code> (as MySQL 8.4) |

### limits: a number that is written into a text column

Limits: SQLite and MySQL do not write the same text for a number with decimals or an exponent, and the text is what is measured.

Reasons: [number-as-text](#number-as-text).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 1 <code>INSERT INTO amounts VALUES (1, 1e3)</code> | answer | 1 affected, id 0 | 1 affected, id 0 | error 1406 (22001) |
| 2 <code>INSERT INTO amounts VALUES (3, 100 / 4)</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 5 <code>SELECT &#42; FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"1","1000"],&#91;"4","1.5"],&#91;"5","12345"]]</code> | <code>&#91;&#91;"1","1000"],&#91;"4","1.5"],&#91;"5","12345"]]</code> | <code>&#91;&#91;"3","25.0"],&#91;"4","1.5"],&#91;"5","12345"]]</code> |

### moodle: sql_equal() with and without the case and the accents [scan]

Moodle 5.3, lib/dml/tests/dml_test.php, test_sql_equal(), with what mysqli_native_moodle_database::sql_equal() writes.

Reasons: [unicode-equality](#unicode-equality).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 12 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name = ? ← &#91;"one"]</code> | rows | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"]]</code> |
| 13 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name &lt;&gt; ? ← &#91;"one"]</code> | rows | <code>&#91;&#91;"3","two","TWO"]]</code> | <code>&#91;&#91;"3","two","TWO"]]</code> | <code>&#91;&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> |
| 14 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name = name2</code> | rows | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"]]</code> |

### moodle: sql_equal() with and without the case and the accents [indexed]

Moodle 5.3, lib/dml/tests/dml_test.php, test_sql_equal(), with what mysqli_native_moodle_database::sql_equal() writes.

Reasons: [unicode-equality](#unicode-equality).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 12 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name = ? ← &#91;"one"]</code> | rows | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"]]</code> |
| 13 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name &lt;&gt; ? ← &#91;"one"]</code> | rows | <code>&#91;&#91;"3","two","TWO"]]</code> | <code>&#91;&#91;"3","two","TWO"]]</code> | <code>&#91;&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> |
| 14 <code>SELECT &#42; FROM mdl&#95;test&#95;table1 WHERE name = name2</code> | rows | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"],&#91;"4","öne","one"],&#91;"5","öne","ÖNE"]]</code> | <code>&#91;&#91;"1","one","one"],&#91;"2","ONE","ONE"],&#91;"3","two","TWO"]]</code> |

### moodle: change_field_precision() refuses to cut what a column holds

Moodle 5.3, lib/ddl/tests/ddl_test.php, test_change_field_precision(), with what mysql_sql_generator writes.

Reasons: [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN intro LONGTEXT COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 4 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 7 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN grade DECIMAL(10,2)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 8 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 9 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN userid MEDIUMINT(6)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |

### omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB

Omeka S 4.3.0 with Mapping 2.4.2: a feature next to the edge of the radius. MySQL draws the circle with 32 points and MariaDB with more.

Reasons: [spatial-functions](#spatial-functions), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS kind, ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;B…</code> | rows | <code>&#91;&#91;"POLYGON","33"]]</code> | <code>&#91;&#91;"POLYGON","127"]]</code> | <code>&#91;&#91;"POLYGON","33"]]</code> (as MySQL 8.4) |
| 1 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;GeomFromText('POINT(0.9912 0.0976)')) AS …</code> | rows | <code>&#91;&#91;"0","1","0"]]</code> | <code>&#91;&#91;"1","1","0"]]</code> | <code>&#91;&#91;"0","1","0"]]</code> (as MySQL 8.4) |
| 2 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 0)) AS no&#95;radius, ST&#95;SRID(ST&#95;Buffer(ST&#95;GeomFromText(…</code> | answer | <code>&#91;&#91;"POINT(1 2)","4326"]]</code> | <code>&#91;&#91;"POINT(1 2)","0"]]</code> | error 1235 (42000) |
| 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1)) AS negative</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"GEOMETRYCOLLECTION EMPTY"]]</code> | error 1210 (HY000) (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('POINT(1 1)', 4326)) AS two&#95;reference&#95;syst…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"]]</code> | error 3033 (HY000) (as MySQL 8.4) |

### omeka: a property that is exactly a text, or is not [scan]

Omeka S 4.3.0, AbstractResourceEntityAdapter::buildPropertyQuery(), types "eq" and "neq", reduced to the tables it reads.

Reasons: [unicode-equality](#unicode-equality).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 4 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> |
| 5 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"2"],&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> |
| 6 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"5"],&#91;"6"]]</code> | <code>&#91;&#91;"5"],&#91;"6"]]</code> | <code>&#91;&#91;"5"]]</code> |
| 7 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"7"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"7"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"6"],&#91;"7"]]</code> |
| 9 <code>SELECT v0&#95;.value AS value&#95;0, COUNT(&#42;) AS sclr&#95;1 FROM value v0&#95; WHERE v0&#95;.property&#95;id = 1 GROUP BY v0&#95;.value OR…</code> | rows | <code>&#91;&#91;"Jose","3"],&#91;"Strasse","2"],&#91;"Josefa","1"],&#91;null,"1"]]</code> | <code>&#91;&#91;"Jose","3"],&#91;"Strasse","2"],&#91;"Josefa","1"],&#91;null,"1"]]</code> | <code>&#91;&#91;"Jose","2"],&#91;"José","1"],&#91;"Josefa","1"],&#91;"Strasse","1"],&#91;"Straße","1"],&#91;null,"1"]]</code> |
| 10 <code>SELECT COUNT(DISTINCT v0&#95;.value) AS sclr&#95;0 FROM value v0&#95;</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"5"]]</code> |

### omeka: a property that is exactly a text, or is not [indexed]

Omeka S 4.3.0, AbstractResourceEntityAdapter::buildPropertyQuery(), types "eq" and "neq", reduced to the tables it reads.

Reasons: [unicode-equality](#unicode-equality).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 4 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> |
| 5 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"2"],&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"]]</code> |
| 6 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"5"],&#91;"6"]]</code> | <code>&#91;&#91;"5"],&#91;"6"]]</code> | <code>&#91;&#91;"5"]]</code> |
| 7 <code>SELECT r0&#95;.id AS id&#95;0 FROM resource r0&#95; LEFT JOIN value v1&#95; ON r0&#95;.id = v1&#95;.resource&#95;id AND (v1&#95;.property&#95;id =…</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"7"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"7"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"6"],&#91;"7"]]</code> |
| 9 <code>SELECT v0&#95;.value AS value&#95;0, COUNT(&#42;) AS sclr&#95;1 FROM value v0&#95; WHERE v0&#95;.property&#95;id = 1 GROUP BY v0&#95;.value OR…</code> | rows | <code>&#91;&#91;"Jose","3"],&#91;"Strasse","2"],&#91;"Josefa","1"],&#91;null,"1"]]</code> | <code>&#91;&#91;"Jose","3"],&#91;"Strasse","2"],&#91;"Josefa","1"],&#91;null,"1"]]</code> | <code>&#91;&#91;"Jose","2"],&#91;"José","1"],&#91;"Josefa","1"],&#91;"Strasse","1"],&#91;"Straße","1"],&#91;null,"1"]]</code> |
| 10 <code>SELECT COUNT(DISTINCT v0&#95;.value) AS sclr&#95;0 FROM value v0&#95;</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"5"]]</code> |

### shared: texts are equal under the collation of their column [scan]

Shared: utf8mb4_unicode_ci is the collation of Moodle and Omeka S, and the other ones are what a site may have chosen.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [text-functions](#text-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM people WHERE name = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 3 <code>SELECT id FROM people WHERE name &lt;&gt; 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> |
| 4 <code>SELECT id FROM people WHERE name IN ('pena', 'STRASSE', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"11"],&#91;"12"]]</code> | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"11"],&#91;"12"]]</code> | <code>&#91;&#91;"6"],&#91;"8"],&#91;"12"]]</code> |
| 5 <code>SELECT id FROM people WHERE name NOT IN ('pena', 'STRASSE', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"9"],&#91;"10"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"9"],&#91;"10"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"],&#91;"7"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"13"]]</code> |
| 6 <code>SELECT id FROM people WHERE plain = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 7 <code>SELECT id FROM people WHERE plain IN ('strasse', 'istanbul', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"8"],&#91;"9"],&#91;"10"],&#91;"12"]]</code> | <code>&#91;&#91;"8"],&#91;"9"],&#91;"10"],&#91;"12"]]</code> | <code>&#91;&#91;"8"],&#91;"10"],&#91;"12"]]</code> |
| 9 <code>SELECT id FROM people WHERE spanish = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 10 <code>SELECT id FROM people WHERE bytes = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"4"]]</code> | <code>&#91;&#91;"4"]]</code> | <code>&#91;]</code> |
| 12 <code>SELECT id FROM people WHERE name = 'jose' COLLATE utf8mb4&#95;bin ORDER BY id</code> | rows | <code>&#91;&#91;"4"]]</code> | <code>&#91;&#91;"4"]]</code> | <code>&#91;]</code> |
| 14 <code>SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.name AND a.id &lt; b.id ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"1","3"],&#91;"1","4"],&#91;"2","3"],&#91;"2","4"],&#91;"3","4"],&#91;"5","6"],&#91;"7","8"],&#91;"9","10"],&#91;"11","12"]]</code> | <code>&#91;&#91;"1","2"],&#91;"1","3"],&#91;"1","4"],&#91;"2","3"],&#91;"2","4"],&#91;"3","4"],&#91;"5","6"],&#91;"7","8"],&#91;"9","10"],&#91;"11","12"]]</code> | <code>&#91;&#91;"2","3"]]</code> |
| 15 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM people GROUP BY name ORDER BY first</code> | rows | <code>&#91;&#91;"1","4"],&#91;"5","2"],&#91;"7","2"],&#91;"9","2"],&#91;"11","2"],&#91;"13","1"]]</code> | <code>&#91;&#91;"1","4"],&#91;"5","2"],&#91;"7","2"],&#91;"9","2"],&#91;"11","2"],&#91;"13","1"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","2"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"],&#91;"10","1"],&#91;"11","1"],&#91;"12","1"],&#91;"13","1"]]</code> |
| 16 <code>SELECT COUNT(DISTINCT name) AS names, COUNT(DISTINCT plain) AS plains, COUNT(DISTINCT spanish) AS spanishes, C…</code> | rows | <code>&#91;&#91;"6","8","7","13"]]</code> | <code>&#91;&#91;"6","8","7","13"]]</code> | <code>&#91;&#91;"12","12","12","13"]]</code> |
| 17 <code>SELECT COUNT(&#42;) AS names FROM (SELECT DISTINCT name FROM people) AS d</code> | rows | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"12"]]</code> |
| 18 <code>SELECT COUNT(&#42;) AS both&#95;ways FROM (SELECT name FROM people WHERE id &lt; 4 UNION SELECT name FROM people WHERE id…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 20 <code>SELECT MAX(name) AS last, MIN(name) AS first FROM people WHERE id &lt; 5</code> | rows | <code>&#91;&#91;"José","José"]]</code> | <code>&#91;&#91;"José","José"]]</code> | <code>&#91;&#91;"José","Jose"]]</code> |

### shared: texts are equal under the collation of their column [indexed]

Shared: utf8mb4_unicode_ci is the collation of Moodle and Omeka S, and the other ones are what a site may have chosen.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [text-functions](#text-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM people WHERE name = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 3 <code>SELECT id FROM people WHERE name &lt;&gt; 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"4"],&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"12"],&#91;"13"]]</code> |
| 4 <code>SELECT id FROM people WHERE name IN ('pena', 'STRASSE', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"11"],&#91;"12"]]</code> | <code>&#91;&#91;"5"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"11"],&#91;"12"]]</code> | <code>&#91;&#91;"6"],&#91;"8"],&#91;"12"]]</code> |
| 5 <code>SELECT id FROM people WHERE name NOT IN ('pena', 'STRASSE', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"9"],&#91;"10"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"9"],&#91;"10"],&#91;"13"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"],&#91;"7"],&#91;"9"],&#91;"10"],&#91;"11"],&#91;"13"]]</code> |
| 6 <code>SELECT id FROM people WHERE plain = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 7 <code>SELECT id FROM people WHERE plain IN ('strasse', 'istanbul', 'coeur') ORDER BY id</code> | rows | <code>&#91;&#91;"8"],&#91;"9"],&#91;"10"],&#91;"12"]]</code> | <code>&#91;&#91;"8"],&#91;"9"],&#91;"10"],&#91;"12"]]</code> | <code>&#91;&#91;"8"],&#91;"10"],&#91;"12"]]</code> |
| 9 <code>SELECT id FROM people WHERE spanish = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 10 <code>SELECT id FROM people WHERE bytes = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"4"]]</code> | <code>&#91;&#91;"4"]]</code> | <code>&#91;]</code> |
| 12 <code>SELECT id FROM people WHERE name = 'jose' COLLATE utf8mb4&#95;bin ORDER BY id</code> | rows | <code>&#91;&#91;"4"]]</code> | <code>&#91;&#91;"4"]]</code> | <code>&#91;]</code> |
| 14 <code>SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.name AND a.id &lt; b.id ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"1","3"],&#91;"1","4"],&#91;"2","3"],&#91;"2","4"],&#91;"3","4"],&#91;"5","6"],&#91;"7","8"],&#91;"9","10"],&#91;"11","12"]]</code> | <code>&#91;&#91;"1","2"],&#91;"1","3"],&#91;"1","4"],&#91;"2","3"],&#91;"2","4"],&#91;"3","4"],&#91;"5","6"],&#91;"7","8"],&#91;"9","10"],&#91;"11","12"]]</code> | <code>&#91;&#91;"2","3"]]</code> |
| 15 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM people GROUP BY name ORDER BY first</code> | rows | <code>&#91;&#91;"1","4"],&#91;"5","2"],&#91;"7","2"],&#91;"9","2"],&#91;"11","2"],&#91;"13","1"]]</code> | <code>&#91;&#91;"1","4"],&#91;"5","2"],&#91;"7","2"],&#91;"9","2"],&#91;"11","2"],&#91;"13","1"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","2"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"],&#91;"10","1"],&#91;"11","1"],&#91;"12","1"],&#91;"13","1"]]</code> |
| 16 <code>SELECT COUNT(DISTINCT name) AS names, COUNT(DISTINCT plain) AS plains, COUNT(DISTINCT spanish) AS spanishes, C…</code> | rows | <code>&#91;&#91;"6","8","7","13"]]</code> | <code>&#91;&#91;"6","8","7","13"]]</code> | <code>&#91;&#91;"12","12","12","13"]]</code> |
| 17 <code>SELECT COUNT(&#42;) AS names FROM (SELECT DISTINCT name FROM people) AS d</code> | rows | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"12"]]</code> |
| 18 <code>SELECT COUNT(&#42;) AS both&#95;ways FROM (SELECT name FROM people WHERE id &lt; 4 UNION SELECT name FROM people WHERE id…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 20 <code>SELECT MAX(name) AS last, MIN(name) AS first FROM people WHERE id &lt; 5</code> | rows | <code>&#91;&#91;"José","José"]]</code> | <code>&#91;&#91;"José","José"]]</code> | <code>&#91;&#91;"José","Jose"]]</code> |

### shared: a unique key refuses what its collation takes for the same text

Shared: mdl_user.username, the titles of Omeka S vocabularies and the references of FacturaScripts are all unique texts.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [replace-affected-rows](#replace-affected-rows), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO tags (name, code) VALUES ('jose', 'b')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 2 |
| 3 <code>INSERT INTO tags (name, code) VALUES ('JOSÉ', 'c')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 4 <code>INSERT INTO tags (name, code) VALUES ('José ', 'd')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 4 |
| 8 <code>INSERT INTO tags (name, code) VALUES ('jose', 'g') ON DUPLICATE KEY UPDATE code = 'h'</code> | id | <code>1</code> | <code>1</code> | <code>2</code> |
| 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | id | <code>10</code> | <code>10</code> | <code>9</code> |
| 11 <code>SELECT id, name, code FROM tags ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","a"],&#91;"2","jose","h"],&#91;"3","JOSÉ","c"],&#91;"4","José ","d"],&#91;"7","Pepe","f"],&#91;"9","JOSEFA","i"]]</code> |

### shared: two literals are equal under the collation of the connection

Shared: a comparison without a column, which MySQL 8.4 makes with utf8mb4_general_ci when PDO asks for utf8mb4, and MariaDB 11.8 with utf8mb4_uca1400_ai_ci.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [text-functions](#text-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT 'José' = 'jose' AS accent, 'a' = 'A' AS letter&#95;case, 'ß' = 'ss' AS sharp&#95;s, 'œ' = 'oe' AS ligature, 'ı'…</code> | rows | <code>&#91;&#91;"1","1","0","0","1","1"]]</code> | <code>&#91;&#91;"1","1","1","1","0","1"]]</code> | <code>&#91;&#91;"0","1","0","0","0","0"]]</code> |
| 1 <code>SELECT 'José' = 'jose' COLLATE utf8mb4&#95;unicode&#95;ci AS accent, 'ß' = 'ss' COLLATE utf8mb4&#95;unicode&#95;ci AS sharp&#95;s,…</code> | rows | <code>&#91;&#91;"1","1","1","0","1","0"]]</code> | <code>&#91;&#91;"1","1","1","0","1","0"]]</code> | <code>&#91;&#91;"1","0","0","0","0","0"]]</code> |
| 2 <code>SELECT 'José' LIKE 'jose' AS accent, 'Straße' LIKE 'strasse' AS sharp&#95;s, STRCMP('José', 'jose') AS compared, F…</code> | rows | <code>&#91;&#91;"1","0","0","2"]]</code> | <code>&#91;&#91;"1","0","0","2"]]</code> | direct: <code>&#91;&#91;"0","0","1","0"]]</code><br>translated: <code>&#91;&#91;"1","0","1","0"]]</code> |

### shared: what a write tells its caller

Shared: mysqli::$affected_rows and $insert_id, PDOStatement::rowCount() and LAST_INSERT_ID() after each kind of write.

Reasons: [unused-ids](#unused-ids).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 18 <code>INSERT INTO counters (k, v) SELECT CONCAT(k, k), v FROM counters WHERE k IN ('a', 'b')</code> | id | <code>203</code> | <code>203</code> | <code>202</code> |
| 19 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"203"]]</code> | <code>&#91;&#91;"203"]]</code> | <code>&#91;&#91;"202"]]</code> |
| 20 <code>SELECT id, k, v FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"203","aa","2"],&#91;"204","bb","2"]]</code> | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"203","aa","2"],&#91;"204","bb","2"]]</code> | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"202","aa","2"],&#91;"203","bb","2"]]</code> |

### shared: an upsert tells whether it inserted, changed or left the row

Shared: INSERT … ON DUPLICATE KEY UPDATE, REPLACE and INSERT IGNORE, as the caches and the settings of the three applications write.

Reasons: [replace-affected-rows](#replace-affected-rows), [unused-ids](#unused-ids).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 7 <code>INSERT INTO counters (k, v) VALUES ('a', 6), ('y', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | id | <code>6</code> | <code>6</code> | <code>7</code> |
| 8 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"7"]]</code> |
| 12 <code>REPLACE INTO counters (k, v) VALUES ('a', 8)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 15 <code>REPLACE INTO counters (id, k, v) VALUES (2, 'b', 1)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 18 <code>INSERT IGNORE INTO counters (k, v) VALUES ('b', 3), ('w', 3)</code> | id | <code>13</code> | <code>13</code> | <code>14</code> |
| 19 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"13"]]</code> | <code>&#91;&#91;"13"]]</code> | <code>&#91;&#91;"14"]]</code> |
| 20 <code>SELECT id, k, v FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"6","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"13","w","3"]]</code> | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"6","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"13","w","3"]]</code> | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"7","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"14","w","3"]]</code> |

### shared: an id that a transaction took is not given again

Shared: a request that fails after an INSERT, and the next one.

Reasons: [unused-ids](#unused-ids).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>INSERT INTO counters (k) VALUES ('c')</code> | id | <code>3</code> | <code>3</code> | <code>2</code> |
| 6 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 8 <code>INSERT INTO counters (k) VALUES ('d')</code> | id | <code>5</code> | <code>5</code> | <code>3</code> |
| 9 <code>SELECT id, k FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"1","a"],&#91;"3","c"],&#91;"5","d"]]</code> | <code>&#91;&#91;"1","a"],&#91;"3","c"],&#91;"5","d"]]</code> | <code>&#91;&#91;"1","a"],&#91;"2","c"],&#91;"3","d"]]</code> |

### shared: the database is the same after it is opened again

Shared: a Playground keeps the SQLite file of a site in the browser, and reads it again at the next visit.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 7 <code>INSERT INTO kept (name) VALUES ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 9 <code>INSERT INTO kept (name, code) VALUES ('Zoë', 'a')</code> | id | <code>5</code> | <code>5</code> | <code>4</code> |
| 10 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"4"]]</code> |
| 11 <code>SELECT id FROM kept WHERE name = 'pena' OR code = 'a' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"]]</code> |
| 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"3","jose","0.00"],&#91;"4","Zoë","0.00"]]</code> |

### shared: the names and the types of the columns of a result

Shared: the keys of the rows that mysqli and PDO give, which the applications read by name.

Reasons: [result-types](#result-types).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT COUNT(&#42;), MAX(id), SUM(id), AVG(id), SUM(score), SUM(price), 'x', 1 + 1, id &#42; 2, n.title, n.title AS t,…</code> | types | <code>&#91;"int","int","string","string","float","string","string","int","int","string","string","string","null","int","int"]</code> | <code>&#91;"int","int","string","string","float","string","string","int","int","string","string","string","null","int","int"]</code> | <code>&#91;"int","int","int","string","float","string","string","int","int","string","string","string","null","int","int"]</code> |
| 4 <code>SELECT COUNT(&#42;) AS total, MIN(made) AS first, DATE(made) AS day, YEAR(made) AS year, CONCAT(title, id) AS code…</code> | types | <code>&#91;"int","string","string","string","string","string","string","int"]</code> | <code>&#91;"int","string","string","int","string","string","string","int"]</code> | <code>&#91;"int","string","string","int","string","string","string","int"]</code> (as MariaDB 11.8) |

### spatial: the polygon around a point has 32 corners in MySQL

Omeka S 4.3.0 with Mapping 2.4.2: what ST_Buffer() gives to ST_Intersects() in its searches. A feature between two corners of the polygon is within the radius and is not found.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS corners</code> | rows | <code>&#91;&#91;"POLYGON((1 0,0.9807852804032312 0.19509032201612436,0.9238795325112882 0.3826834323650863,0.8314696123025472 0.5555702330195993,0.7071067811865499 …</code> | <code>&#91;&#91;"POLYGON((0 -1,-0.04906767432741802 -0.9987954562051724,-0.0980171403295606 -0.9951847266721968,-0.1467304744553618 -0.989176509964781,-0.1950903220…</code> | <code>&#91;&#91;"POLYGON((1 0,0.9807852804032312 0.19509032201612436,0.9238795325112882 0.3826834323650863,0.8314696123025472 0.5555702330195993,0.7071067811865499 …</code> (as MySQL 8.4) |
| 1 <code>SELECT HEX(ST&#95;AsBinary(ST&#95;Buffer(ST&#95;GeomFromText('POINT(-16.2507843 28.4671780)'), '0.17966305541376168'))) AS…</code> | rows | <code>&#91;&#91;"01030000000100000021000000788C7B00351230C0236937FA98773C40D1445F3E171330C0AFD76A0C92803C40DEE94946B51530C031C72DD832893C4035BE8258F51930C05CBB817B2…</code> | <code>&#91;&#91;"0103000000010000007F000000AAD95E66334030C0F11B54949A493C40C9F46724754230C0BDA61EC3A8493C4002F8217EB54430C0AE12BF46D3493C40338A1910F34630C06B27FD041…</code> | <code>&#91;&#91;"01030000000100000021000000788C7B00351230C0236937FA98773C40D1445F3E171330C0AFD76A0C92803C40DEE94946B51530C031C72DD832893C4035BE8258F51930C05CBB817B2…</code> (as MySQL 8.4) |
| 2 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS kind, ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;B…</code> | rows | <code>&#91;&#91;"POLYGON","33","0","545"]]</code> | <code>&#91;&#91;"POLYGON","127","0","2049"]]</code> | <code>&#91;&#91;"POLYGON","33","0","545"]]</code> (as MySQL 8.4) |
| 3 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;GeomFromText('POINT(1 0)')) AS first&#95;corn…</code> | rows | <code>&#91;&#91;"1","1","1","1","0","0","0"]]</code> | <code>&#91;&#91;"1","0","0","1","1","1","0"]]</code> | <code>&#91;&#91;"1","1","1","1","0","0","0"]]</code> (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;GeomFromText('LINESTRING(2 0,0.9903 0.097…</code> | rows | <code>&#91;&#91;"1","0","1","1","0","0"]]</code> | <code>&#91;&#91;"1","1","1","1","1","0"]]</code> | <code>&#91;&#91;"1","0","1","1","0","0"]]</code> (as MySQL 8.4) |

### spatial: the radius of a buffer

Omeka S 4.3.0 with Mapping 2.4.2: the radius is what the visitor wrote, divided by the length of a degree.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText(?), ?) = ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 0.5) AS as&#95;a&#95;text, ST&#95;NumPo…</code> | rows | <code>&#91;&#91;"1","33"]]</code> | <code>&#91;&#91;"1","127"]]</code> | <code>&#91;&#91;"1","33"]]</code> (as MySQL 8.4) |
| 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 1e-11)) AS as&#95;good&#95;as&#95;zero</code> | rows | <code>&#91;&#91;"POINT(1 2)"]]</code> | <code>&#91;&#91;"POLYGON((1 1.99999999999,0.9999999999995093 1.999999999990012,0.9999999999990198 1.9999999999900482,0.9999999999985327 1.9999999999901081,0.9999999…</code> | <code>&#91;&#91;"POINT(1 2)"]]</code> (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1e-11)) AS as&#95;good&#95;as&#95;zero</code> | rows | <code>&#91;&#91;"POINT(1 2)"]]</code> | <code>&#91;&#91;"GEOMETRYCOLLECTION EMPTY"]]</code> | <code>&#91;&#91;"POINT(1 2)"]]</code> (as MySQL 8.4) |
| 5 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 1.1e-11)) AS too&#95;small</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> | error 3035 (HY000) (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 8.434e-9)) AS too&#95;small</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> | error 3035 (HY000) (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText(?), ?)) AS the&#95;last&#95;without&#95;an&#95;area ← &#91;"POINT(0 0)","8.434168…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"POLYGON"]]</code> | error 3035 (HY000) (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(100000000000 100000000000)'), 0.00001)) AS lost&#95;in&#95;the…</code> | answer | error 3035 (HY000) | <code>&#91;&#91;"MULTILINESTRING"]]</code> | error 3035 (HY000) (as MySQL 8.4) |
| 12 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1) AS negative</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> | error 1210 (HY000) (as MySQL 8.4) |
| 13 <code>SELECT ST&#95;Buffer(ST&#95;GeomFromText(?), ?) AS negative ← &#91;"POINT(1 2)","-0.5"]</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> | error 1210 (HY000) (as MySQL 8.4) |
| 16 <code>SELECT ST&#95;Buffer(x'00', 1) AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |

### spatial: two numbers that differ in their last bit are the same for MySQL

Shared: coordinates that come from a computation, such as the ones of a geocoder. MySQL compares with the tolerance of Boost.Geometry and MariaDB exactly, and for MySQL a line that only ends within that tolerance of a corner does not meet it.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 20 <code>SELECT id, ST&#95;Intersects(a, b) AS a&#95;b, ST&#95;Intersects(b, a) AS b&#95;a FROM pairs ORDER BY id</code> | rows | <code>&#91;&#91;"1","1","1"],&#91;"2","0","0"],&#91;"3","1","1"],&#91;"4","0","0"],&#91;"5","1","1"],&#91;"6","0","0"],&#91;"7","1","1"],&#91;"8","0","0"],&#91;"9","1","1"],&#91;"10","0","0"],&#91;"11","1…</code> | <code>&#91;&#91;"1","0","0"],&#91;"2","0","0"],&#91;"3","0","0"],&#91;"4","0","0"],&#91;"5","0","0"],&#91;"6","0","0"],&#91;"7","0","0"],&#91;"8","0","0"],&#91;"9","0","0"],&#91;"10","0","0"],&#91;"11","1…</code> | <code>&#91;&#91;"1","1","1"],&#91;"2","0","0"],&#91;"3","1","1"],&#91;"4","0","0"],&#91;"5","1","1"],&#91;"6","0","0"],&#91;"7","1","1"],&#91;"8","0","0"],&#91;"9","1","1"],&#91;"10","0","0"],&#91;"11","1…</code> (as MySQL 8.4) |

### spatial: features and a place in two reference systems

Omeka S 4.3.0 with Mapping 2.4.2, whose features have no reference system, next to DataTypeGeometry 3.4.10, whose geographies have the number 4326. MySQL refuses to compare the two, and it measures the ones of 4326 on the ellipsoid, which the engine does not do.

Reasons: [spatial-functions](#spatial-functions), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?), ?), g) = 1 ORDER BY id ← &#91;"POINT(-16.2…</code> | answer | error 3033 (HY000) | <code>&#91;]</code> | error 3033 (HY000) (as MySQL 8.4) |
| 4 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;GeomFromText(?), g) = 1 ORDER BY id ← &#91;"POINT(28.4636 -16.2518)"]</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"]]</code> | error 3033 (HY000) (as MySQL 8.4) |
| 5 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY'), ST&#95;GeomFromText('POINT(1 1)', 4326)) AS noth…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;null]]</code> | error 3033 (HY000) (as MySQL 8.4) |
| 8 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?, 4326), ?), g) = 1 ORDER BY id ← &#91;"POINT(…</code> | error | <code>3033</code> | <code>—</code> | <code>1235</code> (as MariaDB 11.8) |
| 8 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?, 4326), ?), g) = 1 ORDER BY id ← &#91;"POINT(…</code> | state | <code>"HY000"</code> | <code>—</code> | <code>"42000"</code> (as MariaDB 11.8) |
| 8 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?, 4326), ?), g) = 1 ORDER BY id ← &#91;"POINT(…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1235 (42000) (as MySQL 8.4) |
| 9 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?, 4326), ?), g) = 1 ORDER BY id ← &#91;"POINT…</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1235 (42000) |
| 10 <code>SELECT id FROM places WHERE ST&#95;Intersects(ST&#95;GeomFromText(?, 4326), g) = 1 ORDER BY id ← &#91;"POINT(28.4636 -16.2…</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | error 1235 (42000) |
| 12 <code>SELECT id FROM plane WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText(?), ?), g) = 1 ORDER BY id ← &#91;"POINT(-16.25…</code> | answer | error 3037 (22023) | <code>&#91;]</code> | error 3037 (22023) (as MySQL 8.4) |

### spatial: DataTypeGeometry gives its geographies the reference system 4326

Omeka S 4.3.0 with DataTypeGeometry 3.4.10, Module::fixSridInDatabase(), after every resource that is saved, and for every annotation of Cartography 3.4.5. MariaDB has no ST_SRID() of two arguments: the module catches its error and the values keep the number 0.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 2 affected, id 0 | error 1582 (42000) | 2 affected, id 0 (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;SRID(value), COUNT(&#42;) FROM data&#95;type&#95;geography GROUP BY ST&#95;SRID(value) ORDER BY 1</code> | rows | <code>&#91;&#91;"0","1"],&#91;"4326","2"]]</code> | <code>&#91;&#91;"0","3"]]</code> | <code>&#91;&#91;"0","1"],&#91;"4326","2"]]</code> (as MySQL 8.4) |
| 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 0 affected, id 0 | error 1582 (42000) | 0 affected, id 0 (as MySQL 8.4) |
| 8 <code>SELECT id, ST&#95;SRID(value) AS srid, ST&#95;AsText(value) AS as&#95;text, HEX(ST&#95;AsBinary(value)) AS bytes FROM data&#95;typ…</code> | rows | <code>&#91;&#91;"1","4326","POINT(28.4636 -16.2518)","0101000000F46C567DAE763C40FF21FDF6754030C0"],&#91;"2","4326","POLYGON((28.4 -16.4,28.4 -16.2,28.6 -16.2,28.6 -16.4…</code> | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)","0101000000FF21FDF6754030C0F46C567DAE763C40"],&#91;"2","0","POLYGON((-16.4 28.4,-16.2 28.4,-16.2 28.6,-16.4 28.6,-16.4…</code> | <code>&#91;&#91;"1","4326","POINT(28.4636 -16.2518)","0101000000F46C567DAE763C40FF21FDF6754030C0"],&#91;"2","4326","POLYGON((28.4 -16.4,28.4 -16.2,28.6 -16.2,28.6 -16.4…</code> (as MySQL 8.4) |
| 9 <code>SELECT ST&#95;X(value) AS x, ST&#95;Y(value) AS y FROM data&#95;type&#95;geography WHERE id = 1</code> | rows | <code>&#91;&#91;"28.4636","-16.2518"]]</code> | <code>&#91;&#91;"-16.2518","28.4636"]]</code> | <code>&#91;&#91;"28.4636","-16.2518"]]</code> (as MySQL 8.4) |

### spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe

Omeka S 4.3.0 with DataTypeGeometry 3.4.10, Module::fixSridInDatabase(), over a value whose latitude is no latitude. MySQL refuses the whole UPDATE, and no row of it changes; MariaDB has no ST_SRID() of two arguments.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | error | <code>3732</code> | <code>1582</code> | <code>3732</code> (as MySQL 8.4) |
| 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | state | <code>"22S03"</code> | <code>"42000"</code> | <code>"22S03"</code> (as MySQL 8.4) |
| 6 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 1 affected, id 0 | error 1582 (42000) | 1 affected, id 0 (as MySQL 8.4) |
| 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | error | <code>3731</code> | <code>1582</code> | <code>3731</code> (as MySQL 8.4) |
| 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | state | <code>"22S02"</code> | <code>"42000"</code> | <code>"22S02"</code> (as MySQL 8.4) |
| 8 <code>SELECT id, ST&#95;SRID(value) AS srid, ST&#95;AsText(value) AS as&#95;text FROM data&#95;type&#95;geography ORDER BY id</code> | rows | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)"],&#91;"2","0","POINT(100 200)"],&#91;"3","4326","POINT(90 180)"],&#91;"4","0","LINESTRING(0 0,200 0)"]]</code> | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)"],&#91;"2","0","POINT(100 200)"],&#91;"3","0","POINT(180 90)"],&#91;"4","0","LINESTRING(0 0,200 0)"]]</code> | <code>&#91;&#91;"1","0","POINT(-16.2518 28.4636)"],&#91;"2","0","POINT(100 200)"],&#91;"3","4326","POINT(90 180)"],&#91;"4","0","LINESTRING(0 0,200 0)"]]</code> (as MySQL 8.4) |
| 9 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(180.00000000000017 90.000000000000085)'), 4326)) AS the&#95;last, HEX(ST…</code> | answer | <code>&#91;&#91;"E6100000010100000006000000008066400600000000805640","E6100000010100000000000000008066C000000000008056C0"]]</code> | error 1582 (42000) | <code>&#91;&#91;"E6100000010100000006000000008066400600000000805640","E6100000010100000000000000008066C000000000008056C0"]]</code> (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(180.0000000000002 0)'), 4326) AS east</code> | error | <code>3731</code> | <code>1582</code> | <code>3731</code> (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(180.0000000000002 0)'), 4326) AS east</code> | state | <code>"22S02"</code> | <code>"42000"</code> | <code>"22S02"</code> (as MySQL 8.4) |
| 11 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(-180.00000000000017 0)'), 4326) AS west</code> | error | <code>3731</code> | <code>1582</code> | <code>3731</code> (as MySQL 8.4) |
| 11 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(-180.00000000000017 0)'), 4326) AS west</code> | state | <code>"22S02"</code> | <code>"42000"</code> | <code>"22S02"</code> (as MySQL 8.4) |
| 12 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 90.000000000000099)'), 4326) AS north</code> | error | <code>3732</code> | <code>1582</code> | <code>3732</code> (as MySQL 8.4) |
| 12 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 90.000000000000099)'), 4326) AS north</code> | state | <code>"22S03"</code> | <code>"42000"</code> | <code>"22S03"</code> (as MySQL 8.4) |
| 13 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 -90.000000000000099)'), 4326) AS south</code> | error | <code>3732</code> | <code>1582</code> | <code>3732</code> (as MySQL 8.4) |
| 13 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(0 -90.000000000000099)'), 4326) AS south</code> | state | <code>"22S03"</code> | <code>"42000"</code> | <code>"22S03"</code> (as MySQL 8.4) |
| 14 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(100 200)'), 3857)) AS of&#95;the&#95;plane</code> | answer | <code>&#91;&#91;"110F0000010100000000000000000059400000000000006940"]]</code> | error 1582 (42000) | <code>&#91;&#91;"110F0000010100000000000000000059400000000000006940"]]</code> (as MySQL 8.4) |

### spatial: the reference system, the points of a line and the ring of a polygon

Shared: what an application reads from a geometry, and ST_SRID() with a second argument, which only MySQL has.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT ST&#95;NumPoints(x'00') AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;ExteriorRing(x'00') AS no&#95;geometry</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 5 <code>SELECT HEX(ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4326)) AS bytes, ST&#95;SRID(ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)…</code> | answer | <code>&#91;&#91;"E61000000101000000000000000000F03F0000000000000040","3857","POINT(2 1)","0"]]</code> | error 1582 (42000) | <code>&#91;&#91;"E61000000101000000000000000000F03F0000000000000040","3857","POINT(2 1)","0"]]</code> (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;SRID(ST&#95;SRID(ST&#95;GeomFromText(?), ?)) AS as&#95;a&#95;text, ST&#95;SRID(ST&#95;SRID(ST&#95;GeomFromText(?), 4326.4)) AS r…</code> | answer | <code>&#91;&#91;"4326","4326"]]</code> | error 1582 (42000) | <code>&#91;&#91;"4326","4326"]]</code> (as MySQL 8.4) |
| 7 <code>SELECT ST&#95;SRID(NULL, 4326) AS of&#95;nothing, ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), NULL) AS to&#95;nothing</code> | answer | <code>&#91;&#91;null,null]]</code> | error 1582 (42000) | <code>&#91;&#91;null,null]]</code> (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), -1) AS under&#95;zero</code> | error | <code>1690</code> | <code>1582</code> | <code>1690</code> (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), -1) AS under&#95;zero</code> | state | <code>"22003"</code> | <code>"42000"</code> | <code>"22003"</code> (as MySQL 8.4) |
| 9 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4294967296) AS too&#95;large</code> | error | <code>1690</code> | <code>1582</code> | <code>1690</code> (as MySQL 8.4) |
| 9 <code>SELECT ST&#95;SRID(ST&#95;GeomFromText('POINT(1 2)'), 4294967296) AS too&#95;large</code> | state | <code>"22003"</code> | <code>"42000"</code> | <code>"22003"</code> (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;SRID(NULL, -1) AS under&#95;zero&#95;of&#95;nothing</code> | error | <code>1690</code> | <code>1582</code> | <code>1690</code> (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;SRID(NULL, -1) AS under&#95;zero&#95;of&#95;nothing</code> | state | <code>"22003"</code> | <code>"42000"</code> | <code>"22003"</code> (as MySQL 8.4) |
| 11 <code>SELECT ST&#95;SRID(x'00', 4326) AS no&#95;geometry</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 11 <code>SELECT ST&#95;SRID(x'00', 4326) AS no&#95;geometry</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |

### spatial: the numbers of a geometry as a text, and a collection with nothing in it

Shared: what ST_AsText() gives to an application, such as the corners of a buffer next to an axis. MySQL writes a number in at most 25 characters, and MariaDB writes a small one in full.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('POINT(1e-15 1e-16)')) AS small, ST&#95;AsText(ST&#95;GeomFromText('POINT(1.23456789e…</code> | rows | <code>&#91;&#91;"POINT(0.000000000000001 1e-16)","POINT(0.00000000000000123456789 1.234567891e-15)","POINT(-1.23456789e-15 -0.0000000000000012345678)","POINT(1.2345…</code> | <code>&#91;&#91;"POINT(0.000000000000001 1e-16)","POINT(0.00000000000000123456789 0.000000000000001234567891)","POINT(-0.00000000000000123456789 -0.0000000000000012…</code> | <code>&#91;&#91;"POINT(0.000000000000001 1e-16)","POINT(0.00000000000000123456789 1.234567891e-15)","POINT(-1.23456789e-15 -0.0000000000000012345678)","POINT(1.2345…</code> (as MySQL 8.4) |
| 2 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('POINT(0 -0)')) AS zero, ST&#95;AsText(ST&#95;GeomFromText('POINT(0.1 100)')) AS plai…</code> | rows | <code>&#91;&#91;"POINT(0 -0)","POINT(0.1 100)","POINT(5e-324 1e100)"]]</code> | <code>&#91;&#91;"POINT(0 0)","POINT(0.1 100)","POINT(5e-324 1e100)"]]</code> | <code>&#91;&#91;"POINT(0 -0)","POINT(0.1 100)","POINT(5e-324 1e100)"]]</code> (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;GeometryType(ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY')) AS kind</code> | rows | <code>&#91;&#91;"GEOMCOLLECTION"]]</code> | <code>&#91;&#91;"GEOMETRYCOLLECTION"]]</code> | <code>&#91;&#91;"GEOMCOLLECTION"]]</code> (as MySQL 8.4) |
| 5 <code>SELECT ST&#95;AsText(ST&#95;GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))')) AS inside&#95;another</code> | rows | <code>&#91;&#91;"GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))"]]</code> | <code>&#91;&#91;null]]</code> | <code>&#91;&#91;"GEOMETRYCOLLECTION(GEOMETRYCOLLECTION EMPTY,POINT(1 2))"]]</code> (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('GEOMETRYCOLLECTION(GEOMETRYCOLLECTION(POINT(1 1)),POINT(3 3))'), ST&#95;Geom…</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;null]]</code> | <code>&#91;&#91;"1"]]</code> (as MySQL 8.4) |
| 7 <code>SELECT ST&#95;GeomFromText('GEOMETRYCOLLECTIONEMPTY') AS no&#95;space</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;GeomFromText('GEOMETRYCOLLECTION EMPTY x') AS something&#95;after</code> | answer | error 3037 (22023) | <code>&#91;&#91;"\u0000\u0000\u0000\u0000\u0001\u0007\u0000\u0000\u0000\u0000\u0000\u0000\u0000"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 9 <code>SELECT ST&#95;GeomFromText('POINT EMPTY') AS a&#95;point</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |

### spatial: bytes with too few points are no geometry for MySQL

Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL refuses a list with nothing in it wherever it reads one, and a line of one point or a ring of three where it compares them.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;AsText(x'00000000010200000000000000') AS a&#95;line&#95;with&#95;no&#95;points</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 1 <code>SELECT ST&#95;AsText(x'00000000010300000000000000') AS a&#95;polygon&#95;with&#95;no&#95;rings</code> | answer | error 3037 (22023) | <code>&#91;&#91;"POLYGON)"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 2 <code>SELECT ST&#95;AsText(x'00000000010400000000000000') AS no&#95;points&#95;in&#95;many</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT)"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 3 <code>SELECT ST&#95;Intersects(x'00000000010200000000000000', ST&#95;GeomFromText('POLYGON((0 0,4 0,4 4,0 4,0 0))')) AS a&#95;li…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;Intersects(x'0000000001030000000100000000000000', ST&#95;GeomFromText('POINT(1 1)')) AS a&#95;ring&#95;with&#95;no&#95;p…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;Intersects(x'000000000103000000010000000300000000000000000000000000000000000000000000000000F03F00000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"1"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 7 <code>SELECT ST&#95;Intersects(x'00000000010200000001000000000000000000F03F000000000000F03F', ST&#95;GeomFromText('POINT(1 1…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"1"]]</code> | error 3037 (22023) (as MySQL 8.4) |

### spatial: a ring that bytes leave open has its last side

Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL reads it as it is and compares it as if it were closed.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> (as MySQL 8.4) |
| 4 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> (as MySQL 8.4) |
| 5 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","1","1"],&#91;"slope","1","1"],&#91;"hole","1","1"]]</code> (as MySQL 8.4) |
| 6 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","1","1"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> (as MySQL 8.4) |
| 8 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> (as MySQL 8.4) |
| 10 <code>SELECT name, ST&#95;Intersects(g, ST&#95;GeomFromText(?)) AS a&#95;b, ST&#95;Intersects(ST&#95;GeomFromText(?), g) AS b&#95;a FROM ope…</code> | rows | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","1","1"]]</code> | <code>&#91;&#91;"square","0","0"],&#91;"slope","0","0"],&#91;"hole","0","0"]]</code> (as MySQL 8.4) |

### spatial: a multi-geometry with a member of another kind

Shared: a value that did not come from ST_GeomFromText(), such as one of a dump. MySQL refuses it wherever it reads it.

Reasons: [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;Intersects(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F'…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 1 <code>SELECT ST&#95;GeometryType(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 2 <code>SELECT ST&#95;NumPoints(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F')…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 3 <code>SELECT ST&#95;SRID(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F', 4326…</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 3 <code>SELECT ST&#95;SRID(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F', 4326…</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;AsText(x'000000000104000000010000000104000000010000000101000000000000000000F03F000000000000F03F') AS…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(5.453529182786e-312 -3.105036184601418e231)"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 5 <code>SELECT ST&#95;Intersects(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 6 <code>SELECT ST&#95;GeometryType(x'0000000001040000000100000001020000000200000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 7 <code>SELECT ST&#95;NumPoints(x'0000000001040000000100000001020000000200000000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;SRID(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400…</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 8 <code>SELECT ST&#95;SRID(x'000000000104000000010000000102000000020000000000000000000000000000000000000000000000000000400…</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |
| 9 <code>SELECT ST&#95;AsText(x'0000000001040000000100000001020000000200000000000000000000000000000000000000000000000000004…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(1e-323 0)"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 10 <code>SELECT ST&#95;Intersects(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"0"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 11 <code>SELECT ST&#95;GeometryType(x'0000000001040000000100000001030000000100000004000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 12 <code>SELECT ST&#95;NumPoints(x'0000000001040000000100000001030000000100000004000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 13 <code>SELECT ST&#95;SRID(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000…</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 13 <code>SELECT ST&#95;SRID(x'000000000104000000010000000103000000010000000400000000000000000000000000000000000000000000000…</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |
| 14 <code>SELECT ST&#95;AsText(x'0000000001040000000100000001030000000100000004000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOINT(8.4879831644e-314 0)"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 15 <code>SELECT ST&#95;Intersects(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F'…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 16 <code>SELECT ST&#95;GeometryType(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 17 <code>SELECT ST&#95;NumPoints(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F')…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 18 <code>SELECT ST&#95;SRID(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F', 4326…</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 18 <code>SELECT ST&#95;SRID(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F', 4326…</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |
| 19 <code>SELECT ST&#95;AsText(x'000000000106000000010000000107000000010000000101000000000000000000F03F000000000000F03F') AS…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 20 <code>SELECT ST&#95;Intersects(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 21 <code>SELECT ST&#95;GeometryType(x'0000000001060000000100000001020000000200000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON"]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 22 <code>SELECT ST&#95;NumPoints(x'0000000001060000000100000001020000000200000000000000000000000000000000000000000000000000…</code> | answer | error 3037 (22023) | <code>&#91;&#91;null]]</code> | error 3037 (22023) (as MySQL 8.4) |
| 23 <code>SELECT ST&#95;SRID(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400…</code> | error | <code>3037</code> | <code>1582</code> | <code>3037</code> (as MySQL 8.4) |
| 23 <code>SELECT ST&#95;SRID(x'000000000106000000010000000102000000020000000000000000000000000000000000000000000000000000400…</code> | state | <code>"22023"</code> | <code>"42000"</code> | <code>"22023"</code> (as MySQL 8.4) |
| 24 <code>SELECT ST&#95;AsText(x'0000000001060000000100000001020000000200000000000000000000000000000000000000000000000000004…</code> | answer | error 3037 (22023) | <code>&#91;&#91;"MULTIPOLYGON((),)))"]]</code> | error 3037 (22023) (as MySQL 8.4) |

### spatial: the searches of DataTypeGeometry are refused

Omeka S 4.3.0 with DataTypeGeometry 3.4.10, QueryGeometryTrait and ConfigForm, reduced to the tables they read; Cartography 3.4.5 searches its annotations with the same ones. On MySQL the geographies are of 4326 by then and are read latitude first, so that what the module asks longitude first finds nothing, and on MariaDB it finds rows. The engine has none of these functions and says so.

Reasons: [spatial-functions](#spatial-functions), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 1 affected, id 0 | error 1582 (42000) | 1 affected, id 0 (as MySQL 8.4) |
| 5 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 1 affected, id 0 | error 1582 (42000) | 1 affected, id 0 (as MySQL 8.4) |
| 7 <code>UPDATE &#96;data&#95;type&#95;geography&#96; SET &#96;value&#96; = ST&#95;SRID(&#96;value&#96;, 4326) WHERE &#96;resource&#95;id&#96; = ? AND ST&#95;SRID(&#96;value&#96;)…</code> | answer | 1 affected, id 0 | error 1582 (42000) | 1 affected, id 0 (as MySQL 8.4) |
| 9 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE ST&#95;Distance&#95;Sphere(ST&#95;GeomFromText(?, ?), d2…</code> | answer | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1305 (42000) |
| 10 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE MBRContains(ST&#95;GeomFromText(?, ?), d2&#95;.value…</code> | answer | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1305 (42000) |
| 11 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geography d2&#95; WHERE ST&#95;Contains(ST&#95;GeomFromText(?, ?), d2&#95;.value…</code> | answer | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | error 1305 (42000) |
| 12 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geometry d2&#95; WHERE MBRContains(ST&#95;GeomFromText(?, ?), d2&#95;.value)…</code> | answer | <code>&#91;&#91;"4"],&#91;"6"],&#91;"10"]]</code> | <code>&#91;&#91;"4"],&#91;"6"],&#91;"10"]]</code> | error 1305 (42000) |
| 13 <code>SELECT d2&#95;.resource&#95;id AS id&#95;0 FROM data&#95;type&#95;geometry d2&#95; WHERE ST&#95;Contains(ST&#95;GeomFromText(?, ?), d2&#95;.value)…</code> | answer | <code>&#91;&#91;"4"],&#91;"6"],&#91;"10"]]</code> | <code>&#91;&#91;"4"],&#91;"6"],&#91;"10"]]</code> | error 1305 (42000) |
| 14 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geography&#96; AS &#96;g&#96; WHERE ST&#95;X(ST&#95;Centroid(&#96;g&#96;.&#96;value&#96;)) NOT B…</code> | error | <code>3618</code> | <code>—</code> | <code>1305</code> (as MariaDB 11.8) |
| 14 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geography&#96; AS &#96;g&#96; WHERE ST&#95;X(ST&#95;Centroid(&#96;g&#96;.&#96;value&#96;)) NOT B…</code> | state | <code>"22S00"</code> | <code>—</code> | <code>"42000"</code> (as MariaDB 11.8) |
| 14 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geography&#96; AS &#96;g&#96; WHERE ST&#95;X(ST&#95;Centroid(&#96;g&#96;.&#96;value&#96;)) NOT B…</code> | answer | error 3618 (22S00) | <code>&#91;]</code> | error 1305 (42000) (as MySQL 8.4) |
| 15 <code>SELECT DISTINCT &#96;g&#96;.&#96;resource&#95;id&#96; FROM &#96;data&#95;type&#95;geometry&#96; AS &#96;g&#96; WHERE ST&#95;X(ST&#95;Centroid(&#96;g&#96;.&#96;value&#96;)) NOT BE…</code> | answer | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> | error 1305 (42000) |

### spatial: the groups of maps of Mapping, and what else measures, are refused

Omeka S 4.3.0 with Mapping 2.4.2, MapGroups, reduced to the table of the features: the block asks whether the server has ST_Collect(), and leaves itself out of the page when it does not, as on MariaDB. Then the functions that the survey of the modules asked for one by one.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>SELECT ST&#95;COLLECT(null)</code> | answer | <code>&#91;&#91;null]]</code> | error 1305 (42000) | error 1305 (42000) (as MariaDB 11.8) |
| 6 <code>SELECT COUNT(DISTINCT item&#95;id) AS count, ST&#95;AsGeoJSON(ST&#95;ConvexHull(ST&#95;Collect(geography))) AS geography FROM …</code> | answer | <code>&#91;&#91;"4","{\"type\": \"Polygon\", \"coordinates\": &#91;&#91;&#91;-21.9426, 64.1466], &#91;-16.4, 28.4], &#91;-16.2, 28.4], &#91;-3.7, 40.42], &#91;-21.9426, 64.1466]]]}"]]</code> | error 1305 (42000) | error 1305 (42000) (as MariaDB 11.8) |
| 7 <code>SELECT COUNT(DISTINCT item&#95;id) AS count, ST&#95;AsGeoJSON(ST&#95;Centroid(ST&#95;ConvexHull(ST&#95;Collect(geography)))) AS ge…</code> | answer | <code>&#91;&#91;"4","{\"type\": \"Point\", \"coordinates\": &#91;-14.005401400502054, 44.2674303805222]}"]]</code> | error 1305 (42000) | error 1305 (42000) (as MariaDB 11.8) |
| 8 <code>SELECT ST&#95;Distance(ST&#95;GeomFromText('POINT(0 0)'), ST&#95;GeomFromText('POINT(3 4)')) AS distance</code> | answer | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | error 1305 (42000) |
| 9 <code>SELECT ST&#95;Within(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('POLYGON((0 0,4 0,4 4,0 4,0 0))')) AS within</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | error 1305 (42000) |
| 10 <code>SELECT ST&#95;AsText(ST&#95;Envelope(ST&#95;GeomFromText('LINESTRING(0 0,2 3)'))) AS envelope</code> | answer | <code>&#91;&#91;"POLYGON((0 0,2 0,2 3,0 3,0 0))"]]</code> | <code>&#91;&#91;"POLYGON((0 0,2 0,2 3,0 3,0 0))"]]</code> | error 1305 (42000) |
| 11 <code>SELECT ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;Buffer(ST&#95;GeomFromText('LINESTRING(0 0,1 1)'), 1))) AS around&#95;a&#95;line</code> | answer | <code>&#91;&#91;"36"]]</code> | <code>&#91;&#91;"130"]]</code> | error 1235 (42000) |
| 12 <code>SELECT ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;Buffer(ST&#95;GeomFromText('POLYGON((0 0,4 0,4 4,0 4,0 0))'), 1))) AS aroun…</code> | answer | <code>&#91;&#91;"37"]]</code> | <code>&#91;&#91;"133"]]</code> | error 1235 (42000) |

### unicode: each collation takes its own texts for the same one [scan]

Shared: utf8mb4_unicode_520_ci is the collation of the FacturaScripts installer, utf8mb4_general_ci the one of an old site, and the others what a site may have chosen.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT id FROM words WHERE general = 'STRASE' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 4 <code>SELECT id FROM words WHERE unicode = 'strasse' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 5 <code>SELECT id FROM words WHERE newer = 'strasse' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 6 <code>SELECT id FROM words WHERE spanish = 'PENA' ORDER BY id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> |
| 7 <code>SELECT id FROM words WHERE unicode = 'PENA' ORDER BY id</code> | rows | <code>&#91;&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"4"],&#91;"5"]]</code> | <code>&#91;]</code> |
| 8 <code>SELECT id FROM words WHERE bytes = 'pena' ORDER BY id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> |
| 9 <code>SELECT id FROM words WHERE general = '😀' ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 10 <code>SELECT id FROM words WHERE unicode = '😀' ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 13 <code>SELECT id FROM words WHERE unicode IN ('coeur', 'x') ORDER BY id</code> | rows | <code>&#91;&#91;"8"],&#91;"9"]]</code> | <code>&#91;&#91;"8"],&#91;"9"]]</code> | <code>&#91;&#91;"9"]]</code> |
| 14 <code>SELECT id FROM words WHERE newer &lt;&gt; 'coeur' AND id &gt; 5 ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"],&#91;"8"]]</code> |
| 15 <code>SELECT COUNT(DISTINCT general) AS generals, COUNT(DISTINCT unicode) AS unicodes, COUNT(DISTINCT newer) AS newe…</code> | rows | <code>&#91;&#91;"6","5","6","6","9"]]</code> | <code>&#91;&#91;"6","5","6","6","9"]]</code> | <code>&#91;&#91;"9","9","9","9","9"]]</code> |
| 16 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM words GROUP BY general ORDER BY first</code> | rows | <code>&#91;&#91;"1","2"],&#91;"2","1"],&#91;"4","2"],&#91;"6","2"],&#91;"8","1"],&#91;"9","1"]]</code> | <code>&#91;&#91;"1","2"],&#91;"2","1"],&#91;"4","2"],&#91;"6","2"],&#91;"8","1"],&#91;"9","1"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","1"],&#91;"3","1"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"]]</code> |
| 17 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM words GROUP BY newer ORDER BY first</code> | rows | <code>&#91;&#91;"1","2"],&#91;"3","1"],&#91;"4","2"],&#91;"6","1"],&#91;"7","1"],&#91;"8","2"]]</code> | <code>&#91;&#91;"1","2"],&#91;"3","1"],&#91;"4","2"],&#91;"6","1"],&#91;"7","1"],&#91;"8","2"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","1"],&#91;"3","1"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"]]</code> |
| 18 <code>SELECT a.id, b.id FROM words a JOIN words b ON a.spanish = b.spanish AND a.id &lt; b.id ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"6","7"],&#91;"8","9"]]</code> | <code>&#91;&#91;"1","2"],&#91;"6","7"],&#91;"8","9"]]</code> | <code>&#91;]</code> |

### unicode: each collation takes its own texts for the same one [indexed]

Shared: utf8mb4_unicode_520_ci is the collation of the FacturaScripts installer, utf8mb4_general_ci the one of an old site, and the others what a site may have chosen.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>SELECT id FROM words WHERE general = 'STRASE' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 4 <code>SELECT id FROM words WHERE unicode = 'strasse' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 5 <code>SELECT id FROM words WHERE newer = 'strasse' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 6 <code>SELECT id FROM words WHERE spanish = 'PENA' ORDER BY id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> |
| 7 <code>SELECT id FROM words WHERE unicode = 'PENA' ORDER BY id</code> | rows | <code>&#91;&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"4"],&#91;"5"]]</code> | <code>&#91;]</code> |
| 8 <code>SELECT id FROM words WHERE bytes = 'pena' ORDER BY id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;]</code> |
| 9 <code>SELECT id FROM words WHERE general = '😀' ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 10 <code>SELECT id FROM words WHERE unicode = '😀' ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"]]</code> |
| 13 <code>SELECT id FROM words WHERE unicode IN ('coeur', 'x') ORDER BY id</code> | rows | <code>&#91;&#91;"8"],&#91;"9"]]</code> | <code>&#91;&#91;"8"],&#91;"9"]]</code> | <code>&#91;&#91;"9"]]</code> |
| 14 <code>SELECT id FROM words WHERE newer &lt;&gt; 'coeur' AND id &gt; 5 ORDER BY id</code> | rows | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"]]</code> | <code>&#91;&#91;"6"],&#91;"7"],&#91;"8"]]</code> |
| 15 <code>SELECT COUNT(DISTINCT general) AS generals, COUNT(DISTINCT unicode) AS unicodes, COUNT(DISTINCT newer) AS newe…</code> | rows | <code>&#91;&#91;"6","5","6","6","9"]]</code> | <code>&#91;&#91;"6","5","6","6","9"]]</code> | <code>&#91;&#91;"9","9","9","9","9"]]</code> |
| 16 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM words GROUP BY general ORDER BY first</code> | rows | <code>&#91;&#91;"1","2"],&#91;"2","1"],&#91;"4","2"],&#91;"6","2"],&#91;"8","1"],&#91;"9","1"]]</code> | <code>&#91;&#91;"1","2"],&#91;"2","1"],&#91;"4","2"],&#91;"6","2"],&#91;"8","1"],&#91;"9","1"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","1"],&#91;"3","1"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"]]</code> |
| 17 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM words GROUP BY newer ORDER BY first</code> | rows | <code>&#91;&#91;"1","2"],&#91;"3","1"],&#91;"4","2"],&#91;"6","1"],&#91;"7","1"],&#91;"8","2"]]</code> | <code>&#91;&#91;"1","2"],&#91;"3","1"],&#91;"4","2"],&#91;"6","1"],&#91;"7","1"],&#91;"8","2"]]</code> | <code>&#91;&#91;"1","1"],&#91;"2","1"],&#91;"3","1"],&#91;"4","1"],&#91;"5","1"],&#91;"6","1"],&#91;"7","1"],&#91;"8","1"],&#91;"9","1"]]</code> |
| 18 <code>SELECT a.id, b.id FROM words a JOIN words b ON a.spanish = b.spanish AND a.id &lt; b.id ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"6","7"],&#91;"8","9"]]</code> | <code>&#91;&#91;"1","2"],&#91;"6","7"],&#91;"8","9"]]</code> | <code>&#91;]</code> |

### unicode: a collation that the statement names

Moodle 5.2, mysqli_native_moodle_database::sql_equal(), and Doctrine DBAL 2 in Omeka S, which name a collation for one comparison.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM authors WHERE name COLLATE utf8mb4&#95;bin = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> | <code>&#91;]</code> |
| 3 <code>SELECT id FROM authors WHERE name COLLATE utf8mb4&#95;general&#95;ci = 'JOSÉ' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> |
| 4 <code>SELECT id FROM authors WHERE LOWER(name) COLLATE utf8mb4&#95;bin = LOWER('JOSE') ORDER BY id</code> | rows | <code>&#91;&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 5 <code>SELECT id FROM authors WHERE code COLLATE utf8mb4&#95;unicode&#95;ci = 'abc' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| 6 <code>SELECT id FROM authors WHERE code = 'ÁBC' COLLATE utf8mb4&#95;general&#95;ci ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> |
| 7 <code>SELECT id FROM authors WHERE name COLLATE utf8mb4&#95;spanish&#95;ci IN ('pena', 'JOSÉ') ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> |
| 9 <code>SELECT MIN(id) AS first, COUNT(&#42;) AS many FROM authors GROUP BY code COLLATE utf8mb4&#95;unicode&#95;ci ORDER BY first</code> | rows | <code>&#91;&#91;"1","3"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","3"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","2"],&#91;"3","1"],&#91;"4","1"]]</code> |
| 10 <code>SELECT COUNT(DISTINCT name COLLATE utf8mb4&#95;bin) AS names, COUNT(DISTINCT code COLLATE utf8mb4&#95;general&#95;ci) AS c…</code> | rows | <code>&#91;&#91;"4","2"]]</code> | <code>&#91;&#91;"4","2"]]</code> | <code>&#91;&#91;"4","3"]]</code> |

### unicode: a table that changes keeps the collation of its columns

Moodle 5.2, xmldb and its temporary tables; Omeka S 4.2, the migrations of Doctrine; FacturaScripts 2026.85, DbUpdater.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [alter-affected-rows](#alter-affected-rows), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>INSERT INTO notes (title, slug, author) VALUES ('cafe', 'other', 'ana')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 4 <code>SELECT id FROM notes WHERE author = 'ÁNA ' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;&#91;"1"],&#91;"2"]]</code> | <code>&#91;]</code> |
| 5 <code>SELECT id FROM notes WHERE slug = 'te' ORDER BY id</code> | rows | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> | <code>&#91;]</code> |
| 8 <code>SELECT id FROM notes WHERE slug = 'CAFÉ' ORDER BY id</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;]</code> |
| 12 <code>INSERT INTO copies (title, slug, author) SELECT title, slug, author FROM notes</code> | affected | <code>2</code> | <code>2</code> | <code>3</code> |
| 13 <code>INSERT INTO copies (title, slug) VALUES ('TE', 'mate')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 4 |
| 14 <code>CREATE TABLE picked AS SELECT title, slug FROM notes</code> | affected | <code>2</code> | <code>2</code> | <code>3</code> |
| 15 <code>SELECT COUNT(&#42;) AS found FROM picked WHERE title = 'CAFE' OR slug = 'té'</code> | rows | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"1"]]</code> |
| 17 <code>SELECT id FROM pages WHERE title = 'cafe ' ORDER BY id</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;]</code> |
| 18 <code>ALTER TABLE pages MODIFY title VARCHAR(40) COLLATE utf8mb4&#95;bin NOT NULL</code> | affected | <code>2</code> | <code>0</code> | <code>0</code> (as MariaDB 11.8) |
| 19 <code>INSERT INTO pages (title, slug) VALUES ('cafe', 'again')</code> | answer | 1 affected, id 5 | 1 affected, id 5 | error 1062 (23000) |
| 20 <code>INSERT INTO pages (title, slug) VALUES ('Café ', 'padded')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 4 |
| 22 <code>SELECT id, title, slug FROM pages ORDER BY id</code> | rows | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"5","cafe","again"]]</code> | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"5","cafe","again"]]</code> | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"3","cafe","other"],&#91;"4","Café ","padded"]]</code> |

### unicode: a table without a text column gets one [a date]

Shared: a table of ids, dates or JSON that a later version of the application adds a name to, as the upgrades of the three do.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO onlydate (name) VALUES ('José'), ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 2 affected, id 1 |
| 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) |
| 4 <code>SELECT name FROM onlydate WHERE name = 'JOSE ' ORDER BY id</code> | rows | <code>&#91;&#91;"José"]]</code> | <code>&#91;&#91;"José"]]</code> | <code>&#91;]</code> |

### unicode: a table without a text column gets one [JSON]

Shared: a table of ids, dates or JSON that a later version of the application adds a name to, as the upgrades of the three do.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO onlydate (name) VALUES ('José'), ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 2 affected, id 1 |
| 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) |
| 4 <code>SELECT name FROM onlydate WHERE name = 'JOSE ' ORDER BY id</code> | rows | <code>&#91;&#91;"José"]]</code> | <code>&#91;&#91;"José"]]</code> | <code>&#91;]</code> |

### unicode: a table without a text column gets one [dates and a number]

Shared: a table of ids, dates or JSON that a later version of the application adds a name to, as the upgrades of the three do.

Reasons: [unicode-equality](#unicode-equality), [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO onlydate (name) VALUES ('José'), ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 2 affected, id 1 |
| 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) |
| 4 <code>SELECT name FROM onlydate WHERE name = 'JOSE ' ORDER BY id</code> | rows | <code>&#91;&#91;"José"]]</code> | <code>&#91;&#91;"José"]]</code> | <code>&#91;]</code> |

### unicode: what is computed from a text column

Shared: Moodle compares LOWER() and CONCAT() of its columns, and the three sort, group and filter what a subquery gives.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [text-functions](#text-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM authors WHERE CONCAT(name, '') = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 3 <code>SELECT id FROM authors WHERE TRIM(name) = 'JOSÉ' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;]</code> |
| 4 <code>SELECT id FROM authors WHERE COALESCE(name, '') = 'jose' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 6 <code>SELECT COUNT(&#42;) AS found FROM (SELECT name FROM authors) AS s WHERE s.name = 'jose'</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"1"]]</code> |
| 7 <code>SELECT COUNT(&#42;) AS names FROM (SELECT name FROM authors UNION SELECT name FROM authors) AS u</code> | rows | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"4"]]</code> |
| 8 <code>SELECT id, CASE name WHEN 'jose' THEN 'same' ELSE 'other' END AS which FROM authors ORDER BY id</code> | rows | <code>&#91;&#91;"1","same"],&#91;"2","same"],&#91;"3","same"],&#91;"4","other"]]</code> | <code>&#91;&#91;"1","same"],&#91;"2","same"],&#91;"3","same"],&#91;"4","other"]]</code> | <code>&#91;&#91;"1","other"],&#91;"2","other"],&#91;"3","same"],&#91;"4","other"]]</code> |
| 9 <code>SELECT id FROM authors WHERE name &gt; 'josd' AND name &lt; 'josf' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> |
| 11 <code>SELECT id, STRCMP(name, 'jose') AS compared, FIELD(name, 'x', 'JOSÉ') AS position FROM authors ORDER BY id</code> | rows | <code>&#91;&#91;"1","0","2"],&#91;"2","0","2"],&#91;"3","0","2"],&#91;"4","1","0"]]</code> | <code>&#91;&#91;"1","0","2"],&#91;"2","0","2"],&#91;"3","0","2"],&#91;"4","1","0"]]</code> | <code>&#91;&#91;"1","1","0"],&#91;"2","1","0"],&#91;"3","0","0"],&#91;"4","1","0"]]</code> |
| 12 <code>SELECT id FROM authors WHERE FIND&#95;IN&#95;SET(name, 'x,JOSÉ') ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"3"]]</code> | <code>&#91;&#91;"1"]]</code> |
| 13 <code>SELECT id, FIELD(code, 'x ', 'Abc ') AS position FROM authors ORDER BY id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"2","0"],&#91;"3","0"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","2"],&#91;"2","0"],&#91;"3","0"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","0"],&#91;"2","0"],&#91;"3","0"],&#91;"4","0"]]</code> |
| 16 <code>SELECT id FROM authors ORDER BY name, id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"3"],&#91;"2"],&#91;"4"]]</code> |

### unicode: a text column next to one of another collation

Shared: a comparison or a join of two columns that the application and one of its plugins declare with other collations.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 4 <code>SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.code ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","4"],&#91;"2","1"],&#91;"2","2"],&#91;"3","3"],&#91;"4","1"],&#91;"4","2"]]</code> | <code>&#91;&#91;"1","4"],&#91;"2","1"],&#91;"2","2"],&#91;"3","3"],&#91;"4","1"],&#91;"4","2"]]</code> | <code>&#91;&#91;"1","4"],&#91;"2","2"],&#91;"3","1"],&#91;"3","3"],&#91;"4","1"],&#91;"4","3"]]</code> |
| 5 <code>SELECT a.id, b.id FROM people a JOIN people b ON a.code = b.name ORDER BY a.id, b.id</code> | rows | <code>&#91;&#91;"1","2"],&#91;"1","4"],&#91;"2","2"],&#91;"2","4"],&#91;"3","3"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","2"],&#91;"1","4"],&#91;"2","2"],&#91;"2","4"],&#91;"3","3"],&#91;"4","1"]]</code> | <code>&#91;&#91;"1","4"],&#91;"2","2"],&#91;"3","3"],&#91;"4","1"]]</code> |
| 6 <code>SELECT id FROM people WHERE name IN (SELECT code FROM people WHERE id = 3) ORDER BY id</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"],&#91;"4"]]</code> |
| 7 <code>SELECT COUNT(&#42;) AS texts FROM (SELECT name FROM people UNION SELECT code FROM people) AS u</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"4"]]</code> |
| 8 <code>SELECT id FROM people WHERE name = old ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 9 <code>SELECT id FROM people WHERE old = name ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 10 <code>SELECT COUNT(&#42;) AS texts FROM (SELECT name FROM people UNION SELECT 'JOSE') AS u</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"3"]]</code> |
| 11 <code>SELECT COUNT(&#42;) AS texts FROM (SELECT 'JOSE' AS name UNION SELECT name FROM people) AS u</code> | rows | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"3"]]</code> |

### unicode: which letter comes first

Shared: a list from one letter to another, and the first and the last name of a table.

Reasons: [letter-order](#letter-order).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id FROM letters WHERE name &gt; 'z' ORDER BY id</code> | rows | <code>&#91;]</code> | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"4"],&#91;"6"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> |
| 3 <code>SELECT id FROM letters WHERE name &lt; 'o' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"3"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> | <code>&#91;&#91;"1"],&#91;"3"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> | <code>&#91;&#91;"3"],&#91;"7"]]</code> |
| 4 <code>SELECT id FROM letters WHERE name BETWEEN 'n' AND 'p' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"2"],&#91;"3"],&#91;"5"]]</code> |
| 5 <code>SELECT id FROM letters WHERE spanish BETWEEN 'n' AND 'p' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"2"],&#91;"3"],&#91;"5"]]</code> |
| 6 <code>SELECT id FROM letters WHERE newer BETWEEN 'n' AND 'p' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"2"],&#91;"3"],&#91;"5"]]</code> |
| 7 <code>SELECT MIN(name) AS first, MAX(name) AS last, MIN(newer) AS newer&#95;first, MAX(newer) AS newer&#95;last FROM letters</code> | rows | <code>&#91;&#91;"æ","z","æ","z"]]</code> | <code>&#91;&#91;"æ","z","æ","z"]]</code> | <code>&#91;&#91;"e","ł","e","ł"]]</code> |

### unicode: a row that a unique key refuses takes an id

Shared: a row that is inserted after a unique key refused another one, which with the collations of MySQL happens where it did not.

Reasons: [refused-row-id](#refused-row-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>INSERT INTO codes (code) VALUES ('b')</code> | id | <code>3</code> | <code>3</code> | <code>2</code> |
| 5 <code>INSERT INTO codes (code) VALUES ('c')</code> | id | <code>5</code> | <code>5</code> | <code>4</code> |
| 6 <code>SELECT id, code FROM codes ORDER BY id</code> | rows | <code>&#91;&#91;"1","a"],&#91;"3","b"],&#91;"5","c"]]</code> | <code>&#91;&#91;"1","a"],&#91;"3","b"],&#91;"5","c"]]</code> | <code>&#91;&#91;"1","a"],&#91;"2","b"],&#91;"4","c"]]</code> |

### writes: an UPDATE that may not give the same value twice counts the rows that it matches

The same manual page: each of these leaves its rows as they were, and the servers count none.

Reasons: [affected-rows](#affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>UPDATE c SET v = (SELECT 1) WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 3 <code>UPDATE c SET v = 1 WHERE k IN ('a', 'b', 'c') ORDER BY id LIMIT 2</code> | affected | <code>0</code> | <code>0</code> | <code>2</code> |
| 4 <code>UPDATE c SET v = 2 WHERE k = 'c' LIMIT 1</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 5 <code>UPDATE c SET v = IF(v = 1, 1, v)</code> | affected | <code>0</code> | <code>0</code> | <code>3</code> |
| 6 <code>UPDATE c SET v = CASE WHEN k = 'a' THEN 1 ELSE v END</code> | affected | <code>0</code> | <code>0</code> | <code>3</code> |
| 7 <code>UPDATE c SET v = v + 0, amount = v WHERE k = 'c'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 8 <code>UPDATE IGNORE c SET v = 1 WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 9 <code>UPDATE c AS x SET x.v = 1 WHERE x.k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 10 <code>UPDATE c SET v = 2, v = 1 WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 11 <code>UPDATE c SET b = 'bin' WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 12 <code>UPDATE c SET ch = 'a ' WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 14 <code>UPDATE c SET v = @one WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |

### writes: an upsert that may not give the same value twice counts 2 for a row that it leaves

The same page of the manual: the servers count none and give no id.

Reasons: [upsert-affected-rows](#upsert-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = (SELECT 11)</code> | affected | <code>0</code> | <code>0</code> | <code>2</code> |
| 2 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = (SELECT 11)</code> | id | <code>0</code> | <code>0</code> | <code>1</code> |
| 3 <code>SELECT ROW&#95;COUNT() AS n</code> | rows | <code>&#91;&#91;"0"]]</code> | <code>&#91;&#91;"0"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 4 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = IF(v &gt; 0, v, 0)</code> | affected | <code>0</code> | <code>0</code> | <code>2</code> |
| 4 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = IF(v &gt; 0, v, 0)</code> | id | <code>0</code> | <code>0</code> | <code>1</code> |
| 5 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = 12, v = 11</code> | affected | <code>0</code> | <code>0</code> | <code>2</code> |
| 5 <code>INSERT INTO b (k, v) VALUES ('a', 1) ON DUPLICATE KEY UPDATE v = 12, v = 11</code> | id | <code>0</code> | <code>0</code> | <code>1</code> |

### writes: REPLACE counts the rows that it deletes too

MySQL manual, REPLACE Statement: "the affected-rows count is the sum of the rows deleted and inserted".

Reasons: [replace-affected-rows](#replace-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>REPLACE INTO r (id, k, v) VALUES (1, 'a', 2)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 4 <code>SELECT ROW&#95;COUNT() AS n</code> | rows | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"2"]]</code> | <code>&#91;&#91;"1"]]</code> |
| 5 <code>REPLACE INTO r (id, k, v) VALUES (1, 'a', 2)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 6 <code>REPLACE INTO r (id, k, v) VALUES (2, 'c', 3)</code> | affected | <code>3</code> | <code>3</code> | <code>1</code> |
| 7 <code>REPLACE INTO r (id, k, v) VALUES (1, 'a', 4), (9, 'z', 1)</code> | affected | <code>3</code> | <code>3</code> | <code>2</code> |
| 8 <code>SELECT ROW&#95;COUNT() AS n</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"2"]]</code> |

### writes: the id of an upsert that gives its id a value built from another assignment

The same rule: the servers give the id that the row is left with.

Reasons: [upsert-insert-id](#upsert-insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO u (k, n) VALUES ('y', 3) ON DUPLICATE KEY UPDATE n = n + 2, id = id + n</code> | id | <code>6</code> | <code>6</code> | <code>0</code> |

### writes: the ids that are taken and not used are not the same ones

MySQL manual, AUTO_INCREMENT Handling in InnoDB, "lost" auto-increment values of "mixed-mode inserts": the number of the next id is another one, but it is the id of the right row.

Reasons: [unused-ids](#unused-ids).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>INSERT INTO m (k) VALUES ('l')</code> | id | <code>304</code> | <code>304</code> | <code>303</code> |
| 7 <code>INSERT INTO n (k) VALUES ('h'), ('i') ON DUPLICATE KEY UPDATE v = 1</code> | id | <code>2</code> | <code>2</code> | <code>3</code> |
| 11 <code>INSERT IGNORE INTO o (k) VALUES ('h'), ('i')</code> | id | <code>2</code> | <code>2</code> | <code>3</code> |

### writes: the id after an INSERT of several rows that fails, or whose ids are not plain numbers

MySQL manual, LAST_INSERT_ID(): after a statement that fails its value is undefined; here it is left as it was.

Reasons: [insert-id](#insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 4 <code>SELECT LAST&#95;INSERT&#95;ID()</code> | rows | <code>&#91;&#91;"102"]]</code> | <code>&#91;&#91;"102"]]</code> | <code>&#91;&#91;"101"]]</code> |
| 7 <code>SELECT LAST&#95;INSERT&#95;ID()</code> | rows | <code>&#91;&#91;"202"]]</code> | <code>&#91;&#91;"202"]]</code> | <code>&#91;&#91;"101"]]</code> |
| 10 <code>INSERT IGNORE INTO o (id, k) VALUES (NULL, 's'), (5, 't'), (NULL, 'h')</code> | id | <code>11</code> | <code>11</code> | <code>5</code> |
| 11 <code>SELECT id, k FROM o WHERE id = LAST&#95;INSERT&#95;ID()</code> | rows | <code>&#91;&#91;"11","s"]]</code> | <code>&#91;&#91;"11","s"]]</code> | <code>&#91;&#91;"5","t"]]</code> |

### writes: a DECIMAL column is read with the digits of its scale

FacturaScripts 2026.85, the DECIMAL(10,2) amounts of a document, which came back as 1.5 and 1 and are 1.50 and 1.00; and any application that keeps money in a DECIMAL.

Reasons: [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 20 <code>ALTER TABLE amounts MODIFY price DECIMAL(12,4)</code> | affected | <code>9</code> | <code>9</code> | <code>0</code> |

### writes: what a DECIMAL still shows in another way

MySQL manual, "Precision Math" and "Cast Functions": a DECIMAL has up to 65 digits and becomes a text with all of them; SQLite keeps it as a REAL, with 15.

Reasons: [decimal-display](#decimal-display), [result-types](#result-types), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT CONCAT(price, ' EUR'), CAST(price AS CHAR), LENGTH(price), CONCAT(price &#42; 2, 'x'), CONCAT(ROUND(price, …</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","5","107.94x","54.0x"],&#91;"-15.00 EUR","-15.00","6","-30.00x","-15.0x"],&#91;"0.10 EUR","0.10","4","0.20x","0.1x"]]</code> | <code>&#91;&#91;"53.97 EUR","53.97","5","107.94x","54.0x"],&#91;"-15.00 EUR","-15.00","6","-30.00x","-15.0x"],&#91;"0.10 EUR","0.10","4","0.20x","0.1x"]]</code> | <code>&#91;&#91;"53.97 EUR","53.97","5","107.94x","54x"],&#91;"-15.0 EUR","-15.0","5","-30.0x","-15x"],&#91;"0.1 EUR","0.1","3","0.2x","0.1x"]]</code> |
| 3 <code>SELECT GROUP&#95;CONCAT(price) FROM amounts</code> | rows | <code>&#91;&#91;"53.97,-15.00,0.10"]]</code> | <code>&#91;&#91;"53.97,-15.00,0.10"]]</code> | <code>&#91;&#91;"53.97,-15.0,0.1"]]</code> |
| 4 <code>SELECT whole, ROUND(price), ROUND(price, -1), SUM(units), SUM(whole), TRUNCATE(price, 0) FROM amounts GROUP BY…</code> | types | <code>&#91;"string","string","string","string","string","string"]</code> | <code>&#91;"string","string","string","string","string","string"]</code> | <code>&#91;"float","int","int","int","float","int"]</code> |
| 5 <code>SELECT big FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"1.5000000000"],&#91;"12345678901234567890.1234567891"],&#91;"123456.5000000000"]]</code> | <code>&#91;&#91;"1.5000000000"],&#91;"12345678901234567890.1234567891"],&#91;"123456.5000000000"]]</code> | <code>&#91;&#91;"1.5000000000"],&#91;"12345678901234567000"],&#91;"123456.5000000000"]]</code> |
| 6 <code>SELECT price &#42; rate &#42; rate &#42; 1.000 FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"53.97000000000000000"],&#91;"-843.75000000000000000"],&#91;"0.00100000000000000"]]</code> | <code>&#91;&#91;"53.97000000000000000"],&#91;"-843.75000000000000000"],&#91;"0.00100000000000000"]]</code> | <code>&#91;&#91;"53.97000000000000000"],&#91;"-843.75000000000000000"],&#91;"0.001"]]</code> |
| 7 <code>SELECT IFNULL(price, 'n/a'), IF(id = 1, price, 'x'), CASE WHEN id = 1 THEN price ELSE 'none' END FROM amounts …</code> | types | <code>&#91;"string","string","string"]</code> | <code>&#91;"string","string","string"]</code> | <code>&#91;"float","float","float"]</code> |
| 7 <code>SELECT IFNULL(price, 'n/a'), IF(id = 1, price, 'x'), CASE WHEN id = 1 THEN price ELSE 'none' END FROM amounts …</code> | rows | <code>&#91;&#91;"53.97","53.97","53.97"],&#91;"-15.00","x","none"],&#91;"0.10","x","none"]]</code> | <code>&#91;&#91;"53.97","53.97","53.97"],&#91;"-15.00","x","none"],&#91;"0.10","x","none"]]</code> | <code>&#91;&#91;"53.97","53.97","53.97"],&#91;"-15","x","none"],&#91;"0.1","x","none"]]</code> |
| 8 <code>SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT NULL</code> | types | <code>&#91;"string"]</code> | <code>&#91;"string"]</code> | <code>&#91;"float"]</code> |
| 8 <code>SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT NULL</code> | rows | <code>&#91;&#91;"-15.00"],&#91;null]]</code> | <code>&#91;&#91;"-15.00"],&#91;null]]</code> | <code>&#91;&#91;"-15"],&#91;null]]</code> |
| 9 <code>SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT 'x'</code> | types | <code>&#91;"string"]</code> | <code>&#91;"string"]</code> | <code>&#91;"float"]</code> |
| 9 <code>SELECT price FROM amounts WHERE id = 2 UNION ALL SELECT 'x'</code> | rows | <code>&#91;&#91;"-15.00"],&#91;"x"]]</code> | <code>&#91;&#91;"-15.00"],&#91;"x"]]</code> | <code>&#91;&#91;"-15"],&#91;"x"]]</code> |
| 10 <code>SELECT (SELECT MAX(price) FROM amounts) + 1, (SELECT rate FROM amounts WHERE id = 1) &#42; 2</code> | types | <code>&#91;"string","string"]</code> | <code>&#91;"string","string"]</code> | <code>&#91;"float","float"]</code> |
| 10 <code>SELECT (SELECT MAX(price) FROM amounts) + 1, (SELECT rate FROM amounts WHERE id = 1) &#42; 2</code> | rows | <code>&#91;&#91;"54.97","2.000000"]]</code> | <code>&#91;&#91;"54.97","2.000000"]]</code> | <code>&#91;&#91;"54.97","2"]]</code> |
| 11 <code>SELECT units AS price, price AS units FROM amounts /&#42;!40100 FORCE INDEX (PRIMARY) &#42;/ ORDER BY id</code> | types | <code>&#91;"int","string"]</code> | <code>&#91;"int","string"]</code> | <code>&#91;"int","float"]</code> |
| 11 <code>SELECT units AS price, price AS units FROM amounts /&#42;!40100 FORCE INDEX (PRIMARY) &#42;/ ORDER BY id</code> | rows | <code>&#91;&#91;"3","53.97"],&#91;"5","-15.00"],&#91;"6","0.10"]]</code> | <code>&#91;&#91;"3","53.97"],&#91;"5","-15.00"],&#91;"6","0.10"]]</code> | <code>&#91;&#91;"3","53.97"],&#91;"5","-15"],&#91;"6","0.1"]]</code> |
| 12 <code>SELECT price / 3 AS q, SUM(price) AS s FROM amounts /&#42;!40100 FORCE INDEX (PRIMARY) &#42;/</code> | types | <code>&#91;"string","string"]</code> | <code>&#91;"string","string"]</code> | <code>&#91;"float","float"]</code> |
| 12 <code>SELECT price / 3 AS q, SUM(price) AS s FROM amounts /&#42;!40100 FORCE INDEX (PRIMARY) &#42;/</code> | rows | <code>&#91;&#91;"17.990000","39.07"]]</code> | <code>&#91;&#91;"17.990000","39.07"]]</code> | <code>&#91;&#91;"17.99","39.07"]]</code> |
| 13 <code>SELECT IF(price &gt; 0, price, 0), IF(price &gt; 0, price, rate), CASE WHEN price &gt; 0 THEN price ELSE 0 END FROM amo…</code> | rows | <code>&#91;&#91;"53.97","53.97","53.97"],&#91;"0","7.500000","0"],&#91;"0.10","0.10","0.10"]]</code> | <code>&#91;&#91;"53.97","53.970000","53.97"],&#91;"0.00","7.500000","0.00"],&#91;"0.10","0.100000","0.10"]]</code> | <code>&#91;&#91;"53.97","53.970000","53.97"],&#91;"0.00","7.500000","0.00"],&#91;"0.10","0.100000","0.10"]]</code> (as MariaDB 11.8) |
| 14 <code>SELECT ROUND(price, 4), TRUNCATE(price, 4), ROUND(1.2, 3) FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"53.97","53.97","1.2"],&#91;"-15.00","-15.00","1.2"],&#91;"0.10","0.10","1.2"]]</code> | <code>&#91;&#91;"53.9700","53.9700","1.200"],&#91;"-15.0000","-15.0000","1.200"],&#91;"0.1000","0.1000","1.200"]]</code> | <code>&#91;&#91;"53.97","53.97","1.2"],&#91;"-15.00","-15.00","1.2"],&#91;"0.10","0.10","1.2"]]</code> (as MySQL 8.4) |
| 16 <code>SELECT price, price &#42; 2 FROM amounts ORDER BY id</code> | types | <code>&#91;"string","string"]</code> | <code>&#91;"string","string"]</code> | <code>&#91;"float","float"]</code> |
| 16 <code>SELECT price, price &#42; 2 FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"53.97","107.94"],&#91;"-15.00","-30.00"],&#91;"0.10","0.20"]]</code> | <code>&#91;&#91;"53.97","107.94"],&#91;"-15.00","-30.00"],&#91;"0.10","0.20"]]</code> | <code>&#91;&#91;"53.97","107.94"],&#91;"-15","-30"],&#91;"0.1","0.2"]]</code> |

### writes: an UPDATE writes a date in the form of its type, also one that ALTER TABLE left in another

MySQL manual, ALTER TABLE, "Changing the Column Data Type": the values are converted; an update of a plugin that makes a DATETIME a DATE and writes it back.

Reasons: [affected-rows](#affected-rows), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>ALTER TABLE a MODIFY x DATE</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 3 <code>UPDATE a SET x = x</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 8 <code>ALTER TABLE b MODIFY x DATETIME</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 9 <code>UPDATE b SET x = COALESCE(x, NULL)</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 13 <code>ALTER TABLE y MODIFY x YEAR</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 14 <code>UPDATE y SET x = y.x</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 19 <code>UPDATE d SET tm = '10:00', y = 24, ts = ts</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |

## With the collations of MySQL

`collations.json` tells the same as `baseline.json` for an engine that was opened with the option `mysql_collations`, which gives a text column
the collation that it has in MySQL. Of the 469 statements, it then answers 131 like both servers, and 19 in another way that is not theirs either. It answers 6 in another way than them that it answered like them without the option.

| Scenario | Statements that differ | Of them, like the servers with the option | That differ with the option |
| --- | ---: | ---: | ---: |
| audit: a time and an interval of days | 1 | 0 | 1 |
| audit: what the audit found and is as it was | 6 | 0 | 6 |
| audit: a foreign key to a table that is made later | 5 | 0 | 5 |
| audit: what a session answers about its variables | 6 | 0 | 6 |
| audit: how SHOW CREATE TABLE writes a spatial index and a text column | 2 | 0 | 2 |
| audit: what measures a geometry or builds one, asked one by one | 7 | 0 | 7 |
| audit: a number of more than 15 digits in a DECIMAL column | 4 | 0 | 4 |
| audit: letters that are not another one with an accent, in the order of a list | 4 | 0 | 4 |
| audit: a distance and a box on the globe, with the latitude first and the longitude first | 5 | 0 | 5 |
| audit: a write that nobody commits with autocommit off | 1 | 0 | 1 |
| audit: a name that is an alias too, and what comes after an operator that is a word | 4 | 2 | 2 |
| facturascripts: the reference of a product is unique whatever its case and its accents [unique] | 10 | 9 | 4 |
| facturascripts: the reference of a product is unique whatever its case and its accents [scan] | 6 | 6 | 0 |
| facturascripts: a reference that is longer than its column | 5 | 0 | 5 |
| facturascripts: what does not fit is cut when the mode is not strict | 2 | 0 | 2 |
| facturascripts: the totals of an invoice | 1 | 0 | 1 |
| facturascripts: amounts in DECIMAL columns keep their scale | 6 | 0 | 6 |
| fulltext: a boolean search and its operators | 1 | 0 | 1 |
| fulltext: what a boolean search takes for a word | 2 | 0 | 2 |
| fulltext: a search in natural language, sorted by its relevance | 1 | 0 | 1 |
| fulltext: the mistakes of a search | 2 | 0 | 2 |
| fulltext: the relevance after each write | 2 | 0 | 2 |
| fulltext: the start of a word that a row has in several words | 3 | 0 | 3 |
| fulltext: the columns that a search cannot have | 1 | 0 | 1 |
| fulltext: a boolean search with a limit and without an order | 1 | 0 | 1 |
| fulltext: what a search cannot do yet | 5 | 0 | 5 |
| limits: spaces after the length are cut, and IGNORE cuts the rest | 2 | 0 | 2 |
| limits: a text that is copied from a column into a shorter one | 5 | 0 | 5 |
| limits: a text is cut to its column when the mode is not strict | 1 | 0 | 1 |
| limits: a column is not made smaller than what it holds | 4 | 0 | 4 |
| limits: a column that is made smaller cuts what it holds when the mode is not strict | 2 | 0 | 2 |
| limits: what is not measured | 11 | 0 | 11 |
| limits: an ALTER TABLE looks at the rows only of a column that it makes smaller | 3 | 0 | 3 |
| limits: an ALTER TABLE on a table with CHECK constraints of its own | 5 | 0 | 5 |
| limits: a default that is longer than its column is refused | 3 | 0 | 3 |
| limits: a number that is written into a text column | 3 | 0 | 3 |
| moodle: sql_equal() with and without the case and the accents [scan] | 3 | 3 | 0 |
| moodle: sql_equal() with and without the case and the accents [indexed] | 3 | 3 | 0 |
| moodle: change_field_precision() refuses to cut what a column holds | 5 | 0 | 5 |
| omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB | 5 | 0 | 5 |
| omeka: a property that is exactly a text, or is not [scan] | 6 | 6 | 0 |
| omeka: a property that is exactly a text, or is not [indexed] | 6 | 6 | 0 |
| shared: texts are equal under the collation of their column [scan] | 15 | 15 | 0 |
| shared: texts are equal under the collation of their column [indexed] | 15 | 15 | 0 |
| shared: a unique key refuses what its collation takes for the same text | 6 | 4 | 4 |
| shared: two literals are equal under the collation of the connection | 3 | 1 | 2 |
| shared: what a write tells its caller | 3 | 0 | 3 |
| shared: an upsert tells whether it inserted, changed or left the row | 7 | 0 | 7 |
| shared: an id that a transaction took is not given again | 4 | 0 | 4 |
| shared: the database is the same after it is opened again | 5 | 1 | 4 |
| shared: the names and the types of the columns of a result | 2 | 0 | 2 |
| spatial: the polygon around a point has 32 corners in MySQL | 5 | 0 | 5 |
| spatial: the radius of a buffer | 10 | 0 | 10 |
| spatial: two numbers that differ in their last bit are the same for MySQL | 1 | 0 | 1 |
| spatial: features and a place in two reference systems | 7 | 0 | 7 |
| spatial: DataTypeGeometry gives its geographies the reference system 4326 | 5 | 0 | 5 |
| spatial: DataTypeGeometry gives the reference system 4326 to a geography that is not on the globe | 10 | 0 | 10 |
| spatial: the reference system, the points of a line and the ring of a polygon | 9 | 0 | 9 |
| spatial: the numbers of a geometry as a text, and a collection with nothing in it | 8 | 0 | 8 |
| spatial: bytes with too few points are no geometry for MySQL | 7 | 0 | 7 |
| spatial: a ring that bytes leave open has its last side | 6 | 0 | 6 |
| spatial: a multi-geometry with a member of another kind | 25 | 0 | 25 |
| spatial: the searches of DataTypeGeometry are refused | 10 | 0 | 10 |
| spatial: the groups of maps of Mapping, and what else measures, are refused | 8 | 0 | 8 |
| unicode: each collation takes its own texts for the same one [scan] | 14 | 14 | 0 |
| unicode: each collation takes its own texts for the same one [indexed] | 14 | 14 | 0 |
| unicode: a collation that the statement names | 8 | 8 | 0 |
| unicode: a table that changes keeps the collation of its columns | 13 | 10 | 3 |
| unicode: a table without a text column gets one [a date] | 3 | 2 | 1 |
| unicode: a table without a text column gets one [JSON] | 3 | 2 | 1 |
| unicode: a table without a text column gets one [dates and a number] | 3 | 2 | 1 |
| unicode: what is computed from a text column | 11 | 4 | 7 |
| unicode: a text column next to one of another collation | 8 | 3 | 6 |
| unicode: which letter comes first | 6 | 1 | 5 |
| unicode: a row that a unique key refuses takes an id | 3 | 0 | 3 |
| writes: an UPDATE that may not give the same value twice counts the rows that it matches | 12 | 0 | 12 |
| writes: an upsert that may not give the same value twice counts 2 for a row that it leaves | 4 | 0 | 4 |
| writes: REPLACE counts the rows that it deletes too | 6 | 0 | 6 |
| writes: the id of an upsert that gives its id a value built from another assignment | 1 | 0 | 1 |
| writes: the ids that are taken and not used are not the same ones | 3 | 0 | 3 |
| writes: the id after an INSERT of several rows that fails, or whose ids are not plain numbers | 4 | 0 | 4 |
| writes: a DECIMAL column is read with the digits of its scale | 1 | 0 | 1 |
| writes: what a DECIMAL still shows in another way | 14 | 0 | 14 |
| writes: an UPDATE writes a date in the form of its type, also one that ALTER TABLE left in another | 7 | 0 | 7 |

The statements that the option answers in another way, and still not like the servers:

| Scenario | Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine | Engine with the option |
| --- | --- | --- | --- | --- | --- | --- |
| facturascripts: the reference of a product is unique whatever its case and its accents [unique] | 5 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,st…</code> | id | <code>4</code> | <code>4</code> | As the servers | <code>2</code> |
| facturascripts: the reference of a product is unique whatever its case and its accents [unique] | 7 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,st…</code> | id | <code>6</code> | <code>6</code> | As the servers | <code>3</code> |
| facturascripts: the reference of a product is unique whatever its case and its accents [unique] | 8 <code>SELECT LAST&#95;INSERT&#95;ID() as num;</code> | rows | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"6"]]</code> | As the servers | <code>&#91;&#91;"3"]]</code> |
| facturascripts: the reference of a product is unique whatever its case and its accents [unique] | 9 <code>SELECT idvariante, referencia FROM variantes ORDER BY idvariante ASC;</code> | rows | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"4","CAFÉ-01"],&#91;"6","CAFE-02"]]</code> | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"4","CAFÉ-01"],&#91;"6","CAFE-02"]]</code> | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"2","camiseta-ñu"],&#91;"3","Camiseta-Nu"],&#91;"4","CAFÉ-01"],&#91;"5","cafe-01"],&#91;"6","CAFE-02"]]</code> | <code>&#91;&#91;"1","CAMISETA-ÑU"],&#91;"2","CAFÉ-01"],&#91;"3","CAFE-02"]]</code> |
| shared: a unique key refuses what its collation takes for the same text | 5 <code>INSERT INTO tags (name, code) VALUES ('Josefa', 'A')</code> | id | <code>5</code> | <code>5</code> | As the servers | <code>2</code> |
| shared: a unique key refuses what its collation takes for the same text | 7 <code>INSERT IGNORE INTO tags (name, code) VALUES ('JOSE', 'e'), ('Pepe', 'f…</code> | id | <code>7</code> | <code>7</code> | As the servers | <code>4</code> |
| shared: a unique key refuses what its collation takes for the same text | 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> | <code>1</code> |
| shared: a unique key refuses what its collation takes for the same text | 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | id | <code>10</code> | <code>10</code> | <code>9</code> | <code>6</code> |
| shared: a unique key refuses what its collation takes for the same text | 11 <code>SELECT id, name, code FROM tags ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","a"],&#91;"2","jose","h"],&#91;"3","JOSÉ","c"],&#91;"4","José ","d"],&#91;"7","Pepe","f"],&#91;"9","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","h"],&#91;"4","Pepe","f"],&#91;"6","JOSEFA","i"]]</code> |
| shared: the database is the same after it is opened again | 9 <code>INSERT INTO kept (name, code) VALUES ('Zoë', 'a')</code> | id | <code>5</code> | <code>5</code> | <code>4</code> | <code>3</code> |
| shared: the database is the same after it is opened again | 10 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"4"]]</code> | <code>&#91;&#91;"3"]]</code> |
| shared: the database is the same after it is opened again | 11 <code>SELECT id FROM kept WHERE name = 'pena' OR code = 'a' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"]]</code> |
| shared: the database is the same after it is opened again | 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDE…</code> | rows | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"3","jose","0.00"],&#91;"4","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"3","Zoë","0.00"]]</code> |
| unicode: a table that changes keeps the collation of its columns | 19 <code>INSERT INTO pages (title, slug) VALUES ('cafe', 'again')</code> | id | <code>5</code> | <code>5</code> | As the servers | <code>3</code> |
| unicode: a table that changes keeps the collation of its columns | 19 <code>INSERT INTO pages (title, slug) VALUES ('cafe', 'again')</code> | answer | 1 affected, id 5 | 1 affected, id 5 | error 1062 (23000) | As the servers |
| unicode: a table that changes keeps the collation of its columns | 22 <code>SELECT id, title, slug FROM pages ORDER BY id</code> | rows | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"5","cafe","again"]]</code> | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"5","cafe","again"]]</code> | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"3","cafe","other"],&#91;"4","Café ","padded"]]</code> | <code>&#91;&#91;"1","Café","cafe"],&#91;"2","Té","te "],&#91;"3","cafe","again"]]</code> |
| unicode: a table without a text column gets one [a date] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | id | <code>3</code> | <code>3</code> | As the servers | <code>1</code> |
| unicode: a table without a text column gets one [a date] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) | As the servers |
| unicode: a table without a text column gets one [JSON] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | id | <code>3</code> | <code>3</code> | As the servers | <code>1</code> |
| unicode: a table without a text column gets one [JSON] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) | As the servers |
| unicode: a table without a text column gets one [dates and a number] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | id | <code>3</code> | <code>3</code> | As the servers | <code>1</code> |
| unicode: a table without a text column gets one [dates and a number] | 3 <code>INSERT INTO onlydate (name) VALUES ('José')</code> | answer | 1 affected, id 3 | 1 affected, id 3 | error 1062 (23000) | As the servers |
| unicode: what is computed from a text column | 11 <code>SELECT id, STRCMP(name, 'jose') AS compared, FIELD(name, 'x', 'JOSÉ') …</code> | rows | <code>&#91;&#91;"1","0","2"],&#91;"2","0","2"],&#91;"3","0","2"],&#91;"4","1","0"]]</code> | <code>&#91;&#91;"1","0","2"],&#91;"2","0","2"],&#91;"3","0","2"],&#91;"4","1","0"]]</code> | <code>&#91;&#91;"1","1","0"],&#91;"2","1","0"],&#91;"3","0","0"],&#91;"4","1","0"]]</code> | <code>&#91;&#91;"1","1","2"],&#91;"2","1","2"],&#91;"3","0","2"],&#91;"4","1","0"]]</code> |
| unicode: a text column next to one of another collation | 2 <code>SELECT id FROM people WHERE name = code ORDER BY id</code> | rows | <code>&#91;&#91;"2"],&#91;"3"]]</code> | <code>&#91;&#91;"2"],&#91;"3"]]</code> | As the servers | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> |
| unicode: a text column next to one of another collation | 4 <code>SELECT a.id, b.id FROM people a JOIN people b ON a.name = b.code ORDER…</code> | rows | <code>&#91;&#91;"1","4"],&#91;"2","1"],&#91;"2","2"],&#91;"3","3"],&#91;"4","1"],&#91;"4","2"]]</code> | <code>&#91;&#91;"1","4"],&#91;"2","1"],&#91;"2","2"],&#91;"3","3"],&#91;"4","1"],&#91;"4","2"]]</code> | <code>&#91;&#91;"1","4"],&#91;"2","2"],&#91;"3","1"],&#91;"3","3"],&#91;"4","1"],&#91;"4","3"]]</code> | <code>&#91;&#91;"1","1"],&#91;"1","2"],&#91;"1","3"],&#91;"1","4"],&#91;"2","1"],&#91;"2","2"],&#91;"2","3"],&#91;"2","4"],&#91;"3","1"],&#91;"3","2"],&#91;"3","3"],&#91;"3","4"],&#91;"4","1"],&#91;"4","2"],&#91;"4","3"]…</code> |
| unicode: a text column next to one of another collation | 6 <code>SELECT id FROM people WHERE name IN (SELECT code FROM people WHERE id …</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> |
| unicode: which letter comes first | 2 <code>SELECT id FROM letters WHERE name &gt; 'z' ORDER BY id</code> | rows | <code>&#91;]</code> | <code>&#91;]</code> | <code>&#91;&#91;"1"],&#91;"4"],&#91;"6"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> | <code>&#91;&#91;"4"],&#91;"6"],&#91;"8"],&#91;"9"],&#91;"10"]]</code> |
| unicode: which letter comes first | 3 <code>SELECT id FROM letters WHERE name &lt; 'o' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"3"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> | <code>&#91;&#91;"1"],&#91;"3"],&#91;"6"],&#91;"7"],&#91;"8"],&#91;"9"],&#91;"10"],&#91;"11"]]</code> | <code>&#91;&#91;"3"],&#91;"7"]]</code> | <code>&#91;&#91;"1"],&#91;"3"],&#91;"7"],&#91;"11"]]</code> |
| unicode: which letter comes first | 4 <code>SELECT id FROM letters WHERE name BETWEEN 'n' AND 'p' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"],&#91;"5"]]</code> | <code>&#91;&#91;"2"],&#91;"3"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"3"],&#91;"5"]]</code> |
| unicode: which letter comes first | 7 <code>SELECT MIN(name) AS first, MAX(name) AS last, MIN(newer) AS newer&#95;firs…</code> | rows | <code>&#91;&#91;"æ","z","æ","z"]]</code> | <code>&#91;&#91;"æ","z","æ","z"]]</code> | <code>&#91;&#91;"e","ł","e","ł"]]</code> | <code>&#91;&#91;"e","ł","æ","z"]]</code> |
