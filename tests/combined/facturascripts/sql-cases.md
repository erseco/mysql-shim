# Minimized SQL cases from the FacturaScripts Playground

Each case is a short list of statements in `sql-cases.json`. The same file was given to:

| run | what answers | how |
|---|---|---|
| B0 | MySQL SQLite Bridge at commit `0a37fdd` (the PHP files of npm 0.3.0, checksum `5079306f…2d88`) in the Playground: PHP-WASM 8.3.37, SQLite 3.51.0, Chromium | `node sql-cases.mjs <host> <base URL> <arm> <output json>` — FacturaScripts' own `mysqli` connection, through the fixture plugin `BridgeProbe` |
| MySQL | MySQL 8.4.13 (`mysql:8.4`), temporary container on loopback | `php sql-cases.php <host> <port> <user> <password> <database> > <output json>` — PHP CLI 8.6.1, real `mysqli` |
| MariaDB | MariaDB 11.8.10 (`mariadb:11.8`), temporary container on loopback | the same |

Application: FacturaScripts core 2026.85 (Playground commit `ed29eb17`). No statement has bound
values: FacturaScripts writes the values into the text of the statement, and so do the cases.
Results: `results/b0/sql-cases.json`, `results/sql-cases-mysql-8.4.json`,
`results/sql-cases-mariadb-11.8.json`. The tables at the end of this file are made from them by
`node sql-cases-table.mjs B0=… MySQL=… MariaDB=…`; a row is marked **≠** when the error number,
the rows or the counters differ (the wording of an error is not compared). The two servers gave
the same answer to every statement.

## Differences found

### 1. `CURRENT_DATE` and five more keywords without parentheses are taken for columns — breaks a plugin

- Found in: plugin **fsRepublicaDominicana 1.4** (rank 15 of the catalog order), every time it is
  deployed (install, and again at each start of the Playground). `Init.php` runs 17 statements
  of this form through `DataBase::exec()`; all 17 fail on B0, each one logged by FacturaScripts:

  ```sql
  INSERT INTO rd_impuestosadicionales (codigo, tipo_impuesto_short, tipo_impuesto_long, descripcion, tipo_tasa, tasa, base_calculo, tasa_advalorem, advalorem_sobre_especifico, nick, creationdate) VALUES ('006', 'ISC', 'Impuesto Selectivo al Consumo (Tasa Específica + AdValorem)', 'Cerveza', 'monto', 632.58, 'litros_alcohol_absoluto', 10, false, 'install', CURRENT_DATE);
  ```

  B0: error 1054 `no such column: CURRENT_DATE`. MySQL and MariaDB: 1 row.
- The model of that table also returns a 22-row `INSERT … VALUES (…,'install',CURRENT_DATE), …`
  from `install()`, which the core appends to the `CREATE TABLE` in one `DataBase::exec()`
  (`Core/Template/ModelClass.php:149`). Case `multi-statement-error` has that shape: B0 creates
  the table, inserts nothing and reports 1054 after the remaining results; the servers insert the rows.
- Observed result in the application: `SELECT COUNT(*) FROM rd_impuestosadicionales` is **0** on
  B0, before and after a reload (39 rows are written by the two code paths on a server that
  accepts the keyword; that number is read from the plugin's source, not measured). With
  `CURDATE()` in place of `CURRENT_DATE`, the same 17 statements insert 17 rows on B0.
- Which keywords (case `current-date-keyword`), each tried alone and next to `CURDATE()`, which
  makes the statement one that SQLite cannot run as it is:

  | keyword | alone | next to `CURDATE()` | in `INSERT … VALUES` | MySQL, MariaDB |
  |---|---|---|---|---|
  | `CURRENT_DATE` | works | **error 1054** | **error 1054** | work |
  | `CURRENT_TIME` | works | **error 1054** | not tried | work |
  | `CURRENT_USER` | **error 1054** | **error 1054** | not tried | work |
  | `UTC_DATE`, `UTC_TIME`, `UTC_TIMESTAMP` | **error 1054** | **error 1054** | not tried | work |
  | `CURRENT_TIMESTAMP`, `LOCALTIME`, `LOCALTIMESTAMP` | work | work | not tried | work |
  | `CURRENT_DATE()` (with parentheses) | not tried | not tried | **error 1064** `near "(": syntax error` | works |
  | `CURDATE()` | not tried | — | works | works |

### 2. `ROW_COUNT()` does not exist

- Found by the fixture of the core flows, not by the application (FacturaScripts 2026.85 does
  not call it). Case `row-count`: `SELECT ROW_COUNT()` after an `INSERT` of 2 rows and after an
  `UPDATE` of 1 row. B0: error 1305 `no such function: ROW_COUNT`. Servers: `2` and `1`.

### 3. Affected rows of `INSERT … ON DUPLICATE KEY UPDATE`

- Found in: core 2026.85, `CSVImport::importFileSQL($table, $file, true)`, the statement it
  writes for a table with a unique key. Case `upsert-affected-rows`, three rows each time:

  | the three rows | B0 | MySQL, MariaDB |
  |---|---|---|
  | all new | 3 | 3 |
  | all there, nothing changes | **3** | 0 |
  | all there, one changes | **3** | 2 |

  The rows that are stored, `LAST_INSERT_ID()` (1) and the next generated id (10) are the same
  on the three. No effect was seen in the application: the CSV import of the core flows stores
  the expected rows.

### 4. A `DECIMAL(10,2)` column is read back without its scale

- Same case, last `SELECT`: the values stored as `'1.5'` and `1` come back as `"1.5"` and `"1"`
  on B0 and as `"1.50"` and `"1.00"` on the servers. No wrong number was seen in the
  application: the invoice, tax and ledger figures of the core flows are the expected ones.

### 5. `ALTER TABLE … DROP COLUMN` of a column that does not exist succeeds

- Case `unknown-column-errors`, last statement. B0: no error. Servers: error 1091. Not seen in
  the application.

### 6. Text of the unknown-column error

- The number is the same (1054). The text is SQLite's on some paths (`no such column: missing`)
  and a PDO-style one on others (`SQLSTATE[42S22]: Column not found: 1054 Unknown column
  'missing' in 'field list'`, for an `INSERT`); the servers say `Unknown column 'missing' in
  'field list'`. With two unknown columns in a `WHERE`, B0 names the second and the servers the
  first. No effect of the text was seen in the runs.

## Differences of the connection, found with the application on a real server

FacturaScripts 2026.85 on PHP-FPM 8.4.29 with MySQL 8.4.13 (`native.sh`, `native.mjs`), set up
with the Playground's own installer, ran the same flows and plugin passes. The table of every
recorded value is `results/native-mysql.json` (`native-compare.mjs`); the four cases below are
`connection-cases.mjs`, with the answers in `results/b0/connection-cases.json` and
`results/connection-cases-mysql-8.4.json`. MariaDB was not asked: in none of them is there a
doubt about which side a MySQL application expects.

### 7. `mysqli::autocommit(false)` is ignored: a write without a commit is kept

FacturaScripts calls `$link->autocommit(false)` when it connects and commits its own work.

| | statement | B0 | MySQL 8.4.13 |
|---|---|---|---|
|  | `SELECT @@autocommit` after `autocommit(false)` | `NULL` | `0` |
|  | request 1: `INSERT INTO bridge_probe_uncommitted (id) VALUES (1)`, no commit | 1 row | 1 row |
| **≠** | request 2: `SELECT COUNT(*) FROM bridge_probe_uncommitted` | 1 | 0 |

Found because a fixture `UPDATE` of the harness, sent without a commit, was kept in the
Playground and lost on the server. No flow of the application depends on it: the core commits.
Code that forgets a commit works in the Playground and loses its write on MySQL.

### 8. A failed `query()` answers false; PHP's mysqli throws

PHP 8.1 and later report mysqli errors as exceptions unless the application turns that off.
FacturaScripts does not turn it off and catches the exception.

| | statement | B0 | MySQL 8.4.13 |
|---|---|---|---|
| **≠** | `SELECT 1 FROM bridge_probe_no_such_table` | false, errno 1146, `Table 'bridge_probe_no_such_table' doesn't exist` | throws `mysqli_sql_exception` 1146, `Table 'facturascripts.bridge_probe_no_such_table' doesn't exist` |

The application's own log shows the same error on both sides, so no flow differs. The text
differs too: MySQL names the schema.

### 9. A foreign key to a table that does not exist is accepted

| | statement | B0 | MySQL 8.4.13 |
|---|---|---|---|
| **≠** | `CREATE TABLE bridge_probe_child (… FOREIGN KEY (parent) REFERENCES bridge_probe_parent (id) …)` with no `bridge_probe_parent` | table created | error 1824 `Failed to open the referenced table 'bridge_probe_parent'`, no table |

This one changes what the application does, in favour of the Playground:

- POS 2.91 creates its tables in the order of its model names. Six of fourteen reference a
  table of the plugin that comes later (`pos_refund_drafts` → `pos_operations`, and so on).
  MySQL refuses the six, the core marks each table as checked and does not ask again until
  the next rebuild; on B0 the fourteen exist after the first pass.
- Proyectos 5.32 and Servicios 4.5 add foreign keys from tables of the core to their own
  tables. The Playground enables the plugins of a blueprint before the tables of the core
  exist. In that order MySQL refuses tables of the core (after the set-up with Proyectos 23
  were missing: `facturascli`, `asientos`, `partidas`…) and the invoice flow with Proyectos
  ends in "The model fields are not defined in the model Partida". With every core table created first, as on a server
  where the plugin is enabled later, both plugins pass every stage on MySQL as on B0.

A library that answered 1824 as MySQL does would break these three blueprints as they are
installed today. MySQL accepts the same statement with `foreign_key_checks = 0` (not run here).

### 10. System variables of the session are answered as `NULL`

| | statement | B0 | MySQL 8.4.13 |
|---|---|---|---|
| **≠** | `SELECT @@character_set_connection, @@collation_connection` | `NULL`, `NULL` | `utf8mb4`, `utf8mb4_0900_ai_ci` |
| **≠** | `SELECT @@time_zone` | `NULL` | `SYSTEM` |
|  | `SELECT @@sql_mode` | the same six modes | the same six modes |

No flow or plugin of this set reads them.

## Looked at and found equal

- **Errors of Verifactu 1.52 on install** (2 statements, logged again at each start): the
  plugin's own migrations name columns that a new table does not have. The servers answer 1054
  to the same shape (case `unknown-column-errors`), so they are not counted against the library:

  ```sql
  UPDATE empresas SET vf_certificate = SUBSTRING(vf_certificate, LOCATE('MyFiles', file_json)) WHERE vf_certificate LIKE '%MyFiles%'
  SELECT * FROM `verifactu_requerimientos` WHERE `start_codejercicio` IS NOT NULL AND `end_codejercicio` IS NOT NULL AND `start_date` IS NULL AND `end_date` IS NULL
  ```
- **Counters after `multi_query()`** (the core's `DataBase::exec()`), case `multi-query-counters`:
  affected rows 2 and insert id 1 on the three. An earlier note of ours said 0 and 0 for B0: it
  read them after the loop over the remaining results, and is withdrawn.
- **An error in a later statement of `multi_query()`**, case `multi-statement-error`: on the
  three, the first statement is kept, the error number is read after the loop, and the third
  statement does not run.

## Not explained

- fsRepublicaDominicana 1.4, sales invoice form: after the first `recalculate-line` request
  (answered 200 with JSON), a quantity typed in the next line is not kept and no further request
  is sent, so the invoice of the plugin run is not saved. No statement fails. It is the same
  after the 17 missing rows are inserted by hand, so it does not follow from difference 1. It
  was not tried on MySQL.

## The answers

### current-date-keyword

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_cd ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_cd (id INT AUTO_INCREMENT PRIMARY KEY, flag BOOLEAN, who VARCHAR(10), d DATE) ` | 0 row(s) | 0 row(s) | 0 row(s) |
| **≠** | ` SELECT CURRENT_DATE = CURDATE() ` | error 1054: no such column: CURRENT_DATE | [["1"]] | [["1"]] |
| **≠** | ` INSERT INTO bridge_case_cd (who, d) VALUES ('one', CURRENT_DATE) ` | error 1054: no such column: CURRENT_DATE | 1 row(s) | 1 row(s) |
| **≠** | ` INSERT INTO bridge_case_cd (flag, who, d) VALUES (false, 'flag', CURRENT_DATE) ` | error 1054: no such column: CURRENT_DATE | 1 row(s) | 1 row(s) |
| **≠** | ` INSERT INTO bridge_case_cd (flag, who, d) VALUES (false, 'semi', CURRENT_DATE); ` | error 1054: no such column: CURRENT_DATE | 1 row(s) | 1 row(s) |
| **≠** | ` INSERT INTO bridge_case_cd (who, d) VALUES ('two-a', CURRENT_DATE), ('two-b', CURRENT_DATE) ` | error 1054: no such column: CURRENT_DATE | 2 row(s) | 2 row(s) |
| **≠** | ` INSERT INTO bridge_case_cd (who, d) VALUES ('call', CURRENT_DATE()) ` | error 1064: near "(": syntax error | 1 row(s) | 1 row(s) |
|  | ` INSERT INTO bridge_case_cd (who, d) VALUES ('curdate', CURDATE()) ` | 1 row(s) | 1 row(s) | 1 row(s) |
| **≠** | ` SELECT who, d = CURDATE() FROM bridge_case_cd ORDER BY id ` | [["curdate","1"]] | [["one","1"],["flag","1"],["semi","1"],["two-a","1"],["two-b","1"],["call","1"],["curdate","1"]] | [["one","1"],["flag","1"],["semi","1"],["two-a","1"],["two-b","1"],["call","1"],["curdate","1"]] |
| **≠** | ` SELECT CURRENT_TIME IS NOT NULL, CURRENT_TIMESTAMP IS NOT NULL, CURRENT_USER IS NOT NULL ` | error 1054: no such column: CURRENT_TIME | [["1","1","1"]] | [["1","1","1"]] |
|  | ` SELECT CURRENT_DATE IS NOT NULL ` | [["1"]] | [["1"]] | [["1"]] |
|  | ` SELECT CURRENT_TIME IS NOT NULL ` | [["1"]] | [["1"]] | [["1"]] |
|  | ` SELECT CURRENT_TIMESTAMP IS NOT NULL ` | [["1"]] | [["1"]] | [["1"]] |
| **≠** | ` SELECT CURRENT_USER IS NOT NULL ` | error 1054: no such column: CURRENT_USER | [["1"]] | [["1"]] |
|  | ` SELECT LOCALTIME IS NOT NULL ` | [["1"]] | [["1"]] | [["1"]] |
|  | ` SELECT LOCALTIMESTAMP IS NOT NULL ` | [["1"]] | [["1"]] | [["1"]] |
| **≠** | ` SELECT UTC_DATE IS NOT NULL ` | error 1054: no such column: UTC_DATE | [["1"]] | [["1"]] |
| **≠** | ` SELECT UTC_TIME IS NOT NULL ` | error 1054: no such column: UTC_TIME | [["1"]] | [["1"]] |
| **≠** | ` SELECT UTC_TIMESTAMP IS NOT NULL ` | error 1054: no such column: UTC_TIMESTAMP | [["1"]] | [["1"]] |
| **≠** | ` SELECT CURRENT_DATE IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: CURRENT_DATE | [["1","1"]] | [["1","1"]] |
| **≠** | ` SELECT CURRENT_TIME IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: CURRENT_TIME | [["1","1"]] | [["1","1"]] |
|  | ` SELECT CURRENT_TIMESTAMP IS NOT NULL, CURDATE() IS NOT NULL ` | [["1","1"]] | [["1","1"]] | [["1","1"]] |
| **≠** | ` SELECT CURRENT_USER IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: CURRENT_USER | [["1","1"]] | [["1","1"]] |
|  | ` SELECT LOCALTIME IS NOT NULL, CURDATE() IS NOT NULL ` | [["1","1"]] | [["1","1"]] | [["1","1"]] |
|  | ` SELECT LOCALTIMESTAMP IS NOT NULL, CURDATE() IS NOT NULL ` | [["1","1"]] | [["1","1"]] | [["1","1"]] |
| **≠** | ` SELECT UTC_DATE IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: UTC_DATE | [["1","1"]] | [["1","1"]] |
| **≠** | ` SELECT UTC_TIME IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: UTC_TIME | [["1","1"]] | [["1","1"]] |
| **≠** | ` SELECT UTC_TIMESTAMP IS NOT NULL, CURDATE() IS NOT NULL ` | error 1054: no such column: UTC_TIMESTAMP | [["1","1"]] | [["1","1"]] |

### unknown-column-errors

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_uc ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_uc (id INT AUTO_INCREMENT PRIMARY KEY, who VARCHAR(40), start_date DATE) ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` SELECT missing FROM bridge_case_uc ` | error 1054: no such column: missing | error 1054: Unknown column 'missing' in 'field list' | error 1054: Unknown column 'missing' in 'SELECT' |
|  | ` UPDATE bridge_case_uc SET who = SUBSTRING(who, LOCATE('MyFiles', missing)) WHERE who LIKE '%MyFiles%' ` | error 1054: no such column: missing | error 1054: Unknown column 'missing' in 'field list' | error 1054: Unknown column 'missing' in 'SELECT' |
|  | `` SELECT * FROM `bridge_case_uc` WHERE `missing_a` IS NOT NULL AND `missing_b` IS NOT NULL AND `start_date` IS NULL `` | error 1054: no such column: missing_b | error 1054: Unknown column 'missing_a' in 'where clause' | error 1054: Unknown column 'missing_a' in 'WHERE' |
| **≠** | ` ALTER TABLE bridge_case_uc DROP COLUMN missing ` | 0 row(s) | error 1091: Can't DROP 'missing'; check that column/key exists | error 1091: Can't DROP COLUMN `missing`; check that it exists |

### row-count

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_rc ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_rc (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(10)) ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` INSERT INTO bridge_case_rc (v) VALUES ('a'), ('b') ` | 2 row(s) | 2 row(s) | 2 row(s) |
| **≠** | ` SELECT ROW_COUNT() ` | error 1305: no such function: ROW_COUNT | [["2"]] | [["2"]] |
|  | ` UPDATE bridge_case_rc SET v = 'c' WHERE id = 1 ` | 1 row(s) | 1 row(s) | 1 row(s) |
| **≠** | ` SELECT ROW_COUNT() ` | error 1305: no such function: ROW_COUNT | [["1"]] | [["1"]] |

### upsert-affected-rows

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_up ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_up (id INT AUTO_INCREMENT PRIMARY KEY, ref VARCHAR(20) NOT NULL UNIQUE, price DECIMAL(10,2), name VARCHAR(30)) ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | `` INSERT INTO bridge_case_up (`name`,`price`,`ref`) VALUES ('x','1.5','A'),('y','2.75','B'),('z','0.25','C') ON DUPLICATE KEY UPDATE name = VALUES(name), price = VALUES(price), ref = VALUES(ref) `` | 3 row(s) | 3 row(s) | 3 row(s) |
|  | ` SELECT LAST_INSERT_ID() ` | [["1"]] | [["1"]] | [["1"]] |
| **≠** | `` INSERT INTO bridge_case_up (`name`,`price`,`ref`) VALUES ('x','1.5','A'),('y','2.75','B'),('z','0.25','C') ON DUPLICATE KEY UPDATE name = VALUES(name), price = VALUES(price), ref = VALUES(ref) `` | 3 row(s) | 0 row(s) | 0 row(s) |
|  | ` SELECT LAST_INSERT_ID() ` | [["1"]] | [["1"]] | [["1"]] |
| **≠** | `` INSERT INTO bridge_case_up (`name`,`price`,`ref`) VALUES ('x','1.5','A'),('y','9.99','B'),('z','0.25','C') ON DUPLICATE KEY UPDATE name = VALUES(name), price = VALUES(price), ref = VALUES(ref) `` | 3 row(s) | 2 row(s) | 2 row(s) |
|  | ` SELECT LAST_INSERT_ID() ` | [["1"]] | [["1"]] | [["1"]] |
|  | ` INSERT INTO bridge_case_up (name, price, ref) VALUES ('n', 1, 'D') ` | 1 row(s) | 1 row(s) | 1 row(s) |
| **≠** | ` SELECT id, ref, price FROM bridge_case_up ORDER BY id ` | [["1","A","1.5"],["2","B","9.99"],["3","C","0.25"],["10","D","1"]] | [["1","A","1.50"],["2","B","9.99"],["3","C","0.25"],["10","D","1.00"]] | [["1","A","1.50"],["2","B","9.99"],["3","C","0.25"],["10","D","1.00"]] |

### multi-query-counters

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_mq ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_mq (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(10)) ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` multi_query: INSERT INTO bridge_case_mq (v) VALUES ('a'), ('b'); ` | {"multi":true,"affected_rows":2,"insert_id":1,"error":0,"message":"","error_after_the_rest":0,"message_after_the_rest":""} | {"multi":true,"affected_rows":2,"insert_id":1,"error":0,"message":"","error_after_the_rest":0,"message_after_the_rest":""} | {"multi":true,"affected_rows":2,"insert_id":1,"error":0,"message":"","error_after_the_rest":0,"message_after_the_rest":""} |
|  | ` SELECT COUNT(*) FROM bridge_case_mq ` | [["2"]] | [["2"]] | [["2"]] |

### multi-statement-error

| | statement | B0 (8.4.0-sqlite) | MySQL (8.4.13) | MariaDB (11.8.10-MariaDB-ubu2404) |
|---|---|---|---|---|
|  | ` DROP TABLE IF EXISTS bridge_case_me ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` DROP TABLE IF EXISTS bridge_case_me2 ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` CREATE TABLE bridge_case_me (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(10), d DATE) ` | 0 row(s) | 0 row(s) | 0 row(s) |
|  | ` multi_query: INSERT INTO bridge_case_me (v) VALUES ('a'); INSERT INTO bridge_case_me (missing) VALUES ('b'); INSERT INTO bridge_case_me (v) VALUES ('c'); ` | {"multi":true,"affected_rows":1,"insert_id":1,"error":0,"message":"","error_after_the_rest":1054,"message_after_the_rest":"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing' in 'field list'"} | {"multi":true,"affected_rows":1,"insert_id":1,"error":0,"message":"","error_after_the_rest":1054,"message_after_the_rest":"Unknown column 'missing' in 'field list'"} | {"multi":true,"affected_rows":1,"insert_id":1,"error":0,"message":"","error_after_the_rest":1054,"message_after_the_rest":"Unknown column 'missing' in 'INSERT INTO'"} |
|  | ` SELECT v FROM bridge_case_me ORDER BY id ` | [["a"]] | [["a"]] | [["a"]] |
| **≠** | ` multi_query: CREATE TABLE bridge_case_me2 (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(10), d DATE); INSERT INTO bridge_case_me2 (v, d) VALUES ('x', CURRENT_DATE), ('y', CURRENT_DATE); ` | {"multi":true,"affected_rows":0,"insert_id":0,"error":0,"message":"","error_after_the_rest":1054,"message_after_the_rest":"no such column: CURRENT_DATE"} | {"multi":true,"affected_rows":0,"insert_id":0,"error":0,"message":"","error_after_the_rest":0,"message_after_the_rest":""} | {"multi":true,"affected_rows":0,"insert_id":0,"error":0,"message":"","error_after_the_rest":0,"message_after_the_rest":""} |
| **≠** | ` SELECT COUNT(*) FROM bridge_case_me2 ` | [["0"]] | [["2"]] | [["2"]] |
|  | ` multi_query: INSERT INTO bridge_case_me (missing) VALUES ('first'); ` | {"multi":false,"affected_rows":-1,"insert_id":0,"error":1054,"message":"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing' in 'field list'","error_after_the_rest":1054,"message_after_the_rest":"SQLSTATE[42S22]: Column not found: 1054 Unknown column 'missing' in 'field list'"} | {"multi":false,"affected_rows":-1,"insert_id":0,"error":1054,"message":"Unknown column 'missing' in 'field list'","error_after_the_rest":1054,"message_after_the_rest":"Unknown column 'missing' in 'field list'"} | {"multi":false,"affected_rows":-1,"insert_id":0,"error":1054,"message":"Unknown column 'missing' in 'INSERT INTO'","error_after_the_rest":1054,"message_after_the_rest":"Unknown column 'missing' in 'INSERT INTO'"} |
|  | ` SELECT v FROM bridge_case_me ORDER BY id ` | [["a"]] | [["a"]] | [["a"]] |

