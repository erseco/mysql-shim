# How the engine differs from the servers in the scenarios of the Playgrounds

`php tests/differential/baseline.php --write` wrote this from `cases/`, `answers/` and the engine. Do not edit it:
`README.md` tells how it is made and what each part of an answer is.

The answers are those of MySQL 8.4 (8.4.13) and MariaDB 11.8 (11.8.10-MariaDB-ubu2404). Of 618 statements in 43 scenarios, the engine answers 201 in another way than at least one of the two, in 36 scenarios. It answers every other one as both do, with and without its direct path.

## By reason

| Reason | Scenarios | Told in `docs/known-differences.md` |
| --- | ---: | --- |
| <a id="unicode-equality"></a>`=`, `<>`, `IN`, `GROUP BY`, `DISTINCT`, `UNION` and unique keys take two texts for the same one only when they differ in the case of ASCII letters | 11 | Under "`LIKE` and `ORDER BY` ignore the case and the accents" |
| <a id="trailing-spaces"></a>Spaces at the end of a text count in a comparison and in a unique key | 4 | Under "Trailing spaces count" |
| <a id="column-limits"></a>The range of a number is not enforced on a write, nor the bytes of a `TEXT` or a `BLOB`, nor a text after a NUL character, and an `ALTER TABLE` to fewer decimals does not round the rows | 2 | Under "The range of a number is not enforced when it is written" |
| <a id="copied-text"></a>MySQL answers 1265, and not 1406, to a text that it copies from a column, or from the temporary table of a query, into a shorter column, also when only the spaces at its end do not fit. MariaDB answers as for any other text, and so does the engine | 1 | Under "MySQL, and not MariaDB, answers 1265 and not 1406" |
| <a id="cut-then-read"></a>When the mode is not strict and an `UPDATE` cuts a text to its column, the assignments after it read the whole text | 1 | Under "When the mode is not strict and an `UPDATE` cuts a text" |
| <a id="number-as-text"></a>A number with decimals or an exponent that is written into a text column is measured, and kept, as SQLite writes it | 1 | Under "A text that is longer than its" |
| <a id="check-constraint-error"></a>A row that breaks a `CHECK` constraint is error 19 with SQLSTATE 23000, which are the ones of SQLite. MySQL answers 3819 with HY000, and MariaDB 4025 with 23000 | 1 | Under "A row that breaks a `CHECK` constraint" |
| <a id="new-check-unseen"></a>An `ALTER TABLE` that cuts a text, when the mode is not strict, and adds a `CHECK` constraint in the same statement does not look at the rows for the new constraint | 1 | Under "An `ALTER TABLE` that makes a column smaller" |
| <a id="spatial-functions"></a>The spatial functions that compare or build geometries, such as `ST_Buffer()` and `ST_Intersects()`, are errors | 3 | Under "These fail with an error" |
| <a id="fulltext-boolean"></a>A boolean full-text search ignores parentheses, `>`, `<` and `~`, and takes a query with a mistake | 1 | Under "`MATCH … AGAINST` finds the words that InnoDB finds" |
| <a id="fulltext-relevance"></a>`MATCH … AGAINST` as a value is not the relevance of InnoDB, so rows sorted by it may come in another order | 1 | Under "`MATCH … AGAINST` finds the words that InnoDB finds" |
| <a id="decimal-display"></a>A `DECIMAL` shows without the zeros of its scale, and what is computed from it with all its digits | 3 | Under "Numbers follow SQLite" |
| <a id="result-types"></a>A `DECIMAL`, and what the servers compute as one, such as `SUM()` and a division, is a number in PHP and not a text | 3 | No |
| <a id="affected-rows"></a>An `UPDATE` counts the rows it matched, also the ones it left as they were | 2 | Under "Affected rows count what the statement matched" |
| <a id="upsert-affected-rows"></a>`ON DUPLICATE KEY UPDATE` and `REPLACE` count 1 for a row that they change, and not 2, and 1 for a row that they leave as it was, and not 0 | 4 | Under "Affected rows count what the statement matched" |
| <a id="alter-affected-rows"></a>An `ALTER TABLE` that rewrites a table counts no rows | 7 | No |
| <a id="insert-id"></a>The id after an `INSERT` of several rows of which some are ignored, updated or bring their own, and after a `ROLLBACK` or an `INSERT` of several rows that failed, is not always the one of the servers | 5 | Under "After an `INSERT` where only some of the rows have an id of their own" |
| <a id="row-count"></a>`ROW_COUNT()` is an error | 1 | Under "`GROUP BY … WITH ROLLUP` is refused" |
| <a id="text-functions"></a>`STRCMP()`, `FIELD()`, `MIN()` and `MAX()` of a text, and a `LIKE` between two literals on the direct path, compare byte by byte | 3 | No |
| <a id="servers-disagree"></a>MySQL and MariaDB do not give the same answer, and the engine gives the one of MySQL | 3 | No |
| <a id="warnings"></a>`SHOW WARNINGS` never has rows | 3 | No |

## Where MySQL and MariaDB do not agree

The engine can be like one of them at most. Each has its own file in `answers/`.

| Scenario | Statement | Part | MySQL 8.4 | MariaDB 11.8 |
| --- | --- | --- | --- | --- |
| facturascripts: the totals of an invoice | 10 <code>SELECT ROUND(pvptotal &#42; iva / 100, 2) AS cuota, ROUND(cantidad &#42; pvpun…</code> | rows | <code>&#91;&#91;"11.33","53.973"],&#91;"0.12","1.23457"],&#91;"-0.6","-15"],&#91;"0.02","0.1"],&#91;"0.04","0.2"]]</code> | <code>&#91;&#91;"11.33","53.97300"],&#91;"0.12","1.23457"],&#91;"-0.60","-15.00000"],&#91;"0.02","0.10000"],&#91;"0.04","0.20000"]]</code> |
| facturascripts: amounts in DECIMAL columns keep their scale | 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cade…</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.00 …</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0.00"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.…</code> |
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

## By scenario

### facturascripts: the reference of a product is unique whatever its case and its accents [unique]

FacturaScripts 2026.85, Core/Table/variantes.xml (uniq_variantes_referencia) and Variante::test(), with the collation of the installer.

Reasons: [unicode-equality](#unicode-equality).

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

Reasons: [unicode-equality](#unicode-equality).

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

Reasons: [decimal-display](#decimal-display), [result-types](#result-types), [column-limits](#column-limits), [servers-disagree](#servers-disagree).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT importe, tasaconv, gastos FROM pagos ORDER BY id ASC;</code> | types | <code>&#91;"string","string","string"]</code> | <code>&#91;"string","string","string"]</code> | <code>&#91;"float","float","float"]</code> |
| 2 <code>SELECT importe, tasaconv, gastos FROM pagos ORDER BY id ASC;</code> | rows | <code>&#91;&#91;"53.97","1.000000","0.00"],&#91;"1.23","1234.567891",null],&#91;"-15.00","7.500000","2.50"],&#91;"0.10","0.100000","0.10"],&#91;"100.00","1.000000","10.00"]]</code> | <code>&#91;&#91;"53.97","1.000000","0.00"],&#91;"1.23","1234.567891",null],&#91;"-15.00","7.500000","2.50"],&#91;"0.10","0.100000","0.10"],&#91;"100.00","1.000000","10.00"]]</code> | <code>&#91;&#91;"53.97","1","0"],&#91;"1.23","1234.567891",null],&#91;"-15","7.5","2.5"],&#91;"0.1","0.1","0.1"],&#91;"100","1","10"]]</code> |
| 3 <code>SELECT SUM(importe) AS total, AVG(importe) AS media, MIN(importe) AS menor, MAX(tasaconv) AS mayor, SUM(gastos…</code> | types | <code>&#91;"string","string","string","string","string"]</code> | <code>&#91;"string","string","string","string","string"]</code> | <code>&#91;"float","float","float","float","float"]</code> |
| 3 <code>SELECT SUM(importe) AS total, AVG(importe) AS media, MIN(importe) AS menor, MAX(tasaconv) AS mayor, SUM(gastos…</code> | rows | <code>&#91;&#91;"140.30","28.060000","-15.00","1234.567891","12.60"]]</code> | <code>&#91;&#91;"140.30","28.060000","-15.00","1234.567891","12.60"]]</code> | <code>&#91;&#91;"140.3","28.06","-15","1234.567891","12.6"]]</code> |
| 4 <code>SELECT importe &#42; 2 AS doble, importe / 3 AS tercio, importe + tasaconv AS suma, importe &#42; tasaconv AS producto…</code> | types | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"float","float","float","float"]</code> |
| 4 <code>SELECT importe &#42; 2 AS doble, importe / 3 AS tercio, importe + tasaconv AS suma, importe &#42; tasaconv AS producto…</code> | rows | <code>&#91;&#91;"107.94","17.990000","54.970000","53.97000000"],&#91;"2.46","0.410000","1235.797891","1518.51850593"],&#91;"-30.00","-5.000000","-7.500000","-112.50000000"]…</code> | <code>&#91;&#91;"107.94","17.990000","54.970000","53.97000000"],&#91;"2.46","0.410000","1235.797891","1518.51850593"],&#91;"-30.00","-5.000000","-7.500000","-112.50000000"]…</code> | <code>&#91;&#91;"107.94","17.99","54.97","53.97"],&#91;"2.46","0.41","1235.797891","1518.51850593"],&#91;"-30","-5","-7.5","-112.5"],&#91;"0.2","0.0333333333333333","0.2","0.01…</code> |
| 5 <code>SELECT ROUND(importe &#42; tasaconv, 2) AS convertido, ROUND(importe / 3, 2) AS tercio, ROUND(importe) AS entero, …</code> | types | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"float","float","int","int"]</code> |
| 5 <code>SELECT ROUND(importe &#42; tasaconv, 2) AS convertido, ROUND(importe / 3, 2) AS tercio, ROUND(importe) AS entero, …</code> | rows | <code>&#91;&#91;"53.97","17.99","54","54.0"],&#91;"1518.52","0.41","1","1.2"],&#91;"-112.50","-5.00","-15","-15.0"],&#91;"0.01","0.03","0","0.1"],&#91;"100.00","33.33","100","100.0…</code> | <code>&#91;&#91;"53.97","17.99","54","54.0"],&#91;"1518.52","0.41","1","1.2"],&#91;"-112.50","-5.00","-15","-15.0"],&#91;"0.01","0.03","0","0.1"],&#91;"100.00","33.33","100","100.0…</code> | <code>&#91;&#91;"53.97","17.99","54","54"],&#91;"1518.52","0.41","1","1.2"],&#91;"-112.5","-5","-15","-15"],&#91;"0.01","0.03","0","0.1"],&#91;"100","33.33","100","100"]]</code> |
| 6 <code>SELECT SUM(importe) - SUM(COALESCE(gastos, 0)) AS saldo, SUM(importe - COALESCE(gastos, 0)) AS neto FROM pagos…</code> | types | <code>&#91;"string","string"]</code> | <code>&#91;"string","string"]</code> | <code>&#91;"float","float"]</code> |
| 6 <code>SELECT SUM(importe) - SUM(COALESCE(gastos, 0)) AS saldo, SUM(importe - COALESCE(gastos, 0)) AS neto FROM pagos…</code> | rows | <code>&#91;&#91;"127.70","127.70"]]</code> | <code>&#91;&#91;"127.70","127.70"]]</code> | <code>&#91;&#91;"127.7","127.7"]]</code> |
| 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cadena, COALESCE(gastos, 0) AS gastos, IF(im…</code> | types | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","string","string"]</code> | <code>&#91;"string","string","float","float"]</code> |
| 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cadena, COALESCE(gastos, 0) AS gastos, IF(im…</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.00 …</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0.00"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.…</code> | <code>&#91;&#91;"53.97 EUR","53.97","0","53.97"],&#91;"1.23 EUR","1.23","0","1.23"],&#91;"-15.0 EUR","-15.0","2.5","0"],&#91;"0.1 EUR","0.1","0.1","0.1"],&#91;"100.0 EUR","100.0","…</code> |
| 8 <code>SELECT importe FROM pagos WHERE importe = 53.97 OR importe = '0.1' ORDER BY id ASC;</code> | types | <code>&#91;"string"]</code> | <code>&#91;"string"]</code> | <code>&#91;"float"]</code> |
| 8 <code>SELECT importe FROM pagos WHERE importe = 53.97 OR importe = '0.1' ORDER BY id ASC;</code> | rows | <code>&#91;&#91;"53.97"],&#91;"0.10"]]</code> | <code>&#91;&#91;"53.97"],&#91;"0.10"]]</code> | <code>&#91;&#91;"53.97"],&#91;"0.1"]]</code> |
| 9 <code>SELECT ROUND(2.5) AS a, ROUND(-2.5) AS b, ROUND(1.005, 2) AS c, ROUND(2.675, 2) AS d, ROUND(1.45, 1) AS e, TRU…</code> | types | <code>&#91;"string","string","string","string","string","string","string","string","string"]</code> | <code>&#91;"string","string","string","string","string","string","string","string","string"]</code> | <code>&#91;"int","int","float","float","float","float","float","float","float"]</code> |
| 9 <code>SELECT ROUND(2.5) AS a, ROUND(-2.5) AS b, ROUND(1.005, 2) AS c, ROUND(2.675, 2) AS d, ROUND(1.45, 1) AS e, TRU…</code> | rows | <code>&#91;&#91;"3","-3","1.01","2.68","1.5","1.99","0.3","2.5000","3.30"]]</code> | <code>&#91;&#91;"3","-3","1.01","2.68","1.5","1.99","0.3","2.5000","3.30"]]</code> | <code>&#91;&#91;"3","-3","1.01","2.68","1.5","1.99","0.3","2.5","3.3"]]</code> |
| 11 <code>SELECT importe, tasaconv FROM pagos WHERE id &gt; 5 ORDER BY id ASC;</code> | types | <code>&#91;"string","string"]</code> | <code>&#91;"string","string"]</code> | <code>&#91;"float","float"]</code> |
| 11 <code>SELECT importe, tasaconv FROM pagos WHERE id &gt; 5 ORDER BY id ASC;</code> | rows | <code>&#91;&#91;"1.01","1.000001"],&#91;"2.68","3.000000"],&#91;"3.10","4.500000"]]</code> | <code>&#91;&#91;"1.01","1.000001"],&#91;"2.68","3.000000"],&#91;"3.10","4.500000"]]</code> | <code>&#91;&#91;"1.01","1.000001"],&#91;"2.68","3"],&#91;"3.1","4.5"]]</code> |
| 12 <code>INSERT INTO pagos (importe) VALUES (12345678901.23);</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 9 |
| 13 <code>UPDATE pagos SET gastos = 99999999999 WHERE id = 1;</code> | answer | error 1264 (22003) | error 1264 (22003) | 1 affected, id 0 |
| 14 <code>SELECT COUNT(&#42;) AS total, SUM(importe) AS importe FROM pagos;</code> | types | <code>&#91;"int","string"]</code> | <code>&#91;"int","string"]</code> | <code>&#91;"int","float"]</code> |
| 14 <code>SELECT COUNT(&#42;) AS total, SUM(importe) AS importe FROM pagos;</code> | rows | <code>&#91;&#91;"8","147.09"]]</code> | <code>&#91;&#91;"8","147.09"]]</code> | <code>&#91;&#91;"9","12345679048.32"]]</code> |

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
| 2 <code>INSERT INTO amounts VALUES (2, 0.1 + 0.2)</code> | answer | 1 affected, id 0 | 1 affected, id 0 | error 1406 (22001) |
| 3 <code>INSERT INTO amounts VALUES (3, 100 / 4)</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 6 <code>SELECT &#42; FROM amounts ORDER BY id</code> | rows | <code>&#91;&#91;"1","1000"],&#91;"2","0.3"],&#91;"4","1.5"],&#91;"5","12345"]]</code> | <code>&#91;&#91;"1","1000"],&#91;"2","0.3"],&#91;"4","1.5"],&#91;"5","12345"]]</code> | <code>&#91;&#91;"3","25.0"],&#91;"4","1.5"],&#91;"5","12345"]]</code> |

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

### moodle: the full-text search of the simple search engine

Moodle 5.3, search/engine/simpledb/classes/engine.php, execute_query() for MySQL: MATCH (…) AGAINST (? IN BOOLEAN MODE).

Reasons: [fulltext-boolean](#fulltext-boolean).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 9 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | rows | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d8"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d8"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |
| 10 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | rows | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d8"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d8"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |
| 11 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | rows | <code>&#91;&#91;"d1"],&#91;"d3"],&#91;"d7"]]</code> | <code>&#91;&#91;"d1"],&#91;"d3"],&#91;"d7"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d4"],&#91;"d7"],&#91;"d8"],&#91;"d9"]]</code> |
| 13 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | rows | <code>&#91;&#91;"d1"],&#91;"d4"]]</code> | <code>&#91;&#91;"d1"],&#91;"d4"]]</code> | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d4"],&#91;"d7"],&#91;"d8"]]</code> |
| 14 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | answer | error 1064 (42000) | error 1064 (42000) | <code>&#91;]</code> |
| 15 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | answer | error 1064 (42000) | error 1064 (42000) | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |
| 16 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | answer | error 1064 (42000) | error 1064 (42000) | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |
| 17 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | answer | error 1064 (42000) | error 1064 (42000) | <code>&#91;&#91;"d1"],&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |
| 18 <code>SELECT docid FROM mdl&#95;search&#95;simpledb&#95;index WHERE MATCH (title, content, description1, description2) AGAINST (…</code> | answer | error 1064 (42000) | error 1064 (42000) | <code>&#91;&#91;"d2"],&#91;"d3"],&#91;"d7"],&#91;"d8"]]</code> |

### omeka: Mapping finds the features around a place

Omeka S 4.3.0 with Mapping 2.4.2, Module::install() and MappingFeatureAdapter::buildGeographicLocationQuery(), which gives the radius in degrees.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 8 <code>SELECT m0&#95;.id AS id&#95;0, m0&#95;.&#96;label&#96; AS label&#95;1 FROM mapping&#95;feature m0&#95; WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFr…</code> | answer | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"]]</code> | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"]]</code> | error 1305 (42000) |
| 9 <code>SELECT m0&#95;.id AS id&#95;0, m0&#95;.&#96;label&#96; AS label&#95;1 FROM mapping&#95;feature m0&#95; WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFr…</code> | answer | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"]]</code> | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"]]</code> | error 1305 (42000) |
| 10 <code>SELECT m0&#95;.id AS id&#95;0, m0&#95;.&#96;label&#96; AS label&#95;1 FROM mapping&#95;feature m0&#95; WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFr…</code> | answer | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"],&#91;"7","Orly"]]</code> | <code>&#91;&#91;"1","Notre-Dame"],&#91;"2","Louvre"],&#91;"5","Rue de Rivoli"],&#91;"6","Le Marais"],&#91;"7","Orly"]]</code> | error 1305 (42000) |
| 11 <code>SELECT m0&#95;.id AS id&#95;0, m0&#95;.&#96;label&#96; AS label&#95;1 FROM mapping&#95;feature m0&#95; WHERE ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFr…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |

### omeka: Mapping does not copy the coordinates of a place twice

Omeka S 4.3.0 with Mapping 2.4.2, Module::copyCoordinates(), which looks for a point in 0.00001 degrees.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 8 <code>SELECT m0&#95;.id AS id&#95;0 FROM mapping&#95;feature m0&#95; WHERE m0&#95;.item&#95;id = ? AND ST&#95;GeometryType(m0&#95;.geography) = 'POI…</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | error 1305 (42000) |
| 9 <code>SELECT m0&#95;.id AS id&#95;0 FROM mapping&#95;feature m0&#95; WHERE m0&#95;.item&#95;id = ? AND ST&#95;GeometryType(m0&#95;.geography) = 'POI…</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | error 1305 (42000) |
| 10 <code>SELECT m0&#95;.id AS id&#95;0 FROM mapping&#95;feature m0&#95; WHERE m0&#95;.item&#95;id = ? AND ST&#95;GeometryType(m0&#95;.geography) = 'POI…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |
| 11 <code>SELECT m0&#95;.id AS id&#95;0 FROM mapping&#95;feature m0&#95; WHERE m0&#95;.item&#95;id = ? AND ST&#95;GeometryType(m0&#95;.geography) = 'POI…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |
| 12 <code>SELECT m0&#95;.id AS id&#95;0 FROM mapping&#95;feature m0&#95; WHERE m0&#95;.item&#95;id = ? AND ST&#95;GeometryType(m0&#95;.geography) = 'POI…</code> | answer | <code>&#91;]</code> | <code>&#91;]</code> | error 1305 (42000) |

### omeka: the buffer of a point is not the same polygon in MySQL and in MariaDB

Omeka S 4.3.0 with Mapping 2.4.2: a feature next to the edge of the radius. MySQL draws the circle with 32 points and MariaDB with more.

Reasons: [spatial-functions](#spatial-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT ST&#95;GeometryType(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1)) AS kind, ST&#95;NumPoints(ST&#95;ExteriorRing(ST&#95;B…</code> | answer | <code>&#91;&#91;"POLYGON","33"]]</code> | <code>&#91;&#91;"POLYGON","127"]]</code> | error 1305 (42000) |
| 1 <code>SELECT ST&#95;Intersects(ST&#95;Buffer(ST&#95;GeomFromText('POINT(0 0)'), 1), ST&#95;GeomFromText('POINT(0.9912 0.0976)')) AS …</code> | answer | <code>&#91;&#91;"0","1","0"]]</code> | <code>&#91;&#91;"1","1","0"]]</code> | error 1305 (42000) |
| 2 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), 0)) AS no&#95;radius, ST&#95;SRID(ST&#95;Buffer(ST&#95;GeomFromText(…</code> | answer | <code>&#91;&#91;"POINT(1 2)","4326"]]</code> | <code>&#91;&#91;"POINT(1 2)","0"]]</code> | error 1305 (42000) |
| 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1)) AS negative</code> | error | <code>1210</code> | <code>—</code> | <code>1305</code> (as MariaDB 11.8) |
| 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1)) AS negative</code> | state | <code>"HY000"</code> | <code>—</code> | <code>"42000"</code> (as MariaDB 11.8) |
| 3 <code>SELECT ST&#95;AsText(ST&#95;Buffer(ST&#95;GeomFromText('POINT(1 2)'), -1)) AS negative</code> | answer | error 1210 (HY000) | <code>&#91;&#91;"GEOMETRYCOLLECTION EMPTY"]]</code> | error 1305 (42000) (as MySQL 8.4) |
| 4 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('POINT(1 1)', 4326)) AS two&#95;reference&#95;syst…</code> | error | <code>3033</code> | <code>—</code> | <code>1305</code> (as MariaDB 11.8) |
| 4 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('POINT(1 1)', 4326)) AS two&#95;reference&#95;syst…</code> | state | <code>"HY000"</code> | <code>—</code> | <code>"42000"</code> (as MariaDB 11.8) |
| 4 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), ST&#95;GeomFromText('POINT(1 1)', 4326)) AS two&#95;reference&#95;syst…</code> | answer | error 3033 (HY000) | <code>&#91;&#91;"1"]]</code> | error 1305 (42000) (as MySQL 8.4) |
| 5 <code>SELECT ST&#95;Intersects(ST&#95;GeomFromText('POINT(1 1)'), NULL) AS nothing</code> | answer | <code>&#91;&#91;null]]</code> | <code>&#91;&#91;null]]</code> | error 1305 (42000) |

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

### omeka: the full-text search and its order

Omeka S 4.3.0, FulltextSearch::save() and Module::searchFulltext(), which sorts by MATCH … AGAINST.

Reasons: [fulltext-relevance](#fulltext-relevance), [upsert-affected-rows](#upsert-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 6 <code>INSERT INTO &#96;fulltext&#95;search&#96; (&#96;id&#96;, &#96;resource&#96;, &#96;owner&#95;id&#96;, &#96;is&#95;public&#96;, &#96;title&#96;, &#96;text&#96;) VALUES (?, ?, ?, ?,…</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 7 <code>INSERT INTO &#96;fulltext&#95;search&#96; (&#96;id&#96;, &#96;resource&#96;, &#96;owner&#95;id&#96;, &#96;is&#95;public&#96;, &#96;title&#96;, &#96;text&#96;) VALUES (?, ?, ?, ?,…</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 11 <code>SELECT f0&#95;.id AS id&#95;0 FROM fulltext&#95;search f0&#95; WHERE f0&#95;.resource = ? AND MATCH(f0&#95;.title, f0&#95;.text) AGAINST (…</code> | rows | <code>&#91;&#91;"5"],&#91;"2"],&#91;"1"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"5"],&#91;"2"],&#91;"1"],&#91;"3"],&#91;"4"]]</code> | <code>&#91;&#91;"5"],&#91;"1"],&#91;"2"],&#91;"3"],&#91;"4"]]</code> |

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

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [upsert-affected-rows](#upsert-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO tags (name, code) VALUES ('jose', 'b')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 2 |
| 3 <code>INSERT INTO tags (name, code) VALUES ('JOSÉ', 'c')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 4 <code>INSERT INTO tags (name, code) VALUES ('José ', 'd')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 4 |
| 8 <code>INSERT INTO tags (name, code) VALUES ('jose', 'g') ON DUPLICATE KEY UPDATE code = 'h'</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 8 <code>INSERT INTO tags (name, code) VALUES ('jose', 'g') ON DUPLICATE KEY UPDATE code = 'h'</code> | id | <code>1</code> | <code>1</code> | <code>2</code> |
| 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 9 <code>REPLACE INTO tags (name, code) VALUES ('JOSEFA', 'i')</code> | id | <code>10</code> | <code>10</code> | <code>9</code> |
| 11 <code>SELECT id, name, code FROM tags ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","h"],&#91;"7","Pepe","f"],&#91;"10","JOSEFA","i"]]</code> | <code>&#91;&#91;"1","José","a"],&#91;"2","jose","h"],&#91;"3","JOSÉ","c"],&#91;"4","José ","d"],&#91;"7","Pepe","f"],&#91;"9","JOSEFA","i"]]</code> |

### shared: two literals are equal under the collation of the connection

Shared: a comparison without a column, which MySQL 8.4 makes with utf8mb4_0900_ai_ci and MariaDB 11.8 with utf8mb4_uca1400_ai_ci.

Reasons: [unicode-equality](#unicode-equality), [trailing-spaces](#trailing-spaces), [text-functions](#text-functions).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 0 <code>SELECT 'José' = 'jose' AS accent, 'a' = 'A' AS letter&#95;case, 'ß' = 'ss' AS sharp&#95;s, 'œ' = 'oe' AS ligature, 'ı'…</code> | rows | <code>&#91;&#91;"1","1","0","0","1","1"]]</code> | <code>&#91;&#91;"1","1","1","1","0","1"]]</code> | <code>&#91;&#91;"0","1","0","0","0","0"]]</code> |
| 1 <code>SELECT 'José' = 'jose' COLLATE utf8mb4&#95;unicode&#95;ci AS accent, 'ß' = 'ss' COLLATE utf8mb4&#95;unicode&#95;ci AS sharp&#95;s,…</code> | rows | <code>&#91;&#91;"1","1","1","0","1","0"]]</code> | <code>&#91;&#91;"1","1","1","0","1","0"]]</code> | <code>&#91;&#91;"1","0","0","0","0","0"]]</code> |
| 2 <code>SELECT 'José' LIKE 'jose' AS accent, 'Straße' LIKE 'strasse' AS sharp&#95;s, STRCMP('José', 'jose') AS compared, F…</code> | rows | <code>&#91;&#91;"1","0","0","2"]]</code> | <code>&#91;&#91;"1","0","0","2"]]</code> | direct: <code>&#91;&#91;"0","0","1","0"]]</code><br>translated: <code>&#91;&#91;"1","0","1","0"]]</code> |

### shared: what a write tells its caller

Shared: mysqli::$affected_rows and $insert_id, PDOStatement::rowCount() and LAST_INSERT_ID() after each kind of write.

Reasons: [affected-rows](#affected-rows), [insert-id](#insert-id), [row-count](#row-count).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>UPDATE counters SET v = 1 WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 7 <code>UPDATE counters SET v = 2 WHERE k IN ('a', 'b')</code> | affected | <code>1</code> | <code>1</code> | <code>2</code> |
| 8 <code>SELECT ROW&#95;COUNT() AS changed</code> | answer | <code>&#91;&#91;"1"]]</code> | <code>&#91;&#91;"1"]]</code> | error 1305 (42000) |
| 14 <code>INSERT INTO counters (id, k, v) VALUES (NULL, 'i', 1), (200, 'j', 1), (NULL, 'l', 1)</code> | id | <code>101</code> | <code>101</code> | <code>199</code> |
| 15 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"101"]]</code> | <code>&#91;&#91;"101"]]</code> | <code>&#91;&#91;"199"]]</code> |
| 17 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"101"]]</code> | <code>&#91;&#91;"101"]]</code> | <code>&#91;&#91;"199"]]</code> |
| 18 <code>INSERT INTO counters (k, v) SELECT CONCAT(k, k), v FROM counters WHERE k IN ('a', 'b')</code> | id | <code>203</code> | <code>203</code> | <code>202</code> |
| 19 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"203"]]</code> | <code>&#91;&#91;"203"]]</code> | <code>&#91;&#91;"202"]]</code> |
| 20 <code>SELECT id, k, v FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"203","aa","2"],&#91;"204","bb","2"]]</code> | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"203","aa","2"],&#91;"204","bb","2"]]</code> | <code>&#91;&#91;"1","a","2"],&#91;"2","b","2"],&#91;"3","c","1"],&#91;"100","h","1"],&#91;"101","i","1"],&#91;"200","j","1"],&#91;"201","l","1"],&#91;"202","aa","2"],&#91;"203","bb","2"]]</code> |

### shared: an upsert tells whether it inserted, changed or left the row

Shared: INSERT … ON DUPLICATE KEY UPDATE, REPLACE and INSERT IGNORE, as the caches and the settings of the three applications write.

Reasons: [upsert-affected-rows](#upsert-affected-rows), [insert-id](#insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO counters (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 4 <code>INSERT INTO counters (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |
| 4 <code>INSERT INTO counters (k, v) VALUES ('a', 5) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | id | <code>0</code> | <code>0</code> | <code>1</code> |
| 7 <code>INSERT INTO counters (k, v) VALUES ('a', 6), ('y', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | affected | <code>3</code> | <code>3</code> | <code>2</code> |
| 7 <code>INSERT INTO counters (k, v) VALUES ('a', 6), ('y', 9) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | id | <code>6</code> | <code>6</code> | <code>7</code> |
| 8 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"6"]]</code> | <code>&#91;&#91;"7"]]</code> |
| 9 <code>INSERT INTO counters (k, v) VALUES ('a', 7) ON DUPLICATE KEY UPDATE v = VALUES(v), id = LAST&#95;INSERT&#95;ID(id)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 11 <code>INSERT INTO counters (k, v) VALUES ('b', 1) ON DUPLICATE KEY UPDATE v = v + 1</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 12 <code>REPLACE INTO counters (k, v) VALUES ('a', 8)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 15 <code>REPLACE INTO counters (id, k, v) VALUES (2, 'b', 1)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 18 <code>INSERT IGNORE INTO counters (k, v) VALUES ('b', 3), ('w', 3)</code> | id | <code>13</code> | <code>13</code> | <code>14</code> |
| 19 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"13"]]</code> | <code>&#91;&#91;"13"]]</code> | <code>&#91;&#91;"14"]]</code> |
| 20 <code>SELECT id, k, v FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"6","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"13","w","3"]]</code> | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"6","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"13","w","3"]]</code> | <code>&#91;&#91;"2","b","1"],&#91;"5","z","9"],&#91;"7","y","9"],&#91;"10","a","8"],&#91;"11","new","8"],&#91;"14","w","3"]]</code> |

### shared: an id that a transaction took is not given again

Shared: a request that fails after an INSERT, and the next one.

Reasons: [insert-id](#insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>INSERT INTO counters (k) VALUES ('c')</code> | id | <code>3</code> | <code>3</code> | <code>2</code> |
| 6 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"3"]]</code> | <code>&#91;&#91;"2"]]</code> |
| 8 <code>INSERT INTO counters (k) VALUES ('d')</code> | id | <code>5</code> | <code>5</code> | <code>3</code> |
| 9 <code>SELECT id, k FROM counters ORDER BY id</code> | rows | <code>&#91;&#91;"1","a"],&#91;"3","c"],&#91;"5","d"]]</code> | <code>&#91;&#91;"1","a"],&#91;"3","c"],&#91;"5","d"]]</code> | <code>&#91;&#91;"1","a"],&#91;"2","c"],&#91;"3","d"]]</code> |

### shared: a write to a temporary table

Shared: Moodle and the reports of FacturaScripts plugins fill temporary tables.

Reasons: [upsert-affected-rows](#upsert-affected-rows), [affected-rows](#affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>INSERT INTO scratch (k, v) VALUES ('a', 3) ON DUPLICATE KEY UPDATE v = VALUES(v)</code> | affected | <code>2</code> | <code>2</code> | <code>1</code> |
| 4 <code>UPDATE scratch SET v = 3 WHERE k = 'a'</code> | affected | <code>0</code> | <code>0</code> | <code>1</code> |

### shared: the database is the same after it is opened again

Shared: a Playground keeps the SQLite file of a site in the browser, and reads it again at the next visit.

Reasons: [unicode-equality](#unicode-equality), [decimal-display](#decimal-display), [result-types](#result-types), [insert-id](#insert-id).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>SELECT id, name, code, amount, raw, ST&#95;AsText(shape) AS shape FROM kept ORDER BY id</code> | types | <code>&#91;"int","string","string","string","string","string"]</code> | <code>&#91;"int","string","string","string","string","string"]</code> | <code>&#91;"int","string","string","float","string","string"]</code> |
| 5 <code>SELECT id, name, code, amount, raw, ST&#95;AsText(shape) AS shape FROM kept ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","a","12.50","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.10",null,null]]</code> | <code>&#91;&#91;"1","José","a","12.50","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.10",null,null]]</code> | <code>&#91;&#91;"1","José","a","12.5","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.1",null,null]]</code> |
| 7 <code>INSERT INTO kept (name) VALUES ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 9 <code>INSERT INTO kept (name, code) VALUES ('Zoë', 'a')</code> | id | <code>5</code> | <code>5</code> | <code>4</code> |
| 10 <code>SELECT LAST&#95;INSERT&#95;ID() AS id</code> | rows | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"5"]]</code> | <code>&#91;&#91;"4"]]</code> |
| 11 <code>SELECT id FROM kept WHERE name = 'pena' OR code = 'a' ORDER BY id</code> | rows | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"5"]]</code> | <code>&#91;&#91;"1"],&#91;"2"],&#91;"4"]]</code> |
| 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id</code> | types | <code>&#91;"int","string","string"]</code> | <code>&#91;"int","string","string"]</code> | <code>&#91;"int","string","float"]</code> |
| 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.5"],&#91;"2","Pena","0.1"],&#91;"3","jose","0"],&#91;"4","Zoë","0"]]</code> |

### shared: the names and the types of the columns of a result

Shared: the keys of the rows that mysqli and PDO give, which the applications read by name.

Reasons: [result-types](#result-types), [decimal-display](#decimal-display).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SELECT id, title, score, price, seen, made FROM notes ORDER BY id</code> | types | <code>&#91;"int","string","float","string","int","string"]</code> | <code>&#91;"int","string","float","string","int","string"]</code> | <code>&#91;"int","string","float","float","int","string"]</code> |
| 2 <code>SELECT id, title, score, price, seen, made FROM notes ORDER BY id</code> | rows | <code>&#91;&#91;"1","a","1.5","2.50","1","2024-01-05 10:00:00"],&#91;"2","b","2","3.00","0","2024-02-29 23:59:59"]]</code> | <code>&#91;&#91;"1","a","1.5","2.50","1","2024-01-05 10:00:00"],&#91;"2","b","2","3.00","0","2024-02-29 23:59:59"]]</code> | <code>&#91;&#91;"1","a","1.5","2.5","1","2024-01-05 10:00:00"],&#91;"2","b","2","3","0","2024-02-29 23:59:59"]]</code> |
| 3 <code>SELECT COUNT(&#42;), MAX(id), SUM(id), AVG(id), SUM(score), SUM(price), 'x', 1 + 1, id &#42; 2, n.title, n.title AS t,…</code> | types | <code>&#91;"int","int","string","string","float","string","string","int","int","string","string","string","null","int","int"]</code> | <code>&#91;"int","int","string","string","float","string","string","int","int","string","string","string","null","int","int"]</code> | <code>&#91;"int","int","int","float","float","float","string","int","int","string","string","string","null","int","int"]</code> |
| 3 <code>SELECT COUNT(&#42;), MAX(id), SUM(id), AVG(id), SUM(score), SUM(price), 'x', 1 + 1, id &#42; 2, n.title, n.title AS t,…</code> | rows | <code>&#91;&#91;"1","1","1","1.0000","1.5","2.50","x","2","2","a","a","A",null,"1","1"],&#91;"1","2","2","2.0000","2","3.00","x","2","4","b","b","B",null,"0","1"]]</code> | <code>&#91;&#91;"1","1","1","1.0000","1.5","2.50","x","2","2","a","a","A",null,"1","1"],&#91;"1","2","2","2.0000","2","3.00","x","2","4","b","b","B",null,"0","1"]]</code> | <code>&#91;&#91;"1","1","1","1","1.5","2.5","x","2","2","a","a","A",null,"1","1"],&#91;"1","2","2","2","2","3","x","2","4","b","b","B",null,"0","1"]]</code> |
| 4 <code>SELECT COUNT(&#42;) AS total, MIN(made) AS first, DATE(made) AS day, YEAR(made) AS year, CONCAT(title, id) AS code…</code> | types | <code>&#91;"int","string","string","string","string","string","string","int"]</code> | <code>&#91;"int","string","string","int","string","string","string","int"]</code> | <code>&#91;"int","string","string","int","string","string","float","int"]</code> |
| 4 <code>SELECT COUNT(&#42;) AS total, MIN(made) AS first, DATE(made) AS day, YEAR(made) AS year, CONCAT(title, id) AS code…</code> | rows | <code>&#91;&#91;"1","2024-01-05 10:00:00","2024-01-05","2024","a1","1","0.5000","0"],&#91;"1","2024-02-29 23:59:59","2024-02-29","2024","b2","2","1.0000","1"]]</code> | <code>&#91;&#91;"1","2024-01-05 10:00:00","2024-01-05","2024","a1","1","0.5000","0"],&#91;"1","2024-02-29 23:59:59","2024-02-29","2024","b2","2","1.0000","1"]]</code> | <code>&#91;&#91;"1","2024-01-05 10:00:00","2024-01-05","2024","a1","1","0.5","0"],&#91;"1","2024-02-29 23:59:59","2024-02-29","2024","b2","2","1","1"]]</code> |
| 6 <code>SELECT n.&#42;, m.id FROM notes n JOIN notes m ON m.id = n.id ORDER BY n.id</code> | types | <code>&#91;"int","string","float","string","int","string","int"]</code> | <code>&#91;"int","string","float","string","int","string","int"]</code> | <code>&#91;"int","string","float","float","int","string","int"]</code> |
| 6 <code>SELECT n.&#42;, m.id FROM notes n JOIN notes m ON m.id = n.id ORDER BY n.id</code> | rows | <code>&#91;&#91;"1","a","1.5","2.50","1","2024-01-05 10:00:00","1"],&#91;"2","b","2","3.00","0","2024-02-29 23:59:59","2"]]</code> | <code>&#91;&#91;"1","a","1.5","2.50","1","2024-01-05 10:00:00","1"],&#91;"2","b","2","3.00","0","2024-02-29 23:59:59","2"]]</code> | <code>&#91;&#91;"1","a","1.5","2.5","1","2024-01-05 10:00:00","1"],&#91;"2","b","2","3","0","2024-02-29 23:59:59","2"]]</code> |
