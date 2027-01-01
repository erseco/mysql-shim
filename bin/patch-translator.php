<?php

declare(strict_types=1);

/**
 * Applies our fixes to the pinned WordPress MySQL-on-SQLite translator.
 *
 * Usage: php bin/patch-translator.php <directory that holds load.php>
 *
 * Each fix replaces one exact piece of the upstream source. The script is
 * safe to run twice, and it fails when the upstream text is not found, so a
 * new translator version cannot silently lose a fix. Then it does the same with
 * translator-speed.diff, piece by piece.
 */

const TRANSLATOR_VERSION = '3.2.1';

/** Section 2a of the GPL asks for a notice, with the date, in every file that changes. Move the date when a fix does. */
const TRANSLATOR_NOTICE = "<?php\n// Changed by the authors of MySQL SQLite Bridge on 2027-01-01. See README.txt.\n";

// The other copy of the index query builds SQLite tables. Match only the one that prints MySQL DDL.
const SHOW_CREATE_INDEXES = "\t\t\t\t\tORDER BY ordinal_position\n"
    . "\t\t\t\t',\n"
    . "\t\t\t\t\$this->quote_sqlite_identifier( \$columns_table )\n"
    . "\t\t\t),\n"
    . "\t\t\tarray( \$database, \$table_name )\n"
    . "\t\t)->fetchAll( PDO::FETCH_ASSOC );\n"
    . "\n"
    . "\t\t// 3. Get index info, grouped by index name.\n"
    . "\t\t\$statistics_table = \$this->information_schema_builder->get_table_name( \$table_is_temporary, 'statistics' );\n"
    . "\t\t\$constraint_info  = \$this->execute_sqlite_query(\n"
    . "\t\t\tsprintf(\n"
    . "\t\t\t\t\"\n"
    . "\t\t\t\t\tSELECT *\n"
    . "\t\t\t\t\tFROM %s\n"
    . "\t\t\t\t\tWHERE table_schema = ?\n"
    . "\t\t\t\t\tAND table_name = ?\n"
    . "\t\t\t\t\tORDER BY\n"
    . "\t\t\t\t\t\tINDEX_NAME = 'PRIMARY' DESC,\n"
    . "\t\t\t\t\t\tNON_UNIQUE = '0' DESC,\n";

const TRANSLATOR_PATCHES = [
    // Upstream creates every text column case-insensitive ("@TODO: Respect the actual
    // column and index collation"). A column declared with a binary collation must
    // compare, and be unique, byte by byte; and a connection may ask for the collations
    // of MySQL in its tables. Collations::column() says what each column gets, and
    // Collations::mysql(), once for a table, whether it has them.
    'binary-column-collation' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tif ( 'TEXT' === \$type ) {\n\t\t\t\t\$query .= ' COLLATE NOCASE';\n\t\t\t}\n",
        'to' => "\t\t\tif ( 'TEXT' === \$type ) {\n\t\t\t\t// mysql-sqlite-bridge: binary-column-collation.\n"
            . "\t\t\t\t\$mysql_collations ??= \\MysqlSqliteBridge\\Collations::mysql( \$this->connection->get_pdo(), \$table_is_temporary, null === \$new_table_name ? null : \$table_name, fn () => array_column( \$column_info, 'COLLATION_NAME', 'COLUMN_NAME' ) );\n"
            . "\t\t\t\t\$query .= \\MysqlSqliteBridge\\Collations::column( \$mysql_collations, (string) ( \$column['COLLATION_NAME'] ?? '' ) );\n\t\t\t}\n",
    ],
    // Match a PDO connection opened with charset=utf8mb4. SQLite and the bridge use UTC.
    'session-defaults' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate \$session_system_variables = array();\n",
        'to' => "\tprivate \$session_system_variables = self::SESSION_DEFAULTS;\n"
            . "\n"
            . "\t// mysql-sqlite-bridge: session-defaults.\n"
            . "\tprivate const SESSION_DEFAULTS = array(\n"
            . "\t\t'autocommit'               => 1,\n"
            . "\t\t'foreign_key_checks'       => 1,\n"
            . "\t\t'time_zone'                => '+00:00',\n"
            . "\t\t'character_set_client'     => 'utf8mb4',\n"
            . "\t\t'character_set_connection' => 'utf8mb4',\n"
            . "\t\t'character_set_results'    => 'utf8mb4',\n"
            . "\t\t'collation_connection'     => 'utf8mb4_general_ci',\n"
            . "\t);\n",
    ],
    'session-default-value' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$this->session_system_variables[ \$name ] = \$value;\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: session-default-value.\n"
            . "\t\t\t\tif ( \$value_node->has_child_token( WP_MySQL_Lexer::DEFAULT_SYMBOL ) && isset( self::SESSION_DEFAULTS[ \$name ] ) ) {\n"
            . "\t\t\t\t\t\$value = self::SESSION_DEFAULTS[ \$name ];\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$this->session_system_variables[ \$name ] = \$value;\n",
    ],
    'set-utf8-names' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t// \"SET NAMES ...\" is a no-op for now.\n"
            . "\t\t\t\t// TODO: Validate charset compatibility with UTF-8.\n"
            . "\t\t\t\t//       See: https://github.com/WordPress/sqlite-database-integration/issues/192\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: set-utf8-names.\n"
            . "\t\t\t\t\$charset = \$definition[0]->get_first_descendant_token()->get_value();\n"
            . "\t\t\t\t\$collation = isset( \$definition[1] ) ? \$definition[1]->get_first_child_node( 'collationName' )->get_first_descendant_token()->get_value() : null;\n"
            . "\t\t\t\t\$this->session_system_variables = \\MysqlSqliteBridge\\Collations::connection( \$charset, \$collation, \$this->mysql_version ) + \$this->session_system_variables;\n",
    ],
    // Upstream forgets the foreign keys and the checks of a table it drops ("@TODO: RESTRICT
    // vs. CASCADE"). Their names stay taken, so the same table cannot be created again.
    'drop-table-constraints' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'table_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'table_schema' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'table_name'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t}\n"
            . "\n"
            . "\t\t// @TODO: RESTRICT vs. CASCADE\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: drop-table-constraints.\n"
            . "\t\t\t\$this->connection->query(\n"
            . "\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t'DELETE FROM %s WHERE CONSTRAINT_SCHEMA = ? AND CONSTRAINT_NAME IN ('\n"
            . "\t\t\t\t\t. ' SELECT CONSTRAINT_NAME FROM %s WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND CONSTRAINT_TYPE = ? )',\n"
            . "\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$table_is_temporary, 'check_constraints' ) ),\n"
            . "\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$table_is_temporary, 'table_constraints' ) )\n"
            . "\t\t\t\t),\n"
            . "\t\t\t\tarray( self::SAVED_DATABASE_NAME, self::SAVED_DATABASE_NAME, \$table_name, 'CHECK' )\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'referential_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'CONSTRAINT_SCHEMA' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'TABLE_NAME'        => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'key_column_usage' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'TABLE_SCHEMA' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'TABLE_NAME'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->delete_values(\n"
            . "\t\t\t\t\$this->get_table_name( \$table_is_temporary, 'table_constraints' ),\n"
            . "\t\t\t\tarray(\n"
            . "\t\t\t\t\t'table_schema' => self::SAVED_DATABASE_NAME,\n"
            . "\t\t\t\t\t'table_name'   => \$table_name,\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t}\n"
            . "\n"
            . "\t\t// @TODO: RESTRICT vs. CASCADE\n",
    ],
    // Functions that upstream lacks, or that give another result than MySQL: see MysqlSqliteBridge\Calls.
    'function-calls' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\tswitch ( \$name ) {\n\t\t\tcase 'RAND':\n",
        'to' => "\t\t// mysql-sqlite-bridge: function-calls.\n"
            . "\t\t\$shim_sql = \\MysqlSqliteBridge\\Calls::sql( \$name, \$args, \$this->get_sqlite_version() );\n"
            . "\t\tif ( null !== \$shim_sql ) {\n\t\t\treturn \$shim_sql;\n\t\t}\n"
            . "\t\tswitch ( \$name ) {\n\t\t\tcase 'RAND':\n",
    ],
    // The same, for the functions whose name is a keyword.
    'keyword-function-calls' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tdefault:\n\t\t\t\treturn \$this->translate_sequence( \$node->get_children() );\n\t\t}\n\t}\n\n"
            . "\t/**\n\t * Translate MySQL date arithmetic",
        'to' => "\t\t\tdefault:\n\t\t\t\t// mysql-sqlite-bridge: keyword-function-calls.\n"
            . "\t\t\t\treturn \\MysqlSqliteBridge\\Calls::sql( strtoupper( \$child->get_value() ), array_map( array( \$this, 'translate' ), \$node->get_child_nodes() ) )\n"
            . "\t\t\t\t\t?? \$this->translate_sequence( \$node->get_children() );\n\t\t}\n\t}\n\n"
            . "\t/**\n\t * Translate MySQL date arithmetic",
    ],
    // ADDDATE() and SUBDATE() with an INTERVAL are other names of DATE_ADD() and DATE_SUB(). With a number, see Calls.
    'add-date-function' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tcase WP_MySQL_Lexer::DATE_SUB_SYMBOL:\n\t\t\t\t\$nodes = \$node->get_child_nodes();\n\t\t\t\treturn \$this->translate_interval_arithmetic(\n"
            . "\t\t\t\t\t\$this->translate( \$nodes[0] ),\n\t\t\t\t\tarray( array( WP_MySQL_Lexer::DATE_SUB_SYMBOL === \$child->id, \$nodes[1], \$nodes[2] ) )\n",
        'to' => "\t\t\tcase WP_MySQL_Lexer::DATE_SUB_SYMBOL:\n"
            . "\t\t\t// mysql-sqlite-bridge: add-date-function.\n"
            . "\t\t\tcase WP_MySQL_Lexer::ADDDATE_SYMBOL:\n\t\t\tcase WP_MySQL_Lexer::SUBDATE_SYMBOL:\n"
            . "\t\t\t\t\$nodes = \$node->get_child_nodes();\n\t\t\t\treturn \$this->translate_interval_arithmetic(\n"
            . "\t\t\t\t\t\$this->translate( \$nodes[0] ),\n"
            . "\t\t\t\t\tarray( array( in_array( \$child->id, array( WP_MySQL_Lexer::DATE_SUB_SYMBOL, WP_MySQL_Lexer::SUBDATE_SYMBOL ), true ), \$nodes[1], \$nodes[2] ) )\n",
    ],
    // CURRENT_DATE and CURRENT_TIME are reserved words, which MySQL reads without parentheses too. Upstream takes them
    // for a name unless a parenthesis follows, which is right for CURDATE and CURTIME only. See Calls for what they give.
    'current-date-keyword' => [
        'file' => 'mysql/class-wp-mysql-lexer.php',
        'from' => "\t\tself::CURDATE_SYMBOL      => true,\n\t\tself::CURRENT_DATE_SYMBOL => true,\n\t\tself::CURRENT_TIME_SYMBOL => true,\n",
        'to' => "\t\tself::CURDATE_SYMBOL      => true,\n\t\t// mysql-sqlite-bridge: current-date-keyword.\n",
    ],
    // TRIM(LEADING 'x' FROM y), which upstream passes on to SQLite as it is.
    'trim-function' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tcase 'substringFunction':\n",
        'to' => "\t\t\tcase 'trimFunction':\n"
            . "\t\t\t\t// mysql-sqlite-bridge: trim-function.\n"
            . "\t\t\t\tif ( ! \$node->has_child_token( WP_MySQL_Lexer::FROM_SYMBOL ) ) {\n"
            . "\t\t\t\t\treturn \$this->translate_sequence( \$node->get_children() );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$arguments = array_map( array( \$this, 'translate' ), \$node->get_child_nodes() );\n"
            . "\t\t\t\t\$text      = array_pop( \$arguments );\n"
            . "\t\t\t\t\$side      = \$node->get_child_tokens()[2]->get_value();\n"
            . "\t\t\t\treturn \\MysqlSqliteBridge\\Calls::trim( 'FROM' === strtoupper( \$side ) ? 'BOTH' : \$side, \$arguments[0] ?? null, \$text );\n"
            . "\t\t\tcase 'substringFunction':\n",
    ],
    // SUBSTRING(), with the positions that SQLite reads in another way: see MysqlSqliteBridge\Calls.
    'substring-function' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\tif ( count( \$nodes ) === 2 ) {\n\t\t\t\t\treturn sprintf(\n\t\t\t\t\t\t'SUBSTR(%s, %s)',\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: substring-function.\n"
            . "\t\t\t\t\$shim_sql = \\MysqlSqliteBridge\\Calls::sql( 'SUBSTRING', array_map( array( \$this, 'translate' ), \$nodes ) );\n"
            . "\t\t\t\tif ( null !== \$shim_sql ) {\n\t\t\t\t\treturn \$shim_sql;\n\t\t\t\t}\n"
            . "\t\t\t\tif ( count( \$nodes ) === 2 ) {\n\t\t\t\t\treturn sprintf(\n\t\t\t\t\t\t'SUBSTR(%s, %s)',\n",
    ],
    // Upstream takes the collation of the first column that has one for the table, and does not
    // give the one of the table to its columns ("@TODO: We should get them from table/DB").
    'table-collation' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\$collate_node = \$node->get_first_descendant_node( 'collationName' );\n\t\tif ( null === \$collate_node ) {\n",
        'to' => "\t\t// mysql-sqlite-bridge: table-collation.\n"
            . "\t\t\$collate_node = null;\n"
            . "\t\tforeach ( \$node->get_descendant_nodes( 'createTableOption' ) as \$option ) {\n"
            . "\t\t\t\$collate_node = \$option->get_first_descendant_node( 'collationName' ) ?? \$collate_node;\n"
            . "\t\t}\n"
            . "\t\tif ( null === \$collate_node ) {\n",
    ],
    'temporal-default-modes' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$this->mysql_version\n"
            . "\t\t);\n",
        'to' => "\t\t\t\$this->mysql_version,\n"
            . "\t\t\t// mysql-sqlite-bridge: temporal-default-modes. Read the current modes without keeping the connection alive.\n"
            . "\t\t\tWeakReference::create( \$this )\n"
            . "\t\t);\n",
    ],
    'temporal-default-driver' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\tint \$mysql_version\n"
            . "\t) {\n",
        'to' => "\t\tint \$mysql_version,\n"
            . "\t\t// mysql-sqlite-bridge: temporal-default-driver.\n"
            . "\t\tprivate ?WeakReference \$shim_driver = null\n"
            . "\t) {\n",
    ],
    'temporal-signed-default' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\t\treturn \$this->get_temporal_zero_value( \$data_type, \$default, \$datetime_precision ) ?? \$default;\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: temporal-signed-default.\n"
            . "\t\t\t\tif ( isset( self::TEMPORAL_ZERO_VALUE_MAP[ \$data_type ] ) && \$this->shim_driver ) {\n"
            . "\t\t\t\t\treturn \\MysqlSqliteBridge\\Functions::temporalDefault( \$this->shim_driver->get(), \$data_type, \$column_name, \$default, (int) \$datetime_precision, false );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\treturn \$this->get_temporal_zero_value( \$data_type, \$default, \$datetime_precision ) ?? \$default;\n",
    ],
    'temporal-literal-default' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\tif ( 'year' === \$data_type && \$literal->has_child_node( 'textLiteral' ) ) {\n",
        'to' => "\t\t// mysql-sqlite-bridge: temporal-literal-default. Save the same value in the metadata and the SQLite schema.\n"
            . "\t\tif ( isset( self::TEMPORAL_ZERO_VALUE_MAP[ \$data_type ] ) && \$this->shim_driver ) {\n"
            . "\t\t\treturn \\MysqlSqliteBridge\\Functions::temporalDefault( \$this->shim_driver->get(), \$data_type, \$column_name, \$default, (int) \$datetime_precision, \$literal->has_child_node( 'textLiteral' ) );\n"
            . "\t\t}\n"
            . "\t\tif ( 'year' === \$data_type && \$literal->has_child_node( 'textLiteral' ) ) {\n",
    ],
    'automatic-default' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\treturn 'CURRENT_TIMESTAMP';\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: automatic-default.\n"
            . "\t\t\treturn \\MysqlSqliteBridge\\Dates::columnClock( \$node, \$column_name, \$data_type, (int) \$datetime_precision, false );\n",
    ],
    'automatic-update-type' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\$extra    = \$this->get_column_extra( \$node );\n",
        'to' => "\t\t// mysql-sqlite-bridge: automatic-update-type.\n"
            . "\t\t\$extra    = \$this->get_column_extra( \$node, \$column_name, \$data_type );\n",
    ],
    'automatic-update-arguments' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\tprivate function get_column_extra( WP_Parser_Node \$node ): string {\n",
        'to' => "\tprivate function get_column_extra( WP_Parser_Node \$node, string \$column_name, string \$type ): string {\n"
            . "\t\t// mysql-sqlite-bridge: automatic-update-arguments.\n",
    ],
    'automatic-update' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\t\t\$extras[] = 'on update CURRENT_TIMESTAMP';\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: automatic-update.\n"
            . "\t\t\t\t\$precision = (int) \$this->get_column_datetime_precision( \$node, \$type );\n"
            . "\t\t\t\t\$extras[] = 'on update ' . \\MysqlSqliteBridge\\Dates::columnClock( \$attr, \$column_name, \$type, \$precision, true );\n",
    ],
    'automatic-column-clock' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$on_update_columns[] = \$this->quote_sqlite_identifier( \$column_name );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: automatic-column-clock.\n"
            . "\t\t\t\$on_update_columns[ \$this->quote_sqlite_identifier( \$column_name ) ] = \$this->shim_timestamp( (int) \$column_info['DATETIME_PRECISION'] );\n",
    ],
    'automatic-update-value' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\tforeach ( \$on_update_columns as \$quoted_column ) {\n"
            . "\t\t\t\$assigned_columns[] = \$quoted_column;\n"
            . "\t\t\t\$row_values[]       = sprintf(\n"
            . "\t\t\t\t'CASE WHEN %s THEN CURRENT_TIMESTAMP ELSE %s.%s END',\n"
            . "\t\t\t\t\$is_row_changed,\n",
        'to' => "\t\t// mysql-sqlite-bridge: automatic-update-value.\n"
            . "\t\tforeach ( \$on_update_columns as \$quoted_column => \$clock ) {\n"
            . "\t\t\t\$assigned_columns[] = \$quoted_column;\n"
            . "\t\t\t\$row_values[]       = sprintf(\n"
            . "\t\t\t\t'CASE WHEN %s THEN %s ELSE %s.%s END',\n"
            . "\t\t\t\t\$is_row_changed,\n"
            . "\t\t\t\t\$clock,\n",
    ],
    'automatic-sqlite-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\t'CURRENT_TIMESTAMP' === \$column['COLUMN_DEFAULT']\n"
            . "\t\t\t\t\t&& ( 'timestamp' === \$column['DATA_TYPE'] || 'datetime' === \$column['DATA_TYPE'] )\n"
            . "\t\t\t\t) {\n"
            . "\t\t\t\t\t\$query .= ' DEFAULT CURRENT_TIMESTAMP';\n",
        'to' => "\t\t\t\t\t\\MysqlSqliteBridge\\Dates::automatic( \$column )\n"
            . "\t\t\t\t) {\n"
            . "\t\t\t\t\t// mysql-sqlite-bridge: automatic-sqlite-default. Keep the file writable without PHP.\n"
            . "\t\t\t\t\t\$length = 20 + (int) \$column['DATETIME_PRECISION'];\n"
            . "\t\t\t\t\t\$query .= \" DEFAULT (SUBSTR(STRFTIME('%Y-%m-%d %H:%M:%f','now') || '000', 1, \$length))\";\n"
            . "\t\t\t\t} elseif (\n"
            . "\t\t\t\t\t'CURRENT_TIMESTAMP' === \$column['COLUMN_DEFAULT']\n"
            . "\t\t\t\t\t&& ( 'timestamp' === \$column['DATA_TYPE'] || 'datetime' === \$column['DATA_TYPE'] )\n"
            . "\t\t\t\t) {\n"
            . "\t\t\t\t\t\$query .= ' DEFAULT CURRENT_TIMESTAMP';\n",
    ],
    'show-automatic-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t'CURRENT_TIMESTAMP' === \$column['COLUMN_DEFAULT']\n"
            . "\t\t\t\t&& ( 'timestamp' === \$column['DATA_TYPE'] || 'datetime' === \$column['DATA_TYPE'] )\n"
            . "\t\t\t) {\n"
            . "\t\t\t\t\$sql .= ' DEFAULT CURRENT_TIMESTAMP';\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: show-automatic-default.\n"
            . "\t\t\t\t( 'CURRENT_TIMESTAMP' === \$column['COLUMN_DEFAULT'] || \\MysqlSqliteBridge\\Dates::automatic( \$column ) )\n"
            . "\t\t\t\t&& ( 'timestamp' === \$column['DATA_TYPE'] || 'datetime' === \$column['DATA_TYPE'] )\n"
            . "\t\t\t) {\n"
            . "\t\t\t\t\$sql .= ' DEFAULT ' . \$column['COLUMN_DEFAULT'];\n",
    ],
    'show-automatic-update' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$sql .= ' ON UPDATE CURRENT_TIMESTAMP';\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: show-automatic-update.\n"
            . "\t\t\t\t\$sql .= ' ON UPDATE CURRENT_TIMESTAMP';\n"
            . "\t\t\t\tif ( \$column['DATETIME_PRECISION'] ) {\n"
            . "\t\t\t\t\t\$sql .= '(' . (int) \$column['DATETIME_PRECISION'] . ')';\n"
            . "\t\t\t\t}\n",
    ],
    'decimal-zero-precision' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\tlist ( \$precision, \$scale )       = \$this->get_column_numeric_attributes( \$node, \$data_type );\n",
        'to' => "\t\tlist ( \$precision, \$scale )       = \$this->get_column_numeric_attributes( \$node, \$data_type );\n"
            . "\t\t// mysql-sqlite-bridge: decimal-zero-precision. DECIMAL(0,0) takes the default precision.\n"
            . "\t\tif ( 'decimal' === \$data_type && 0 === \$precision && 0 === \$scale ) {\n"
            . "\t\t\t\$precision   = 10;\n"
            . "\t\t\t\$column_type = str_replace( '(0,0)', '(10,0)', \$column_type );\n"
            . "\t\t}\n",
    ],
    'column-default-collation' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\tlist ( \$charset, \$collation )        = \$this->get_column_charset_and_collation( \$node, \$data_type );\n",
        'to' => "\t\tlist ( \$charset, \$collation )        = \$this->get_column_charset_and_collation( \$node, \$data_type );\n"
            . "\t\t// mysql-sqlite-bridge: column-default-collation.\n"
            . "\t\tif ( null !== \$collation && null === \$node->get_first_descendant_node( 'collationName' ) && null === \$node->get_first_descendant_node( 'charsetWithOptBinary' ) ) {\n"
            . "\t\t\tforeach ( \$this->temporary_information_schema_exists ? array( true, false ) : array( false ) as \$is_temporary ) {\n"
            . "\t\t\t\t\$table_collation = \$this->connection->query(\n"
            . "\t\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t\t'SELECT TABLE_COLLATION FROM %s WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',\n"
            . "\t\t\t\t\t\t\$this->connection->quote_identifier( \$this->get_table_name( \$is_temporary, 'tables' ) )\n"
            . "\t\t\t\t\t),\n"
            . "\t\t\t\t\tarray( self::SAVED_DATABASE_NAME, \$table_name )\n"
            . "\t\t\t\t)->fetchColumn();\n"
            . "\t\t\t\tif ( is_string( \$table_collation ) ) {\n"
            . "\t\t\t\t\t\$collation = \$table_collation;\n"
            . "\t\t\t\t\t\$charset   = substr( \$collation, 0, strpos( \$collation, '_' ) );\n"
            . "\t\t\t\t\tbreak;\n"
            . "\t\t\t\t}\n"
            . "\t\t\t}\n"
            . "\t\t}\n",
    ],
    // Upstream says UNI for the first column of any unique key. With several columns, its values can repeat: it is MUL.
    'column-key' => [
        'file' => 'sqlite/class-wp-sqlite-information-schema-builder.php',
        'from' => "\t\t\t\t\t\t\tWHEN MAX(s.non_unique = 0 AND s.seq_in_index = 1) THEN 'UNI'\n",
        'to' => "\t\t\t\t\t\t\t-- mysql-sqlite-bridge: column-key.\n"
            . "\t\t\t\t\t\t\tWHEN MAX(s.non_unique = 0 AND s.seq_in_index = 1 AND NOT EXISTS (\n"
            . "\t\t\t\t\t\t\t\tSELECT 1 FROM \" . \$this->connection->quote_identifier( \$statistics_table_name ) . \" AS o\n"
            . "\t\t\t\t\t\t\t\tWHERE o.table_schema = s.table_schema AND o.table_name = s.table_name AND o.index_name = s.index_name AND o.seq_in_index = 2\n"
            . "\t\t\t\t\t\t\t)) THEN 'UNI'\n",
    ],
    // Upstream turns UPDATE with joins into UPDATE ... FROM with every join condition in WHERE.
    // That leaves out the rows an outer join would add, and a condition written with USING.
    // Here each value comes from the joined tables as they are written.
    'update-with-outer-join' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tthrow \$this->new_not_supported_exception( 'UPDATE statement modifying multiple tables' );\n\t\t}\n",
        'to' => "\t\t\tthrow \$this->new_not_supported_exception( 'UPDATE statement modifying multiple tables' );\n\t\t}\n\n"
            . "\t\t// mysql-sqlite-bridge: update-with-outer-join.\n"
            . "\t\t\$shim_tables = \$node->get_first_child_node( 'tableReferenceList' );\n"
            . "\t\tif ( \\MysqlSqliteBridge\\Calls::hasOuterJoin( \$shim_tables ) ) {\n"
            . "\t\t\t\$shim_from  = 'FROM ' . \$this->translate( \$shim_tables );\n"
            . "\t\t\t\$shim_where = \$this->translate( \$node->get_first_child_node( 'whereClause' ) ) ?? 'WHERE 1';\n"
            . "\t\t\t\$shim_rowid = \$this->quote_sqlite_identifier( \$update_target ) . '.rowid';\n"
            . "\t\t\t\$shim_table = \$table_alias_map[ \$update_target ]['table_name'];\n"
            . "\t\t\t\$shim_list  = \$this->translate_update_list(\n"
            . "\t\t\t\t\$shim_table,\n"
            . "\t\t\t\t\$node,\n"
            . "\t\t\t\t'_shim_target',\n"
            . "\t\t\t\tsprintf( '%s WHERE %s = `_shim_target`.rowid AND (%s) LIMIT 1', \$shim_from, \$shim_rowid, substr( \$shim_where, strlen( 'WHERE ' ) ) )\n"
            . "\t\t\t);\n"
            . "\t\t\t\$this->last_result_statement = \$this->execute_sqlite_query(\n"
            . "\t\t\t\tsprintf(\n"
            . "\t\t\t\t\t'%s UPDATE %s %s AS `_shim_target` SET %s WHERE rowid IN ( SELECT %s %s %s )',\n"
            . "\t\t\t\t\t\$this->translate( \$node->get_first_child_node( 'withClause' ) ),\n"
            . "\t\t\t\t\t\$node->has_child_token( WP_MySQL_Lexer::IGNORE_SYMBOL ) ? 'OR IGNORE' : '',\n"
            . "\t\t\t\t\t\$this->quote_sqlite_identifier( \$shim_table ),\n"
            . "\t\t\t\t\t\$shim_list,\n"
            . "\t\t\t\t\t\$shim_rowid,\n"
            . "\t\t\t\t\t\$shim_from,\n"
            . "\t\t\t\t\t\$shim_where\n"
            . "\t\t\t\t)\n"
            . "\t\t\t);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    // The other half of it: where each value comes from.
    'update-list-source' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate function translate_update_list( string \$table_name, WP_Parser_Node \$parent_node, ?string \$table_alias = null ): string {\n",
        'to' => "\tprivate function translate_update_list( string \$table_name, WP_Parser_Node \$parent_node, ?string \$table_alias = null, ?string \$shim_source = null, ?array &\$shim_values = null ): string {\n",
    ],
    'update-list-value' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t// Compose the UPDATE list item.\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: update-list-value.\n"
            . "\t\t\tif ( null !== \$shim_source ) {\n\t\t\t\t\$value = '(SELECT ' . \$value . ' ' . \$shim_source . ')';\n\t\t\t}\n\n"
            . "\t\t\t// Compare the values after type conversion and truncation.\n"
            . "\t\t\t\$shim_values[] = array( \$column_name, \$value );\n"
            . "\t\t\t// Compose the UPDATE list item.\n",
    ],
    // The engine also returns rows without invoking the translator. Avoid executing that SELECT twice.
    'previous-found-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate \$found_rows = 0;\n",
        'to' => "\tprivate \$found_rows = 0;\n\n"
            . "\t/** mysql-sqlite-bridge: previous-found-rows. The total computed by SQL_CALC_FOUND_ROWS. */\n"
            . "\tpublic ?int \$shim_total = null;\n\n"
            . "\tpublic function shim_found_rows( int \$rows ): void {\n"
            . "\t\t\$this->found_rows = \$rows;\n"
            . "\t}\n",
    ],
    'calculated-found-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$this->found_rows = (int) \$result->fetchColumn();\n",
        'to' => "\t\t\t\$this->found_rows = \$this->shim_total = (int) \$result->fetchColumn(); // mysql-sqlite-bridge: calculated-found-rows.\n",
    ],
    // MySQL counts the rows that change. What tells them apart needs the new values, and here they are already in SQLite's
    // words: in the statement they would be read and translated twice. See MysqlSqliteBridge\ChangedRows.
    'changed-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate \$last_insert_id = '0';\n",
        'to' => "\tprivate \$last_insert_id = '0';\n\n"
            . "\t/**\n\t * mysql-sqlite-bridge: changed-rows. A condition for each row of the next UPDATE or upsert.\n\t *\n"
            . "\t * @var (Closure(list<array{string, string}>): string)|null It gets each column that is assigned and its value for SQLite.\n\t */\n"
            . "\tpublic \$shim_condition = null;\n\n"
            . "\t/** @var (Closure(string, Closure): PDOStatement)|null Count the rows that REPLACE deletes. */\n"
            . "\tpublic \$shim_replace = null;\n\n"
            . "\t/** @var (Closure(string, Closure): PDOStatement)|null Reserve generated ids in the transaction of an INSERT. */\n"
            . "\tpublic \$shim_insert = null;\n\n"
            . "\t/** The same UTC instant as explicit calls to NOW(p) in this statement. */\n"
            . "\tpublic ?string \$shim_now = null;\n\n"
            . "\tprivate function shim_timestamp( int \$precision ): string {\n"
            . "\t\tif ( 0 === \$precision ) {\n"
            . "\t\t\treturn 'CURRENT_TIMESTAMP';\n"
            . "\t\t}\n"
            . "\t\treturn \$this->quote_sqlite_value( substr( \$this->shim_now ??= \\MysqlSqliteBridge\\Dates::now(), 0, 20 + \$precision ) );\n"
            . "\t}\n",
    ],
    // INSERT and UPDATE must evaluate a generated default instead of storing its text.
    'update-list-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\tprivate function format_sqlite_column_default( array \$column ): string {\n",
        'to' => "\tprivate function format_sqlite_column_default( array \$column ): string {\n"
            . "\t\t// mysql-sqlite-bridge: update-list-default.\n"
            . "\t\tif ( \\MysqlSqliteBridge\\Dates::automatic( \$column ) ) {\n"
            . "\t\t\treturn \$this->shim_timestamp( (int) \$column['DATETIME_PRECISION'] );\n"
            . "\t\t}\n"
            . "\t\tif ( str_contains( \$column['EXTRA'], 'DEFAULT_GENERATED' ) ) {\n"
            . "\t\t\t\$ast = \$this->create_parser( 'SELECT ' . \$column['COLUMN_DEFAULT'] )->parse();\n"
            . "\t\t\treturn '(' . \$this->translate( \$ast->get_first_descendant_node( 'selectItem' )->get_first_child_node() ) . ')';\n"
            . "\t\t}\n",
    ],
    'update-changed-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\$update_list = \$this->translate_update_list( \$update_target_table, \$node, \$update_target );\n",
        'to' => "\t\t\$update_list = \$this->translate_update_list( \$update_target_table, \$node, \$update_target, null, \$shim_values );\n",
    ],
    'update-changed-rows-condition' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t// Compose the UPDATE query.\n",
        'to' => "\t\t// mysql-sqlite-bridge: update-changed-rows-condition.\n"
            . "\t\tif ( null !== \$this->shim_condition ) {\n"
            . "\t\t\t\$shim_where   = \$where_clause ? '(' . substr( ltrim( \$where_clause ), strlen( 'WHERE ' ) ) . ') AND ' : '';\n"
            . "\t\t\t\$where_clause = 'WHERE ' . \$shim_where . ( \$this->shim_condition )( \$shim_values );\n"
            . "\t\t}\n\n\t\t// Compose the UPDATE query.\n",
    ],
    'replace-affected-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\$this->last_result_statement = \$this->execute_sqlite_query( \$query );\n"
            . "\t\t\$this->last_insert_id        = \$this->connection->get_last_insert_id();\n",
        'to' => "\t\t// mysql-sqlite-bridge: replace-affected-rows. The statement and its counter share the same transaction.\n"
            . "\t\tif ( 'replaceStatement' === \$node->rule_name && null !== \$this->shim_replace ) {\n"
            . "\t\t\t\$this->last_result_statement = ( \$this->shim_replace )( \$table_name, fn () => \$this->execute_sqlite_query( \$query ) );\n"
            . "\t\t} elseif ( null !== \$this->shim_insert ) {\n"
            . "\t\t\t\$this->last_result_statement = ( \$this->shim_insert )( \$query, fn ( \$insert ) => \$this->execute_sqlite_query( \$insert ) );\n"
            . "\t\t} else {\n"
            . "\t\t\t\$this->last_result_statement = \$this->execute_sqlite_query( \$query );\n"
            . "\t\t}\n"
            . "\t\t\$this->last_insert_id = \$this->connection->get_last_insert_id();\n",
    ],
    'upsert-changed-rows' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$sqlite_version = \$this->get_sqlite_version();\n"
            . "\t\t\t\tif ( version_compare( \$sqlite_version, '3.35.0', '<' ) ) {\n"
            . "\t\t\t\t\t\$on_conflict_update_list = \$this->translate_update_list( \$table_name, \$child );\n"
            . "\t\t\t\t} else {\n"
            . "\t\t\t\t\t\$parts[] = 'ON CONFLICT DO UPDATE SET ';\n"
            . "\t\t\t\t\t\$parts[] = \$this->translate_update_list( \$table_name, \$child );\n"
            . "\t\t\t\t}\n",
        'to' => "\t\t\t\t\$sqlite_version = \$this->get_sqlite_version();\n"
            . "\t\t\t\t// mysql-sqlite-bridge: upsert-changed-rows.\n"
            . "\t\t\t\t\$shim_list = \$this->translate_update_list( \$table_name, \$child, null, null, \$shim_values );\n"
            . "\t\t\t\tif ( null !== \$this->shim_condition ) {\n"
            . "\t\t\t\t\t\$shim_list .= ' WHERE ' . ( \$this->shim_condition )( \$shim_values );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\tif ( version_compare( \$sqlite_version, '3.35.0', '<' ) ) {\n"
            . "\t\t\t\t\t\$on_conflict_update_list = \$shim_list;\n"
            . "\t\t\t\t} else {\n"
            . "\t\t\t\t\t\$parts[] = 'ON CONFLICT DO UPDATE SET ';\n"
            . "\t\t\t\t\t\$parts[] = \$shim_list;\n"
            . "\t\t\t\t}\n",
    ],
    // Upstream reads "AS a" as the alias, so it does not find the table that DELETE a FROM t AS a names.
    'delete-with-alias' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\t\$alias = \$this->unquote_sqlite_identifier( \$this->translate( \$alias_node ) );\n",
        'to' => "\t\t\t\t\t// mysql-sqlite-bridge: delete-with-alias.\n"
            . "\t\t\t\t\t\$alias = \$this->unquote_sqlite_identifier( \$this->translate( \$alias_node->get_first_child_node( 'identifier' ) ) );\n",
    ],
    // The other two parts of upstream's pull request #665, commit a2e4edb: an alias in a subquery is not the table to
    // delete from, and SQLite needs AS before the one of DELETE FROM t x.
    'delete-tables' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tforeach ( \$table_ref_list->get_descendant_nodes( 'singleTable' ) as \$single_table ) {\n\t\t\t\t\$table_ref  = \$single_table->get_first_child_node( 'tableRef' );\n\t\t\t\t\$alias_node = ",
        'to' => "\t\t\t// mysql-sqlite-bridge: delete-tables.\n"
            . "\t\t\tforeach ( \\MysqlSqliteBridge\\Calls::tables( \$table_ref_list ) as \$single_table ) {\n\t\t\t\t\$table_ref  = \$single_table->get_first_child_node( 'tableRef' );\n\t\t\t\t\$alias_node = ",
    ],
    'delete-with-one-alias' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\$query                       = \$this->translate( \$node );\n\t\t\$this->last_result_statement = \$this->execute_sqlite_query( \$query );\n\t}\n\n"
            . "\t/**\n\t * Translate and execute a MySQL CREATE TABLE",
        'to' => "\t\t// mysql-sqlite-bridge: delete-with-one-alias.\n"
            . "\t\t\$shim_parts = array();\n"
            . "\t\tforeach ( \$node->get_children() as \$child ) {\n"
            . "\t\t\t\$shim_parts[] = \$child instanceof WP_Parser_Node && 'tableAlias' === \$child->rule_name\n"
            . "\t\t\t\t? 'AS ' . \$this->translate( \$child->get_first_child_node( 'identifier' ) )\n"
            . "\t\t\t\t: \$this->translate( \$child );\n"
            . "\t\t}\n"
            . "\t\t\$query                       = implode( ' ', array_filter( \$shim_parts, 'is_string' ) );\n"
            . "\t\t\$this->last_result_statement = \$this->execute_sqlite_query( \$query );\n\t}\n\n"
            . "\t/**\n\t * Translate and execute a MySQL CREATE TABLE",
    ],
    // Upstream joins the conditions with AND and no parentheses, so what comes after an OR is on its own: an UPDATE with
    // a join changes rows that do not match it. From its pull request #675, commit d93b8de.
    'update-join-condition' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$where_clause .= \$where_clause ? ' AND ' : ' WHERE ';\n\t\t\t\$where_clause .= implode( ' AND ', \$join_exprs );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: update-join-condition.\n"
            . "\t\t\t\$shim_where   = \$where_clause ? array( substr( ltrim( \$where_clause ), strlen( 'WHERE ' ) ) ) : array();\n"
            . "\t\t\t\$where_clause = ' WHERE (' . implode( ') AND (', array_merge( \$shim_where, array_values( \$join_exprs ) ) ) . ')';\n",
    ],
    // Validate against the original table before recording any part of the change.
    'alter-drop-missing' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\tcase WP_MySQL_Lexer::DROP_SYMBOL:\n"
            . "\t\t\t\t\t\$name = \$this->translate( \$action->get_first_child_node( 'fieldIdentifier' ) );\n"
            . "\t\t\t\t\tif ( null !== \$name ) {\n"
            . "\t\t\t\t\t\t\$name = \$this->unquote_sqlite_identifier( \$name );\n"
            . "\t\t\t\t\t\tunset( \$column_map[ strtolower( \$name ) ] );\n"
            . "\t\t\t\t\t}\n",
        'to' => "\t\t\t\tcase WP_MySQL_Lexer::DROP_SYMBOL:\n"
            . "\t\t\t\t\t// mysql-sqlite-bridge: alter-drop-missing.\n"
            . "\t\t\t\t\t\$dropped ??= array();\n"
            . "\t\t\t\t\t\\MysqlSqliteBridge\\SchemaChanges::drop( \$this->connection->get_pdo(), \$table_is_temporary, \$table_name, \$action, \$column_map, \$dropped );\n",
    ],
    'alter-change-missing' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\tcase WP_MySQL_Lexer::CHANGE_SYMBOL:\n"
            . "\t\t\t\t\t\$old_name = \$this->unquote_sqlite_identifier(\n"
            . "\t\t\t\t\t\t\$this->translate( \$action->get_first_child_node( 'fieldIdentifier' ) )\n"
            . "\t\t\t\t\t);\n",
        'to' => "\t\t\t\tcase WP_MySQL_Lexer::MODIFY_SYMBOL:\n"
            . "\t\t\t\tcase WP_MySQL_Lexer::CHANGE_SYMBOL:\n"
            . "\t\t\t\t\t// mysql-sqlite-bridge: alter-change-missing.\n"
            . "\t\t\t\t\t\$old_name = \$this->unquote_sqlite_identifier(\n"
            . "\t\t\t\t\t\t\$this->translate( \$action->get_first_child_node( 'fieldIdentifier' ) )\n"
            . "\t\t\t\t\t);\n"
            . "\t\t\t\t\tif ( ! isset( \$column_map[ strtolower( \$old_name ) ] ) ) {\n"
            . "\t\t\t\t\t\tthrow WP_SQLite_Information_Schema_Exception::column_not_found( \$old_name, \$table_name );\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\tif ( WP_MySQL_Lexer::MODIFY_SYMBOL === \$first_token->id ) {\n"
            . "\t\t\t\t\t\tbreak;\n"
            . "\t\t\t\t\t}\n",
    ],
    'alter-column-position' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$this->information_schema_builder->record_alter_table( \$node );\n",
        'to' => "\t\t\t\$this->information_schema_builder->record_alter_table( \$node );\n"
            . "\t\t\t// mysql-sqlite-bridge: alter-column-position.\n"
            . "\t\t\tif ( count( \$column_names ) !== count( \$column_map ) || null !== \$node->get_first_descendant_node( 'place' ) ) {\n"
            . "\t\t\t\t\\MysqlSqliteBridge\\SchemaChanges::position( \$this->connection->get_pdo(), \$table_is_temporary, \$table_name, \$node, \$column_map );\n"
            . "\t\t\t}\n",
    ],
    'show-create-missing' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\t\$sql = \$this->get_mysql_create_table_statement( \$table_is_temporary, \$table_name );\n",
        'to' => "\t\t\t\t\t\$sql = \$this->get_mysql_create_table_statement( \$table_is_temporary, \$table_name );\n"
            . "\t\t\t\t\t// mysql-sqlite-bridge: show-create-missing.\n"
            . "\t\t\t\t\tif ( null === \$sql ) {\n"
            . "\t\t\t\t\t\tthrow \$this->new_table_not_found_exception( \$database . '.' . \$table_name );\n"
            . "\t\t\t\t\t}\n",
    ],
    'show-index-missing' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t/*\n"
            . "\t\t * TODO: Index naming.\n",
        'to' => "\t\t// mysql-sqlite-bridge: show-index-missing.\n"
            . "\t\t\$tables = \$this->information_schema_builder->get_table_name( \$table_is_temporary, 'tables' );\n"
            . "\t\t\$exists = \$this->execute_sqlite_query(\n"
            . "\t\t\t'SELECT 1 FROM ' . \$this->quote_sqlite_identifier( \$tables ) . ' WHERE table_schema = ? AND table_name = ?',\n"
            . "\t\t\tarray( \$this->get_saved_db_name( \$database ), \$table_name )\n"
            . "\t\t)->fetchColumn();\n"
            . "\t\tif ( ! \$exists && 'information_schema' !== strtolower( \$database ) ) {\n"
            . "\t\t\tthrow \$this->new_table_not_found_exception( \$database . '.' . \$table_name );\n"
            . "\t\t}\n"
            . "\n"
            . "\t\t/*\n"
            . "\t\t * TODO: Index naming.\n",
    ],
    'show-spatial-key' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tif ( null !== \$column['SUB_PART'] ) {\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: show-spatial-key.\n"
            . "\t\t\tif ( null !== \$column['SUB_PART'] && 'SPATIAL' !== \$column['INDEX_TYPE'] ) {\n",
    ],
    'show-index-order' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => SHOW_CREATE_INDEXES . "\t\t\t\t\t\tINDEX_TYPE = 'SPATIAL' DESC,\n\t\t\t\t\t\tINDEX_TYPE = 'BTREE' DESC,\n\t\t\t\t\t\tINDEX_TYPE = 'FULLTEXT' DESC,\n",
        'to' => SHOW_CREATE_INDEXES . "\t\t\t\t\t\tINDEX_TYPE = 'FULLTEXT' ASC,\n",
    ],
    'show-index-condition' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$condition = sprintf( 'AND %s', \$value );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: show-index-condition.\n\t\t\t\$condition = sprintf( 'AND (%s)', \$value );\n",
    ],
    'show-condition' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\treturn sprintf( 'AND %s', \$value );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: show-condition.\n\t\t\treturn sprintf( 'AND (%s)', \$value );\n",
    ],
    // A geometry is stored in the bytes that MySQL uses: see Geometry. In a text column, SQLite compares them up to the
    // first zero, and any two points are equal.
    'geometry-types' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => ''
            . "\t\t'geometry'           => 'TEXT',\n"
            . "\t\t'point'              => 'TEXT',\n"
            . "\t\t'linestring'         => 'TEXT',\n"
            . "\t\t'polygon'            => 'TEXT',\n"
            . "\t\t'multipoint'         => 'TEXT',\n"
            . "\t\t'multilinestring'    => 'TEXT',\n"
            . "\t\t'multipolygon'       => 'TEXT',\n"
            . "\t\t'geomcollection'     => 'TEXT',\n"
            . "\t\t'geometrycollection' => 'TEXT',\n",
        'to' => "\t\t// mysql-sqlite-bridge: geometry-types.\n"
            . "\t\t'geometry'           => 'BLOB',\n"
            . "\t\t'point'              => 'BLOB',\n"
            . "\t\t'linestring'         => 'BLOB',\n"
            . "\t\t'polygon'            => 'BLOB',\n"
            . "\t\t'multipoint'         => 'BLOB',\n"
            . "\t\t'multilinestring'    => 'BLOB',\n"
            . "\t\t'multipolygon'       => 'BLOB',\n"
            . "\t\t'geomcollection'     => 'BLOB',\n"
            . "\t\t'geometrycollection' => 'BLOB',\n",
    ],
    // The tables of information_schema about what this library does not have: they exist, and are empty.
    'empty-information-schema-tables' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t// Temporary tables are not listed in the information schema.\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: empty-information-schema-tables.\n"
            . "\t\t\t\$shim_sql = \\MysqlSqliteBridge\\CannedAnswers::emptyTable( \$table_name );\n"
            . "\t\t\tif ( null !== \$shim_sql ) {\n\t\t\t\treturn \$shim_sql;\n\t\t\t}\n\n"
            . "\t\t\t// Temporary tables are not listed in the information schema.\n",
    ],
    // Upstream turns HAVING without GROUP BY into GROUP BY 1, which fails when the first
    // column is an aggregate, and merges rows when it is not. SQLite accepts the first
    // case as it is; in the second, HAVING filters rows like WHERE. When only HAVING has an
    // aggregate, SQLite needs a GROUP BY: a constant puts every row in one group.
    'having-without-group-by' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\tif ( ! \$group_by ) {\n\t\t\t\t\t\t\$parts[] = 'GROUP BY 1';\n\t\t\t\t\t}\n\t\t\t\t\t\$parts[] = \$having_clause;\n",
        'to' => "\t\t\t\t\t// mysql-sqlite-bridge: having-without-group-by.\n"
            . "\t\t\t\t\tif ( ! \$group_by && ! \\MysqlSqliteBridge\\Calls::hasAggregate( \$node ) ) {\n"
            . "\t\t\t\t\t\t\$condition = substr( \$having_clause, strlen( 'HAVING ' ) );\n"
            . "\t\t\t\t\t\tif ( \$node->has_child_node( 'whereClause' ) ) {\n"
            . "\t\t\t\t\t\t\t\$condition = '(' . substr( array_pop( \$parts ), strlen( 'WHERE ' ) ) . ') AND (' . \$condition . ')';\n"
            . "\t\t\t\t\t\t}\n"
            . "\t\t\t\t\t\t\$parts[] = 'WHERE ' . \$condition;\n"
            . "\t\t\t\t\t\tcontinue;\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\tif ( ! \$group_by && ! \\MysqlSqliteBridge\\Calls::hasAggregate( \$node->get_first_child_node( 'selectItemList' ) ) ) {\n"
            . "\t\t\t\t\t\t\$parts[] = 'GROUP BY NULL';\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\t\$parts[] = \$having_clause;\n",
    ],
    // One month after January 31 is the last day of February in MySQL. SQLite goes on into
    // March unless it is told not to, which it understands from version 3.46.
    'month-arithmetic' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$modifiers[] = sprintf( \"%s || ' %s'\", \$value_sql, \$unit );\n",
        'to' => "\t\t\t\$modifiers[] = sprintf( \"%s || ' %s'\", \$value_sql, \$unit );\n"
            . "\t\t\t// mysql-sqlite-bridge: month-arithmetic.\n"
            . "\t\t\tif ( in_array( \$unit, array( 'MONTH', 'YEAR' ), true ) && version_compare( \$this->get_sqlite_version(), '3.46.0', '>=' ) ) {\n"
            . "\t\t\t\t\$modifiers[] = \"'floor'\";\n"
            . "\t\t\t}\n",
    ],
    // Upstream leaves the collation of a column out of SHOW CREATE TABLE. A dump loses it, and so do RENAME TABLE and
    // CREATE TABLE ... LIKE here, which make a table from that text: see MysqlSqliteBridge\SchemaChanges.
    'show-create-collation' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$sql .= ' ' . \$column['COLUMN_TYPE'];\n",
        'to' => "\t\t\t\$sql .= ' ' . \$column['COLUMN_TYPE'];\n"
            . "\t\t\t// mysql-sqlite-bridge: show-create-collation.\n"
            . "\t\t\tif ( null !== \$column['COLLATION_NAME'] && \$column['COLLATION_NAME'] !== \$table_info['TABLE_COLLATION'] ) {\n"
            . "\t\t\t\t\$sql .= ' CHARACTER SET ' . \$column['CHARACTER_SET_NAME'] . ' COLLATE ' . \$column['COLLATION_NAME'];\n"
            . "\t\t\t}\n",
    ],
    // Upstream reads the values of an INSERT by position, and drops the ones that have no column. From pull request #688,
    // commit 5f0792e: here in two pieces, for a query and for a list of values.
    'insert-query-value-count' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$stmt = \$this->execute_sqlite_query(\n"
            . "\t\t\t\t'SELECT * FROM (' . \$this->translate( \$expr ) . ') LIMIT 1'\n\t\t\t);\n\t\t\t\$stmt->execute();\n",
        'to' => "\t\t\t\$shim_from = \$this->translate( \$expr );\n"
            . "\t\t\t\$stmt      = \$this->execute_sqlite_query( 'SELECT * FROM (' . \$shim_from . ') LIMIT 0' );\n"
            . "\t\t\t// mysql-sqlite-bridge: insert-query-value-count.\n"
            . "\t\t\t\\MysqlSqliteBridge\\Calls::checkValueCounts( array( \$stmt->columnCount() ), count( \$insert_list ) );\n",
    ],
    'insert-query-columns' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$select_list[] = \$stmt->getColumnMeta( \$i )['name'];\n\t\t\t}\n",
        'to' => "\t\t\t\t\$select_list[] = \$stmt->getColumnMeta( \$i )['name'];\n\t\t\t}\n"
            . "\t\t\t// mysql-sqlite-bridge: insert-query-columns. SQLite can randomize duplicate column suffixes on each prepare.\n"
            . "\t\t\tif ( preg_grep( '~:[0-9]+$~D', \$select_list ) ) {\n"
            . "\t\t\t\tforeach ( array_keys( \$insert_list ) as \$position ) {\n"
            . "\t\t\t\t\t\$select_list[ \$position ] = 'column' . ( \$position + 1 );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$shim_from = 'SELECT NULL AS ' . implode( ', NULL AS ', \$select_list ) . ' WHERE 0 UNION ALL SELECT * FROM (' . \$shim_from . ')';\n"
            . "\t\t\t}\n",
    ],
    'insert-query-source' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$from = \$this->translate(\n\t\t\t\t\$node->get_first_child_node( 'queryExpressionOrParens' )\n\t\t\t);\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: insert-query-source. Reuse the query that gave us the column names.\n"
            . "\t\t\t\$from = \$shim_from;\n",
    ],
    'time-precision' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t?string \$target_column = null\n"
            . "\t): string {\n",
        'to' => "\t\t?string \$target_column = null,\n"
            . "\t\tint \$precision = 0\n"
            . "\t): string {\n"
            . "\t\t// mysql-sqlite-bridge: time-precision.\n",
    ],
    'store-time' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => <<<'UPSTREAM'
				if ( 'date' === $mysql_data_type ) {
					$function_call = sprintf( 'DATE(%s)', $translated_value );
				} elseif ( 'time' === $mysql_data_type ) {
					$function_call = sprintf( 'TIME(%s)', $translated_value );
				} elseif ( 'datetime' === $mysql_data_type || 'timestamp' === $mysql_data_type ) {
					$function_call = sprintf( 'DATETIME(%s)', $translated_value );

UPSTREAM,
        'to' => "\t\t\t\tif ( 'time' === \$mysql_data_type ) {\n"
            . "\t\t\t\t\t// mysql-sqlite-bridge: store-time. SQLite wraps or rejects durations outside one day.\n"
            . "\t\t\t\t\treturn sprintf( 'mysql_store_time(%s, %d, %d, %d)', \$translated_value, \$precision, \$is_strict_mode, \$this->is_sql_mode_active( 'TIME_TRUNCATE_FRACTIONAL' ) );\n",
    ],
    'store-datetime' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => <<<'UPSTREAM'
				// In strict mode, invalid date/time values are rejected.
				// In non-strict mode, they get an IMPLICIT DEFAULT value.
				if ( $is_strict_mode ) {
					$fallback = sprintf(
						"THROW('Incorrect %s value: ''' || %s || '''')",
						$mysql_data_type,
						$translated_value
					);
				} else {
					$implicit_default = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ $mysql_data_type ] ?? null;
					$fallback         = null === $implicit_default
						? 'NULL'
						: $this->quote_sqlite_value( $implicit_default );
				}

				/*
				 * Build the CASE expression for date/time validation.
				 *
				 * SQLite's DATE()/DATETIME() functions return NULL for zero
				 * dates, so the CASE includes explicit checks controlled by
				 * the NO_ZERO_DATE and NO_ZERO_IN_DATE SQL modes.
				 *
				 * In MySQL, the behavior of zero dates depends on these modes:
				 *
				 * NO_ZERO_DATE (see https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_date):
				 *   - Disabled: '0000-00-00' is permitted and produces no warning.
				 *   - Enabled without strict mode: '0000-00-00' is permitted but produces a warning.
				 *   - Enabled with strict mode: '0000-00-00' is not permitted and produces an error.
				 *
				 * NO_ZERO_IN_DATE (see https://dev.mysql.com/doc/refman/8.4/en/sql-mode.html#sqlmode_no_zero_in_date):
				 *   - Disabled: dates with zero month/day parts (e.g. '2020-00-15') are permitted.
				 *   - Enabled without strict mode: zero-part dates produce a warning and are stored as '0000-00-00'.
				 *   - Enabled with strict mode: zero-part dates produce an error.
				 */
				return strtr(
					"CASE
						WHEN {value} IS NULL THEN NULL
						WHEN {value} IN ('0000-00-00', '0000-00-00 00:00:00') AND NOT {reject_zero_date} THEN {zero_date_value}
						WHEN SUBSTR({value}, 1, 4) != '0000' AND (SUBSTR({value}, 6, 2) = '00' OR SUBSTR({value}, 9, 2) = '00') AND NOT {reject_zero_in_date} THEN {value}
						WHEN {function_call} > '0' THEN {function_call}
						ELSE {fallback}
					END",
					array(
						'{value}'               => $translated_value,
						'{reject_zero_date}'    => (
							$this->is_sql_mode_active( 'NO_ZERO_DATE' ) && $is_strict_mode
						) ? 1 : 0,
						'{zero_date_value}'     => 'date' === $mysql_data_type
													? "'0000-00-00'"
													: "'0000-00-00 00:00:00'",
						'{reject_zero_in_date}' => $this->is_sql_mode_active( 'NO_ZERO_IN_DATE' ) ? 1 : 0,
						'{function_call}'       => $function_call,
						'{fallback}'            => $fallback,
					)
				);

UPSTREAM,
        'to' => "\t\t\t\t// mysql-sqlite-bridge: store-datetime. Check a date once, including expressions with side effects.\n"
            . "\t\t\t\t// Older PDO passes integers to a function in 32 bits. QUOTE preserves both the digits and the type.\n"
            . "\t\t\t\t\$quoted = PHP_VERSION_ID < 80400 || PHP_INT_SIZE < 8;\n"
            . "\t\t\t\treturn sprintf(\n"
            . "\t\t\t\t\t\"mysql_store_datetime(%s, %d, %d, %d, %d, %d, '%s', %d)\",\n"
            . "\t\t\t\t\t\$quoted ? \"QUOTE(\$translated_value)\" : \$translated_value, \$precision, \$is_strict_mode, \$this->is_sql_mode_active( 'TIME_TRUNCATE_FRACTIONAL' ),\n"
            . "\t\t\t\t\t\$this->is_sql_mode_active( 'NO_ZERO_DATE' ), \$this->is_sql_mode_active( 'NO_ZERO_IN_DATE' ), \$mysql_data_type, \$quoted\n"
            . "\t\t\t\t);\n",
    ],
    'ignore-invalid-dates' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tcase 'timestamp':\n\t\t\tcase 'year':\n",
        'to' => "\t\t\tcase 'timestamp':\n\t\t\tcase 'year':\n"
            . "\t\t\t\t// mysql-sqlite-bridge: ignore-invalid-dates.\n"
            . "\t\t\t\t\$is_strict_mode = \$is_strict_mode && \\MysqlSqliteBridge\\ColumnLimits::EVERYTHING !== \\MysqlSqliteBridge\\ColumnLimits::\$forgiven;\n",
    ],
    'insert-ignore-null' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$is_insert_from_select = 'insertQueryExpression' === \$node->rule_name;\n"
            . "\t\t\t\tif (\n"
            . "\t\t\t\t\t! \$is_strict_mode\n"
            . "\t\t\t\t\t&& ! \$is_auto_increment\n"
            . "\t\t\t\t\t&& \$is_insert_from_select\n"
            . "\t\t\t\t\t&& 'NO' === \$column['IS_NULLABLE']\n"
            . "\t\t\t\t) {\n"
            . "\t\t\t\t\t\$implicit_default = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$column['DATA_TYPE'] ] ?? null;\n"
            . "\t\t\t\t\tif ( null !== \$implicit_default ) {\n"
            . "\t\t\t\t\t\t\$value = sprintf( 'COALESCE(%s, %s)', \$value, \$this->quote_sqlite_value( \$implicit_default ) );\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t}\n",
        'to' => "\t\t\t\t\$is_insert_from_select = 'insertQueryExpression' === \$node->rule_name;\n"
            . "\t\t\t\t// mysql-sqlite-bridge: insert-supplied-id. Observe the computed id once, after zero has become NULL.\n"
            . "\t\t\t\tif ( \$is_auto_increment && null !== \$this->shim_insert ) {\n"
            . "\t\t\t\t\t\$value = sprintf( 'mysql_supplied_id(CAST(%s AS TEXT))', \$value );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t// mysql-sqlite-bridge: insert-ignore-null. IGNORE also supplies type defaults for VALUES and SET.\n"
            . "\t\t\t\tif (\n"
            . "\t\t\t\t\t( ( ! \$is_strict_mode && \$is_insert_from_select ) || \\MysqlSqliteBridge\\ColumnLimits::EVERYTHING === \\MysqlSqliteBridge\\ColumnLimits::\$forgiven )\n"
            . "\t\t\t\t\t&& ! \$is_auto_increment\n"
            . "\t\t\t\t\t&& 'NO' === \$column['IS_NULLABLE']\n"
            . "\t\t\t\t) {\n"
            . "\t\t\t\t\t\$implicit_default = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$column['DATA_TYPE'] ] ?? null;\n"
            . "\t\t\t\t\tif ( null !== \$implicit_default ) {\n"
            . "\t\t\t\t\t\t\$value = sprintf( 'COALESCE(%s, %s)', \$value, \\MysqlSqliteBridge\\ColumnLimits::implicit( \$column, \$this->quote_sqlite_value( \$implicit_default ) ) );\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t}\n",
    ],
    'update-ignore-null' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tif ( ! \$is_strict_mode && ! \$is_nullable && ! \$is_on_duplicate_key_update ) {\n"
            . "\t\t\t\t\$implicit_default = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$data_type ] ?? null;\n"
            . "\t\t\t\tif ( null !== \$implicit_default ) {\n"
            . "\t\t\t\t\t\$value = sprintf( 'COALESCE(%s, %s)', \$value, \$this->quote_sqlite_value( \$implicit_default ) );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t}\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: update-ignore-null.\n"
            . "\t\t\tif ( ! \$is_nullable && ( ( ! \$is_strict_mode && ! \$is_on_duplicate_key_update ) || \\MysqlSqliteBridge\\ColumnLimits::EVERYTHING === \\MysqlSqliteBridge\\ColumnLimits::\$forgiven ) ) {\n"
            . "\t\t\t\t\$implicit_default = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$data_type ] ?? null;\n"
            . "\t\t\t\tif ( null !== \$implicit_default ) {\n"
            . "\t\t\t\t\t\$value = sprintf( 'COALESCE(%s, %s)', \$value, \\MysqlSqliteBridge\\ColumnLimits::implicit( \$column_info, \$this->quote_sqlite_value( \$implicit_default ) ) );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t}\n",
    ],
    'insert-omitted-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\tif ( \$is_strict_mode ) {\n"
            . "\t\t\t\t\t\treturn false;\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\t\$is_nullable  = 'YES' === \$column['IS_NULLABLE'];\n",
        'to' => "\t\t\t\t\t// mysql-sqlite-bridge: insert-omitted-default.\n"
            . "\t\t\t\t\tif ( \\MysqlSqliteBridge\\Dates::automatic( \$column ) ) {\n"
            . "\t\t\t\t\t\treturn true;\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\tif ( \$is_strict_mode && 'enum' !== \$column['DATA_TYPE'] && \\MysqlSqliteBridge\\ColumnLimits::EVERYTHING !== \\MysqlSqliteBridge\\ColumnLimits::\$forgiven ) {\n"
            . "\t\t\t\t\t\treturn false;\n"
            . "\t\t\t\t\t}\n"
            . "\t\t\t\t\t\$is_nullable  = 'YES' === \$column['IS_NULLABLE'];\n",
    ],
    'insert-enum-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$default   = self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$column['DATA_TYPE'] ] ?? null;\n"
            . "\t\t\t\t\$fragment .= null === \$default ? 'NULL' : \$this->quote_sqlite_value( \$default );\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: insert-enum-default.\n"
            . "\t\t\t\tif ( \\MysqlSqliteBridge\\Dates::automatic( \$column ) ) {\n"
            . "\t\t\t\t\t\$fragment .= \$this->shim_timestamp( (int) \$column['DATETIME_PRECISION'] );\n"
            . "\t\t\t\t\tcontinue;\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$default = 'enum' === \$column['DATA_TYPE']\n"
            . "\t\t\t\t\t? \\MysqlSqliteBridge\\Functions::enumDefault( \$column['COLUMN_TYPE'] )\n"
            . "\t\t\t\t\t: self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$column['DATA_TYPE'] ] ?? null;\n"
            . "\t\t\t\t\$fragment .= null === \$default ? 'NULL' : \\MysqlSqliteBridge\\ColumnLimits::implicit( \$column, \$this->quote_sqlite_value( \$default ) );\n",
    ],
    'insert-value-count' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$select_list[] = 'column' . ( \$position + 1 );\n"
            . "\t\t\t}\n",
        'to' => "\t\t\t\t\$select_list[] = 'column' . ( \$position + 1 );\n"
            . "\t\t\t}\n"
            . "\t\t\t// mysql-sqlite-bridge: insert-value-count.\n"
            . "\t\t\t\$shim_default = function ( \$position, \$empty = false ) use ( \$columns, \$insert_list, \$is_strict_mode ) {\n"
            . "\t\t\t\tstatic \$by_name, \$defaults;\n"
            . "\t\t\t\t\$by_name ??= array_column( \$columns, null, 'COLUMN_NAME' );\n"
            . "\t\t\t\t\$column = \$by_name[ \$insert_list[ \$position ] ];\n"
            . "\t\t\t\tif ( null !== \$column['COLUMN_DEFAULT'] ) {\n"
            . "\t\t\t\t\treturn \$defaults[ \$position ] ??= \$this->format_sqlite_column_default( \$column );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\tif ( str_contains( \$column['EXTRA'], 'auto_increment' ) ) {\n"
            . "\t\t\t\t\treturn ! \$empty && \$this->is_sql_mode_active( 'NO_AUTO_VALUE_ON_ZERO' ) ? '0' : 'NULL';\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\tif ( 'YES' === \$column['IS_NULLABLE'] ) {\n"
            . "\t\t\t\t\treturn 'NULL';\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\t\$type = \$column['DATA_TYPE'];\n"
            . "\t\t\t\tif ( 'enum' === \$type ) {\n"
            . "\t\t\t\t\treturn \$this->quote_sqlite_value( \\MysqlSqliteBridge\\Functions::enumDefault( \$column['COLUMN_TYPE'] ) );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\tif ( \$is_strict_mode && \\MysqlSqliteBridge\\ColumnLimits::EVERYTHING !== \\MysqlSqliteBridge\\ColumnLimits::\$forgiven ) {\n"
            . "\t\t\t\t\tthrow new \\MysqlSqliteBridge\\QueryException( \"Field '\" . \$column['COLUMN_NAME'] . \"' doesn't have a default value\", 'HY000', 1364 );\n"
            . "\t\t\t\t}\n"
            . "\t\t\t\treturn \\MysqlSqliteBridge\\ColumnLimits::implicit( \$column, \$this->quote_sqlite_value( self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$type ] ?? null ) );\n"
            . "\t\t\t};\n"
            . "\t\t\tif ( 'insertFromConstructor' === \$node->rule_name ) {\n"
            . "\t\t\t\t\$shim_list = \$node->get_first_child_node( 'insertValues' )->get_first_child_node( 'valueList' );\n"
            . "\t\t\t\t\$shim_from = \\MysqlSqliteBridge\\Calls::insertValues( \$shim_list, count( \$insert_list ), null !== \$fields_node, \$this->translate(...), \$shim_default );\n"
            . "\t\t\t}\n",
    ],
    'insert-list-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$from          = \$this->translate( \$insert_values );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: insert-list-default.\n"
            . "\t\t\t\$from          = \$shim_from ?? \$this->translate( \$insert_values );\n",
    ],
    'insert-set-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$values[] = \$this->translate( \$update_element->get_first_child_node( 'expr' ) );\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: insert-set-default.\n"
            . "\t\t\t\t\$expr     = \$update_element->get_first_child_node( 'expr' );\n"
            . "\t\t\t\t\$values[] = \$expr ? \$this->translate( \$expr ) : \$shim_default( count( \$values ) );\n",
    ],
    'alter-original-types' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\tLOWER(COLUMN_NAME) AS COLUMN_NAME_LOWERCASE\n",
        'to' => "\t\t\t\t\tLOWER(COLUMN_NAME) AS COLUMN_NAME_LOWERCASE, COLUMN_TYPE\n",
    ],
    'alter-copy-types' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$this->recreate_table_from_information_schema( \$table_is_temporary, \$table_name, \$column_map );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: alter-copy-types. Only convert columns that changed type.\n"
            . "\t\t\t\$this->recreate_table_from_information_schema( \$table_is_temporary, \$table_name, \$column_map, array_column( \$column_names, 'COLUMN_TYPE', 'COLUMN_NAME_LOWERCASE' ), \$node );\n",
    ],
    'alter-copy-arguments' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t?array \$column_map = null\n"
            . "\t): void {\n",
        'to' => "\t\t?array \$column_map = null,\n"
            . "\t\tarray \$original_types = array(),\n"
            . "\t\t?WP_Parser_Node \$alter = null\n"
            . "\t): void {\n"
            . "\t\t// mysql-sqlite-bridge: alter-copy-arguments.\n",
    ],
    'alter-copy-columns' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t'SELECT COLUMN_NAME, DATA_TYPE FROM %s WHERE table_schema = ? AND table_name = ?',\n"
            . "\t\t\t\t\$this->quote_sqlite_identifier( \$columns_table )\n"
            . "\t\t\t),\n"
            . "\t\t\tarray( \$this->get_saved_db_name( \$this->main_db_name ), \$table_name )\n"
            . "\t\t)->fetchAll( PDO::FETCH_KEY_PAIR );\n",
        'to' => "\t\t\t\t'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, DATETIME_PRECISION, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLUMN_KEY, CHARACTER_MAXIMUM_LENGTH, NUMERIC_PRECISION, NUMERIC_SCALE FROM %s WHERE table_schema = ? AND table_name = ?',\n"
            . "\t\t\t\t\$this->quote_sqlite_identifier( \$columns_table )\n"
            . "\t\t\t),\n"
            . "\t\t\tarray( \$this->get_saved_db_name( \$this->main_db_name ), \$table_name )\n"
            . "\t\t)->fetchAll( PDO::FETCH_ASSOC );\n"
            . "\t\t// mysql-sqlite-bridge: alter-copy-columns. Share one read with the defaults for new columns.\n"
            . "\t\t\$shim_columns = array_change_key_case( array_column( \$column_types, null, 'COLUMN_NAME' ) );\n"
            . "\t\t// mysql-sqlite-bridge: append-nullable-column.\n"
            . "\t\tif ( null !== \$alter && \\MysqlSqliteBridge\\SchemaChanges::append( \$this->connection->get_pdo(), \$table_is_temporary, \$table_name, \$alter, \$shim_columns, self::DATA_TYPE_STRING_MAP ) ) {\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n"
            . "\t\t\$column_types = array_column( \$column_types, 'DATA_TYPE', 'COLUMN_NAME' );\n",
    ],
    'add-column-implicit-default' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$select_list[] = \$value;\n"
            . "\t\t}\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: alter-temporal-columns.\n"
            . "\t\t\tif ( isset( \$original_types[ \$old_name ] ) ) {\n"
            . "\t\t\t\t\$value = \\MysqlSqliteBridge\\ColumnLimits::convertTime( \$value, \$original_types[ \$old_name ], \$shim_columns[ strtolower( \$new_name ) ], \$this->cast_value_for_saving(...) );\n"
            . "\t\t\t}\n"
            . "\t\t\t\$select_list[] = \$value;\n"
            . "\t\t}\n"
            . "\t\t// mysql-sqlite-bridge: add-column-implicit-default.\n"
            . "\t\t\$shim_known = array_change_key_case( array_flip( \$column_map ) );\n"
            . "\t\tforeach ( \$shim_columns as \$shim_key => \$shim_column ) {\n"
            . "\t\t\tif ( isset( \$shim_known[ \$shim_key ] ) ) {\n"
            . "\t\t\t\tcontinue;\n"
            . "\t\t\t}\n"
            . "\t\t\tif ( \\MysqlSqliteBridge\\Dates::automatic( \$shim_column ) ) {\n"
            . "\t\t\t\t\$column_map[]  = \$shim_column['COLUMN_NAME'];\n"
            . "\t\t\t\t\$select_list[] = \$this->shim_timestamp( (int) \$shim_column['DATETIME_PRECISION'] );\n"
            . "\t\t\t\tcontinue;\n"
            . "\t\t\t}\n"
            . "\t\t\tif ( 'NO' !== \$shim_column['IS_NULLABLE'] || null !== \$shim_column['COLUMN_DEFAULT'] || 'auto_increment' === \$shim_column['EXTRA'] ) {\n"
            . "\t\t\t\tcontinue;\n"
            . "\t\t\t}\n"
            . "\t\t\t\$shim_type    = \$shim_column['DATA_TYPE'];\n"
            . "\t\t\t\$shim_default = 'enum' === \$shim_type\n"
            . "\t\t\t\t? \\MysqlSqliteBridge\\Functions::enumDefault( \$shim_column['COLUMN_TYPE'] )\n"
            . "\t\t\t\t: self::DATA_TYPE_IMPLICIT_DEFAULT_MAP[ \$shim_type ] ?? null;\n"
            . "\t\t\tif ( null === \$shim_default ) {\n"
            . "\t\t\t\tcontinue;\n"
            . "\t\t\t}\n"
            . "\t\t\t\$shim_default  = \$this->quote_sqlite_value( \$shim_default );\n"
            . "\t\t\t\$column_map[]  = \$shim_column['COLUMN_NAME'];\n"
            . "\t\t\t// The SQL mode decides whether a date may be zero. MySQL does not ask it for a TIMESTAMP.\n"
            . "\t\t\t\$select_list[] = 'timestamp' === \$shim_type\n"
            . "\t\t\t\t? \\MysqlSqliteBridge\\ColumnLimits::implicit( \$shim_column, \$shim_default )\n"
            . "\t\t\t\t: \$this->cast_value_for_saving( \$shim_type, \$shim_default, null, (int) \$shim_column['DATETIME_PRECISION'] );\n"
            . "\t\t}\n",
    ],
    // Upstream turns the word into AUTOINCREMENT everywhere, so a column with that name, such as the
    // one of information_schema.TABLES, is not found.
    'auto-increment-name' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\tcase WP_MySQL_Lexer::AUTO_INCREMENT_SYMBOL:\n\t\t\t\treturn 'AUTOINCREMENT';\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: auto-increment-name.\n",
    ],
    // Upstream leaves the lengths for later ("TODO: This is also a good place to implement checks for maximum column
    // lengths"). A column gets the CHECK constraint that refuses a text that is too long where its table is written
    // for SQLite, so every way of making the table again keeps it. And when the mode is not strict MySQL cuts the
    // text to its column: see MysqlSqliteBridge\ColumnLimits.
    'column-limit-check' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$rows[] = \$query;\n\t\t}\n\n\t\t// 6. Generate CREATE TABLE statement constraints, collect indexes.\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: column-limit-check.\n"
            . "\t\t\t\$rows[] = \$query . \\MysqlSqliteBridge\\ColumnLimits::check( \$column );\n\t\t}\n\n\t\t// 6. Generate CREATE TABLE statement constraints, collect indexes.\n",
    ],
    'column-default-length' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\t\$query .= ' DEFAULT ' . \$this->format_sqlite_column_default( \$column );\n",
        'to' => "\t\t\t\t\t// mysql-sqlite-bridge: column-default-length.\n"
            . "\t\t\t\t\t\$query .= ' DEFAULT ' . \$this->format_sqlite_column_default( \\MysqlSqliteBridge\\ColumnLimits::defined( \$column ) );\n",
    ],
    'insert-column-length' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "is_nullable, column_default, data_type, extra\n",
        'to' => "is_nullable, column_default, data_type, extra, character_maximum_length, column_type, datetime_precision, numeric_precision, numeric_scale\n",
    ],
    'insert-column-limit' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\t\$value             = \$this->cast_value_for_saving( \$column['DATA_TYPE'], \$identifier );\n",
        'to' => "\t\t\t\t// mysql-sqlite-bridge: insert-column-limit.\n"
            . "\t\t\t\t\$value             = \\MysqlSqliteBridge\\ColumnLimits::cut( \$this->cast_value_for_saving( \$column['DATA_TYPE'], \$identifier, null, (int) \$column['DATETIME_PRECISION'] ), \$column, \$is_strict_mode, \$position );\n",
    ],
    'update-column-length' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "is_nullable, data_type, column_default, extra\n",
        'to' => "is_nullable, data_type, column_default, extra, character_maximum_length, column_type, datetime_precision, numeric_precision, numeric_scale\n",
    ],
    'update-column-limit' => [
        'file' => 'sqlite/class-wp-mysql-on-sqlite.php',
        'from' => "\t\t\t\$value         = \$this->cast_value_for_saving( \$data_type, \$value, \$target_column );\n",
        'to' => "\t\t\t// mysql-sqlite-bridge: update-column-limit.\n"
            . "\t\t\t\$value         = \\MysqlSqliteBridge\\ColumnLimits::cut( \$this->cast_value_for_saving( \$data_type, \$value, \$target_column, (int) \$column_info['DATETIME_PRECISION'] ), \$column_info, \$is_strict_mode );\n",
    ],
];

/** @return array<string, array{file: string, from: string, to: string}> The pieces of a unified diff. */
function patches_in(string $diff): array
{
    $patches = [];
    $file = '';
    foreach (preg_split('~^(?=diff --git |@@ )~m', $diff) ?: [] as $part) {
        if (preg_match('~^\+\+\+ b/(.+)$~m', $part, $name) === 1) {
            $file = $name[1];
        } elseif (str_starts_with($part, '@@ ')) {
            $lines = array_slice(explode("\n", rtrim($part, "\n")), 1);
            $side = static fn (string $signs): string => implode('', array_map(static fn (string $line): string => substr($line, 1) . "\n", array_filter($lines, static fn (string $line): bool => str_contains($signs, $line[0] ?? ' '))));
            $patches['speed ' . count($patches) + 1] = ['file' => $file, 'from' => $side(' -'), 'to' => $side(' +')];
        }
    }

    return $patches;
}

/** @return array<string, array{file: string, from: string, to: string}> */
function translator_patches(): array
{
    return TRANSLATOR_PATCHES + patches_in((string) file_get_contents(__DIR__ . '/translator-speed.diff'));
}

function patch_translator(string $directory): array
{
    $version = @file_get_contents($directory . '/version.php');
    if ($version === false || !str_contains($version, "'" . TRANSLATOR_VERSION . "'")) {
        throw new RuntimeException("$directory does not hold version " . TRANSLATOR_VERSION . ' of the translator.');
    }

    $applied = [];
    foreach (translator_patches() as $name => $patch) {
        $file = $directory . '/' . $patch['file'];
        $source = (string) file_get_contents($file);
        if (str_contains($source, $patch['to'])) {
            continue;
        }
        if (substr_count($source, $patch['from']) !== 1) {
            throw new RuntimeException("Cannot apply \"$name\": the upstream text was not found exactly once in $file.");
        }
        $source = str_replace($patch['from'], $patch['to'], $source);
        file_put_contents($file, str_starts_with($source, TRANSLATOR_NOTICE) ? $source : TRANSLATOR_NOTICE . substr($source, strlen("<?php\n")));
        $applied[] = $name;
    }

    return $applied;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    if (!isset($argv[1])) {
        fwrite(STDERR, "Usage: php bin/patch-translator.php <translator directory>\n");
        exit(2);
    }
    try {
        $applied = patch_translator(rtrim($argv[1], '/'));
    } catch (RuntimeException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo $applied === [] ? "Translator already patched.\n" : 'Patched translator: ' . implode(', ', $applied) . ".\n";
}
