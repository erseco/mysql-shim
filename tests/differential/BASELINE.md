# How the engine differs from the servers in the scenarios of the Playgrounds

`php tests/differential/baseline.php --write` wrote this from `cases/`, `answers/` and the engine. Do not edit it:
`README.md` tells how it is made and what each part of an answer is.

The answers are those of MySQL 8.4 (8.4.13) and MariaDB 11.8 (11.8.10-MariaDB-ubu2404). Of 380 statements in 29 scenarios, the engine answers 170 in another way than at least one of the two, in 26 scenarios. It answers every other one as both do, with and without its direct path.

## By reason

| Reason | Scenarios | Told in `docs/known-differences.md` |
| --- | ---: | --- |
| <a id="unicode-equality"></a>`=`, `<>`, `IN`, `GROUP BY`, `DISTINCT`, `UNION` and unique keys take two texts for the same one only when they differ in the case of ASCII letters | 11 | Under "`LIKE` and `ORDER BY` ignore the case and the accents" |
| <a id="trailing-spaces"></a>Spaces at the end of a text count in a comparison and in a unique key | 4 | Under "Trailing spaces count" |
| <a id="column-limits"></a>The length of a text column and the range of a number are not enforced, on a write or when the column is made smaller | 5 | Under "`VARCHAR` lengths are not enforced, nor the range of a number" |
| <a id="spatial-functions"></a>The spatial functions that compare or build geometries, such as `ST_Buffer()` and `ST_Intersects()`, are errors | 3 | Under "These fail with an error" |
| <a id="fulltext-boolean"></a>A boolean full-text search ignores parentheses, `>`, `<` and `~`, and takes a query with a mistake | 1 | Under "`MATCH … AGAINST` finds the words that InnoDB finds" |
| <a id="fulltext-relevance"></a>`MATCH … AGAINST` as a value is not the relevance of InnoDB, so rows sorted by it may come in another order | 1 | Under "`MATCH … AGAINST` finds the words that InnoDB finds" |
| <a id="decimal-display"></a>A `DECIMAL` shows without the zeros of its scale, and what is computed from it with all its digits | 3 | Under "Numbers follow SQLite" |
| <a id="result-types"></a>A `DECIMAL`, and what the servers compute as one, such as `SUM()` and a division, is a number in PHP and not a text | 3 | No |
| <a id="affected-rows"></a>An `UPDATE` counts the rows it matched, also the ones it left as they were | 2 | Under "Affected rows count what the statement matched" |
| <a id="upsert-affected-rows"></a>`ON DUPLICATE KEY UPDATE` and `REPLACE` count 1 for a row that they change, and not 2, and 1 for a row that they leave as it was, and not 0 | 4 | Under "Affected rows count what the statement matched" |
| <a id="alter-affected-rows"></a>An `ALTER TABLE` that rewrites a table counts no rows | 2 | No |
| <a id="insert-id"></a>The id after an `INSERT` of several rows of which some are ignored, updated or bring their own, and after a `ROLLBACK`, is not always the one of the servers | 3 | Under "After an `INSERT` where only some of the rows have an id of their own" |
| <a id="row-count"></a>`ROW_COUNT()` is an error | 1 | Under "`GROUP BY … WITH ROLLUP` is refused" |
| <a id="text-functions"></a>`STRCMP()`, `FIELD()`, `MIN()` and `MAX()` of a text, and a `LIKE` between two literals on the direct path, compare byte by byte | 3 | No |
| <a id="servers-disagree"></a>MySQL and MariaDB do not give the same answer, and the engine gives the one of MySQL | 2 | No |
| <a id="warnings"></a>`SHOW WARNINGS` never has rows | 2 | No |

## Where MySQL and MariaDB do not agree

The engine can be like one of them at most. Each has its own file in `answers/`.

| Scenario | Statement | Part | MySQL 8.4 | MariaDB 11.8 |
| --- | --- | --- | --- | --- |
| facturascripts: the totals of an invoice | 10 <code>SELECT ROUND(pvptotal &#42; iva / 100, 2) AS cuota, ROUND(cantidad &#42; pvpun…</code> | rows | <code>&#91;&#91;"11.33","53.973"],&#91;"0.12","1.23457"],&#91;"-0.6","-15"],&#91;"0.02","0.1"],&#91;"0.04","0.2"]]</code> | <code>&#91;&#91;"11.33","53.97300"],&#91;"0.12","1.23457"],&#91;"-0.60","-15.00000"],&#91;"0.02","0.10000"],&#91;"0.04","0.20000"]]</code> |
| facturascripts: amounts in DECIMAL columns keep their scale | 7 <code>SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cade…</code> | rows | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.00 …</code> | <code>&#91;&#91;"53.97 EUR","53.97","0.00","53.97"],&#91;"1.23 EUR","1.23","0.00","1.23"],&#91;"-15.00 EUR","-15.00","2.50","0.00"],&#91;"0.10 EUR","0.10","0.10","0.10"],&#91;"100.…</code> |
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

Reasons: [column-limits](#column-limits), [warnings](#warnings).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,0,'AAAAAAAAAAAA…</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 3 |
| 4 <code>INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,0,'😀😀😀😀😀😀😀😀😀😀😀😀…</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 4 |
| 5 <code>INSERT INTO variantes (idproducto,referencia) VALUES (1,'REF-0002'), (1,'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB'), (1…</code> | answer | error 1406 (22001) | error 1406 (22001) | 3 affected, id 5 |
| 6 <code>UPDATE variantes SET referencia = CONCAT(referencia, '------------------------------') WHERE referencia = 'REF…</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 0 |
| 7 <code>INSERT INTO variantes (idproducto,referencia) SELECT 1, CONCAT(referencia, '++++++++++++++++++++++++++++++') F…</code> | answer | error 1406 (22001) | error 1406 (22001) | 0 affected, id 0 |
| 8 <code>INSERT INTO variantes (idproducto,referencia) VALUES (1,'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC ');</code> | id | <code>6</code> | <code>6</code> | <code>8</code> |
| 9 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Note","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Note","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 10 <code>INSERT IGNORE INTO variantes (idproducto,referencia) VALUES (1,'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDD');</code> | id | <code>7</code> | <code>7</code> | <code>9</code> |
| 11 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 12 <code>SELECT idvariante, referencia, CHAR&#95;LENGTH(referencia) AS chars, LENGTH(referencia) AS bytes FROM variantes OR…</code> | rows | <code>&#91;&#91;"1","REF-0001","8","8"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"6","CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC","30","30"],&#91;"7","DDDDDDDDDDDDDDDDDDDD…</code> | <code>&#91;&#91;"1","REF-0001","8","8"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"6","CCCCCCCCCCCCCCCCCCCCCCCCCCCCCC","30","30"],&#91;"7","DDDDDDDDDDDDDDDDDDDD…</code> | <code>&#91;&#91;"1","REF-0001------------------------------","38","38"],&#91;"2","ÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑÑ","30","60"],&#91;"3","AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA","31"…</code> |

### facturascripts: what does not fit is cut when the mode is not strict

FacturaScripts 2026.85, the same table on a server without STRICT_TRANS_TABLES, which hosting providers still have.

Reasons: [column-limits](#column-limits), [warnings](#warnings), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 2 <code>SHOW WARNINGS;</code> | rows | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;&#91;"Warning","1265","Data truncated for column 'referencia' at row 1"]]</code> | <code>&#91;]</code> |
| 4 <code>SELECT referencia, codbarras FROM variantes;</code> | rows | <code>&#91;&#91;"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAA","99999999999999999999"]]</code> | <code>&#91;&#91;"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAA","99999999999999999999"]]</code> | <code>&#91;&#91;"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA","9999999999999999999999999"]]</code> |
| 5 <code>ALTER TABLE variantes MODIFY &#96;referencia&#96; varchar(10) NOT NULL;</code> | affected | <code>1</code> | <code>1</code> | <code>0</code> |
| 6 <code>SELECT referencia FROM variantes;</code> | rows | <code>&#91;&#91;"AAAAAAAAAA"]]</code> | <code>&#91;&#91;"AAAAAAAAAA"]]</code> | <code>&#91;&#91;"AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA"]]</code> |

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

Reasons: [column-limits](#column-limits), [alter-affected-rows](#alter-affected-rows).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 3 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN intro LONGTEXT COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 4 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN secondname VARCHAR(20) COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 5 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN secondname VARCHAR(10) COLLATE utf8mb4&#95;unicode&#95;ci NOT NULL</code> | answer | error 1265 (01000) | error 1265 (01000) | 0 affected, id 0 |
| 6 <code>SELECT COLUMN&#95;NAME, CHARACTER&#95;MAXIMUM&#95;LENGTH FROM information&#95;schema.columns WHERE table&#95;schema = DATABASE() A…</code> | rows | <code>&#91;&#91;"secondname","20"]]</code> | <code>&#91;&#91;"secondname","20"]]</code> | <code>&#91;&#91;"secondname","10"]]</code> |
| 7 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN grade DECIMAL(10,2)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 8 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 9 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN userid MEDIUMINT(6)</code> | affected | <code>2</code> | <code>2</code> | <code>0</code> |
| 11 <code>ALTER TABLE mdl&#95;test&#95;table1 MODIFY COLUMN userid TINYINT(2) NOT NULL DEFAULT 0</code> | answer | error 1264 (22003) | error 1264 (22003) | 0 affected, id 0 |
| 12 <code>SELECT COLUMN&#95;NAME, DATA&#95;TYPE FROM information&#95;schema.columns WHERE table&#95;schema = DATABASE() AND table&#95;name =…</code> | rows | <code>&#91;&#91;"userid","mediumint"]]</code> | <code>&#91;&#91;"userid","mediumint"]]</code> | <code>&#91;&#91;"userid","tinyint"]]</code> |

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

Reasons: [unicode-equality](#unicode-equality), [decimal-display](#decimal-display), [result-types](#result-types), [column-limits](#column-limits).

| Statement | Part | MySQL 8.4 | MariaDB 11.8 | Engine |
| --- | --- | --- | --- | --- |
| 5 <code>SELECT id, name, code, amount, raw, ST&#95;AsText(shape) AS shape FROM kept ORDER BY id</code> | types | <code>&#91;"int","string","string","string","string","string"]</code> | <code>&#91;"int","string","string","string","string","string"]</code> | <code>&#91;"int","string","string","float","string","string"]</code> |
| 5 <code>SELECT id, name, code, amount, raw, ST&#95;AsText(shape) AS shape FROM kept ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","a","12.50","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.10",null,null]]</code> | <code>&#91;&#91;"1","José","a","12.50","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.10",null,null]]</code> | <code>&#91;&#91;"1","José","a","12.5","x'00ff10'","POINT(1 2)"],&#91;"2","Pena","A","0.1",null,null]]</code> |
| 7 <code>INSERT INTO kept (name) VALUES ('jose')</code> | answer | error 1062 (23000) | error 1062 (23000) | 1 affected, id 3 |
| 8 <code>INSERT INTO kept (name) VALUES ('Much too long a name')</code> | answer | error 1406 (22001) | error 1406 (22001) | 1 affected, id 4 |
| 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id</code> | types | <code>&#91;"int","string","string"]</code> | <code>&#91;"int","string","string"]</code> | <code>&#91;"int","string","float"]</code> |
| 14 <code>SELECT id, name, SUM(amount) AS total FROM kept GROUP BY id, name ORDER BY id</code> | rows | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.50"],&#91;"2","Pena","0.10"],&#91;"5","Zoë","0.00"]]</code> | <code>&#91;&#91;"1","José","12.5"],&#91;"2","Pena","0.1"],&#91;"3","jose","0"],&#91;"4","Much too long a name","0"],&#91;"5","Zoë","0"]]</code> |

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
