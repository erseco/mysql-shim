<?php

declare(strict_types=1);

const NAMES = [
    'utf8mb4_general_ci', 'utf8mb4_unicode_ci', 'utf8mb4_0900_ai_ci', 'utf8mb4_unicode_520_ci', 'utf8mb4_bin', 'utf8_unicode_ci',
    'utf8mb4_spanish_ci', 'utf8mb4_spanish2_ci', 'utf8mb4_es_0900_ai_ci', 'utf8mb4_es_trad_0900_ai_ci',
];

const LABELS = [
    '', 'A', 'a', 'a ', 'a  ', 'á', 'canción', 'Canción', 'cancion', 'educación', 'Educacion', 'árbol', 'arbol',
    'Málaga', 'Malaga', 'año', 'ano', 'niño', 'nino', 'pingüino', 'pinguino', 'José', 'Jose', 'Álvarez', 'Alvarez',
    'ß', 'ss', 'Straße', 'STRASSE', 'İ', 'i', 'I', 'ı', "i\u{307}", "Í\u{307}", "İ\u{307}", "i\u{307}\u{307}",
    'Ελλάδα', 'ελλαδα', 'ΟΣ', 'ος', 'οσ', 'كتاب', 'كِتاب', "e\u{301}", 'é', "A\0B", "a\0b",
    "A\0C", 'ñu', 'Nz', 'CH', 'çh', 'cz', 'llano', 'luz', 'Æ', 'AE', '東京', 'Zebra', '100', '2', '0', '01',
    '🚀', '😀', '🙂',
];

// Keep newer symbols separate from the common corpus. The first pair also occurs in the table fixture.
const EXTRA = [['ß', 'ss'], ['🫠', 'A'], ['🫶', 'A'], ['🫨', 'A'], ["\u{1C89}", "\u{1C8A}"]];

function signs(PDO $db, string $name): array
{
    $compare = $db->prepare("SELECT (? COLLATE $name > ?) - (? COLLATE $name < ?)");
    $signs = [];
    foreach (EXTRA as [$a, $b]) {
        $compare->execute([$a, $b, $a, $b]);
        $signs[] = (int) $compare->fetchColumn();
    }

    return $signs;
}

function verify(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function laws(array $matrix, string $name): void
{
    foreach ($matrix as $i => $row) {
        verify($row[$i] === 0, "Reflexivity in $name at $i");
        foreach ($row as $j => $cmp) {
            verify($cmp === -$matrix[$j][$i], "Antisymmetry in $name at $i/$j");
            if ($cmp <= 0) {
                foreach ($matrix[$j] as $k => $other) {
                    if ($other <= 0 && $row[$k] > 0) {
                        throw new RuntimeException("Transitivity in $name at $i/$j/$k");
                    }
                }
            }
        }
    }
}

/** SQLite LIKE bypasses the selected comparator. Check the bridge's SQL rewrite separately. */
function likeMatches(callable $ids): array
{
    $matched = [];
    foreach (['%cion', 'ano', 'a', 'ss'] as $pattern) {
        $matched[$pattern] = $ids("SELECT id FROM words WHERE label LIKE '$pattern' ORDER BY id");
    }

    return $matched;
}

function rewrittenLike(string $name): array
{
    $engine = MysqlShim\Engine::open(':memory:');
    $charset = $name === 'utf8_unicode_ci' ? 'utf8' : 'utf8mb4';
    $engine->query("CREATE TABLE words (id INT PRIMARY KEY, label VARCHAR(64) CHARACTER SET $charset COLLATE $name NOT NULL)");
    $insert = $engine->pdo()->prepare('INSERT INTO words VALUES (?, ?)');
    foreach ($charset === 'utf8' ? array_slice(LABELS, 0, -3) : LABELS as $id => $text) {
        $insert->execute([$id, $text]);
    }

    return likeMatches(static fn (string $sql): array => array_map('intval', array_column($engine->query($sql)->rows, 0)));
}

/** SQL shared by real reference servers and SQLite. Every name comes from a fixed test list. */
function exercise(PDO $db, string $name, bool $server = false): array
{
    $mb3 = $name === 'utf8_unicode_ci';
    $labels = $mb3 ? array_slice(LABELS, 0, -3) : LABELS;
    $type = $server ? 'VARCHAR(64) CHARACTER SET ' . ($mb3 ? 'utf8' : 'utf8mb4') : 'TEXT';
    $db->exec("CREATE TEMPORARY TABLE words (id INTEGER PRIMARY KEY, label $type COLLATE $name NOT NULL)");
    $db->exec("CREATE TEMPORARY TABLE unique_words (id INTEGER PRIMARY KEY, label $type COLLATE $name NOT NULL UNIQUE)");
    $insert = $db->prepare('INSERT INTO words VALUES (?, ?)');
    $unique = $db->prepare('INSERT INTO unique_words VALUES (?, ?)');
    $accepted = [];
    foreach ($labels as $i => $text) {
        $insert->execute([$i, $text]);
        try {
            $unique->execute([$i, $text]);
            $accepted[] = $i;
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000' || (int) $error->errorInfo[1] !== ($server ? 1062 : 19)) {
                throw $error;
            }
        }
    }
    // MySQL cannot open a TEMPORARY table twice in one SELECT.
    $db->exec("CREATE TEMPORARY TABLE peers (id INTEGER PRIMARY KEY, label $type COLLATE $name NOT NULL)");
    $db->exec('INSERT INTO peers SELECT * FROM words');
    $ids = static fn (string $sql): array => array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    $matrix = array_chunk($ids('SELECT (a.label > b.label) - (a.label < b.label)
        FROM words a CROSS JOIN peers b ORDER BY a.id, b.id'), count($labels));
    laws($matrix, $name);
    $lookup = "SELECT id FROM words WHERE label = 'ano' ORDER BY id";
    $order = 'SELECT id FROM words ORDER BY label, id';
    $answers = [
        'comparison' => $matrix,
        'order' => $ids($order),
        'where' => $ids($lookup),
        'join' => $db->query('SELECT a.id, b.id FROM words a JOIN peers b ON a.label = b.label ORDER BY a.id, b.id')->fetchAll(PDO::FETCH_NUM),
        'distinct' => (int) $db->query('SELECT COUNT(DISTINCT label) FROM words')->fetchColumn(),
        'groups' => $db->query('SELECT MIN(id), COUNT(*) FROM words GROUP BY label ORDER BY MIN(id)')->fetchAll(PDO::FETCH_NUM),
        'unique' => $accepted,
        'like' => likeMatches($ids),
    ];
    $db->exec('CREATE INDEX by_label ON words(label)');
    $answers['indexed'] = $ids($lookup);
    verify($answers['where'] === $answers['indexed'] && $answers['order'] === $ids($order), "Index mismatch in $name");
    verify($answers['distinct'] === count($accepted) && count($answers['groups']) === count($accepted), "Cardinality in $name");
    if (!$server) {
        $plan = $db->query("EXPLAIN QUERY PLAN $lookup")->fetch(PDO::FETCH_ASSOC);
        verify(str_contains($plan['detail'], 'SEARCH') && str_contains($plan['detail'], 'by_label'), "No index lookup in $name");
    }
    $db->exec('DROP TABLE unique_words');
    $db->exec('DROP TABLE peers');
    $db->exec('DROP TABLE words');

    return $answers;
}
