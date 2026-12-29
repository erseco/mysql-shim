<?php

declare(strict_types=1);

/**
 * Statements of FacturaScripts, as MysqlQueries writes them for the charset and the collation of its installer.
 */
$variants = 'CREATE TABLE variantes (`codbarras` varchar(20), `coste` double precision DEFAULT 0, `idproducto` integer NOT NULL, `idvariante` integer NOT NULL AUTO_INCREMENT,'
    . ' `precio` double precision DEFAULT 0, `referencia` varchar(30) NOT NULL, `stockfis` double precision DEFAULT 0, PRIMARY KEY (idvariante){key})'
    . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;';
$variant = static fn (string $reference, string $price = '0'): string => "INSERT INTO variantes (codbarras,coste,idproducto,precio,referencia,stockfis) VALUES (NULL,0,1,$price,'$reference',0);";
$lines = 'CREATE TABLE lineasfacturascli (`cantidad` double precision NOT NULL DEFAULT 0, `dtopor` double precision NOT NULL DEFAULT 0, `idfactura` integer NOT NULL,'
    . ' `idlinea` integer NOT NULL AUTO_INCREMENT, `iva` double precision NOT NULL DEFAULT 0, `pvptotal` double precision NOT NULL DEFAULT 0,'
    . ' `pvpunitario` double precision NOT NULL DEFAULT 0, `referencia` varchar(30), PRIMARY KEY (idlinea)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;';

return [
    'the reference of a product is unique whatever its case and its accents' => [
        'origin' => 'FacturaScripts 2026.85, Core/Table/variantes.xml (uniq_variantes_referencia) and Variante::test(), with the collation of the installer',
        'gaps' => ['unicode-equality'],
        'variants' => ['unique' => ['{key}' => ', CONSTRAINT uniq_variantes_referencia UNIQUE (referencia)'], 'scan' => ['{key}' => '']],
        'steps' => [
            $variants,
            $variant('CAMISETA-ÑU', '12.5'),
            'SELECT LAST_INSERT_ID() as num;',
            $variant('camiseta-ñu'),
            $variant('Camiseta-Nu'),
            $variant('CAFÉ-01', '3.2'),
            $variant('cafe-01'),
            $variant('CAFE-02'),
            'SELECT LAST_INSERT_ID() as num;',
            'SELECT idvariante, referencia FROM variantes ORDER BY idvariante ASC;',
            "SELECT * FROM variantes WHERE referencia = 'camiseta-nu';",
            "SELECT referencia FROM variantes WHERE referencia IN ('cafe-01','CAFE-02') ORDER BY referencia ASC;",
            "SELECT referencia FROM variantes WHERE referencia != 'CAFE-01' ORDER BY idvariante ASC;",
            'SELECT COUNT(DISTINCT referencia) as total FROM variantes;',
            "UPDATE variantes SET precio = 4 WHERE referencia = 'café-01';",
            'SELECT referencia, precio FROM variantes ORDER BY idvariante ASC;',
        ],
    ],
    'a reference that is longer than its column' => [
        'origin' => 'FacturaScripts 2026.85, Core/Table/variantes.xml: referencia is character varying(30) and codbarras character varying(20)',
        'gaps' => ['column-limits', 'warnings'],
        'steps' => [
            strtr($variants, ['{key}' => ', CONSTRAINT uniq_variantes_referencia UNIQUE (referencia)']),
            $variant('REF-0001'),
            // 30 characters fit, also when they take more bytes. 31 do not.
            $variant(str_repeat('Ñ', 30)),
            $variant(str_repeat('A', 31)),
            $variant(str_repeat('😀', 31)),
            "INSERT INTO variantes (idproducto,referencia) VALUES (1,'REF-0002'), (1,'" . str_repeat('B', 31) . "'), (1,'REF-0003');",
            "UPDATE variantes SET referencia = CONCAT(referencia, '" . str_repeat('-', 30) . "') WHERE referencia = 'REF-0001';",
            "INSERT INTO variantes (idproducto,referencia) SELECT 1, CONCAT(referencia, '" . str_repeat('+', 30) . "') FROM variantes WHERE referencia = 'REF-0001';",
            // Spaces after the limit are cut, and the rest is a warning with INSERT IGNORE.
            "INSERT INTO variantes (idproducto,referencia) VALUES (1,'" . str_repeat('C', 30) . "   ');",
            'SHOW WARNINGS;',
            "INSERT IGNORE INTO variantes (idproducto,referencia) VALUES (1,'" . str_repeat('D', 31) . "');",
            'SHOW WARNINGS;',
            'SELECT idvariante, referencia, CHAR_LENGTH(referencia) AS chars, LENGTH(referencia) AS bytes FROM variantes ORDER BY idvariante ASC;',
        ],
    ],
    'what does not fit is cut when the mode is not strict' => [
        'origin' => 'FacturaScripts 2026.85, the same table on a server without STRICT_TRANS_TABLES, which hosting providers still have',
        'gaps' => ['column-limits', 'warnings', 'alter-affected-rows'],
        'mode' => 'NO_ENGINE_SUBSTITUTION',
        'steps' => [
            strtr($variants, ['{key}' => '']),
            $variant(str_repeat('A', 31)),
            'SHOW WARNINGS;',
            "UPDATE variantes SET codbarras = '" . str_repeat('9', 25) . "';",
            'SELECT referencia, codbarras FROM variantes;',
            'ALTER TABLE variantes MODIFY `referencia` varchar(10) NOT NULL;',
            'SELECT referencia FROM variantes;',
        ],
    ],
    'the totals of an invoice' => [
        'origin' => 'FacturaScripts 2026.85, Core/Table/lineasfacturascli.xml, whose amounts are double precision, and the sums of Calculator and Subcuenta',
        'gaps' => ['servers-disagree'],
        'steps' => [
            $lines,
            "INSERT INTO lineasfacturascli (cantidad,dtopor,idfactura,iva,pvptotal,pvpunitario,referencia) VALUES (3,10,1,21,53.973,19.99,'REF-0001');",
            'SELECT LAST_INSERT_ID() as num;',
            "INSERT INTO lineasfacturascli (cantidad,dtopor,idfactura,iva,pvptotal,pvpunitario,referencia) VALUES (0.001,0,1,10,1.234567891,1234.567891,'REF-0002');",
            'INSERT INTO lineasfacturascli (cantidad,dtopor,idfactura,iva,pvptotal,pvpunitario,referencia) VALUES (-2,0,1,4,-15,7.5,NULL);',
            'INSERT INTO lineasfacturascli (cantidad,dtopor,idfactura,iva,pvptotal,pvpunitario,referencia) VALUES (1,0,2,21,0.1,0.1,NULL), (1,0,2,21,0.2,0.2,NULL);',
            'SELECT cantidad, dtopor, iva, pvptotal, pvpunitario FROM lineasfacturascli ORDER BY idlinea ASC;',
            'SELECT idfactura, SUM(pvptotal) AS neto, SUM(pvptotal * iva / 100) AS totaliva, COUNT(*) AS lineas FROM lineasfacturascli GROUP BY idfactura ORDER BY idfactura ASC;',
            'SELECT COALESCE(SUM(pvptotal), 0) as debe, COALESCE(SUM(dtopor), 0) as haber FROM lineasfacturascli WHERE idfactura = 2;',
            'SELECT ROUND(SUM(pvptotal), 2) AS neto, ROUND(SUM(pvptotal * iva / 100), 2) AS totaliva FROM lineasfacturascli WHERE idfactura = 1;',
            'SELECT ROUND(pvptotal * iva / 100, 2) AS cuota, ROUND(cantidad * pvpunitario * (100 - dtopor) / 100, 5) AS total FROM lineasfacturascli ORDER BY idlinea ASC;',
            'SELECT idlinea FROM lineasfacturascli WHERE pvptotal = 0.1 OR pvpunitario = 0.2 ORDER BY idlinea ASC;',
            'SELECT SUM(cantidad) AS total FROM lineasfacturascli WHERE referencia IS NULL;',
        ],
    ],
    'amounts in DECIMAL columns keep their scale' => [
        'origin' => 'FacturaScripts 2026.85 plugins that declare numeric(12,2) amounts, and any application that stores money in DECIMAL',
        'gaps' => ['decimal-display', 'result-types', 'column-limits', 'servers-disagree'],
        'steps' => [
            'CREATE TABLE pagos (`id` integer NOT NULL AUTO_INCREMENT, `importe` numeric(12,2) NOT NULL DEFAULT 0, `tasaconv` numeric(15,6) NOT NULL DEFAULT 1, `gastos` numeric(12,2),'
                . ' PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;',
            'INSERT INTO pagos (importe,tasaconv,gastos) VALUES (53.97,1,0), (1.23,1234.567891,NULL), (-15,7.5,2.5), (0.10,0.1,0.10), (100,1,10);',
            'SELECT importe, tasaconv, gastos FROM pagos ORDER BY id ASC;',
            'SELECT SUM(importe) AS total, AVG(importe) AS media, MIN(importe) AS menor, MAX(tasaconv) AS mayor, SUM(gastos) AS gastos FROM pagos;',
            'SELECT importe * 2 AS doble, importe / 3 AS tercio, importe + tasaconv AS suma, importe * tasaconv AS producto FROM pagos ORDER BY id ASC;',
            'SELECT ROUND(importe * tasaconv, 2) AS convertido, ROUND(importe / 3, 2) AS tercio, ROUND(importe) AS entero, ROUND(importe, 1) AS decima FROM pagos ORDER BY id ASC;',
            'SELECT SUM(importe) - SUM(COALESCE(gastos, 0)) AS saldo, SUM(importe - COALESCE(gastos, 0)) AS neto FROM pagos;',
            "SELECT CONCAT(importe, ' EUR') AS texto, CAST(importe AS CHAR) AS cadena, COALESCE(gastos, 0) AS gastos, IF(importe > 0, importe, 0) AS positivo FROM pagos ORDER BY id ASC;",
            "SELECT importe FROM pagos WHERE importe = 53.97 OR importe = '0.1' ORDER BY id ASC;",
            'SELECT ROUND(2.5) AS a, ROUND(-2.5) AS b, ROUND(1.005, 2) AS c, ROUND(2.675, 2) AS d, ROUND(1.45, 1) AS e, TRUNCATE(1.999, 2) AS f, 0.1 + 0.2 AS g, 10 / 4 AS h, 3 * 1.10 AS i;',
            // More decimals than the column has are rounded, and what is too big is refused.
            "INSERT INTO pagos (importe,tasaconv) VALUES (1.005,1.0000005), (2.675,2.9999995), ('3.10','4.50');",
            'SELECT importe, tasaconv FROM pagos WHERE id > 5 ORDER BY id ASC;',
            'INSERT INTO pagos (importe) VALUES (12345678901.23);',
            'UPDATE pagos SET gastos = 99999999999 WHERE id = 1;',
            'SELECT COUNT(*) AS total, SUM(importe) AS importe FROM pagos;',
        ],
    ],
    'a table that is created inside a transaction' => [
        'origin' => 'FacturaScripts 2026.85, MysqlEngine::beginTransaction() with the tables that DbUpdater creates when a model is first used',
        'steps' => [
            'CREATE TABLE series (`codserie` varchar(4) NOT NULL, `descripcion` varchar(100), PRIMARY KEY (codserie)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;',
            'START TRANSACTION;',
            "INSERT INTO series (codserie,descripcion) VALUES ('A','General');",
            'CREATE TABLE almacenes (`codalmacen` varchar(4) NOT NULL, `nombre` varchar(100), PRIMARY KEY (codalmacen)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci;',
            "INSERT INTO almacenes (codalmacen,nombre) VALUES ('ALG','General');",
            'ROLLBACK;',
            'SELECT codserie FROM series;',
            'SELECT codalmacen FROM almacenes;',
            'START TRANSACTION;',
            "INSERT INTO series (codserie,descripcion) VALUES ('R','Rectificativas');",
            'ROLLBACK;',
            'START TRANSACTION;',
            "INSERT INTO series (codserie,descripcion) VALUES ('S','Simplificadas');",
            'COMMIT;',
            'SELECT codserie FROM series ORDER BY codserie ASC;',
        ],
    ],
];
