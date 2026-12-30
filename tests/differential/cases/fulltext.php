<?php

declare(strict_types=1);

/**
 * MATCH … AGAINST as the search of Moodle, of Omeka S and of a site of its own use it: what it finds, in which order,
 * and with which relevance. The rows are written one by one: after an INSERT of several, MySQL counts the rows of the
 * table with an estimate until the next ANALYZE TABLE, and the relevance depends on that count.
 */
$articles = [
    'CREATE TABLE articles (id INT PRIMARY KEY, title VARCHAR(200), body TEXT, FULLTEXT KEY articles_ft (title, body)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ...array_map(
        static fn (array $article): array => ['INSERT INTO articles (id, title, body) VALUES (?, ?, ?)', $article],
        [
            [1, 'apple banana', 'apple banana cherry'],
            [2, 'apple orange', 'apple orange'],
            [3, 'apple', 'apple apple apple apple'],
            [4, 'banana orange', 'banana orange kiwi'],
            [5, "O'Brien", 'brown orange'],
            [6, 'pineapple', 'pineapple applesauce'],
            [7, 'apple pie', 'an apple a day'],
            [8, 'orange', 'orange orange apple'],
            [9, 'kiwi', 'it is a kiwi'],
            [10, 'Café José', 'un thé à la menthe'],
            [11, 'well-known', "don't tell 日本語"],
            [12, 'Привет мир', 'foo_bar x_1 2024-01 123'],
        ],
    ),
    // A row without a title, and one without anything.
    'INSERT INTO articles (id, title, body) VALUES (13, NULL, \'The cherry and the banana\')',
    'INSERT INTO articles (id, title, body) VALUES (14, NULL, NULL)',
];
$boolean = 'SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC, id';
$natural = 'SELECT id, MATCH (title, body) AGAINST (?) AS score FROM articles WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id';
/** @var \Closure(string, string...): list<string|array{string, list<int|string>}> $fruits A table with one row for each text, written one by one. */
$fruits = static fn (string $table, string ...$bodies): array => [
    'CREATE TABLE ' . $table . ' (id INT PRIMARY KEY, body TEXT, n INT DEFAULT 0, FULLTEXT KEY ' . $table . '_ft (body)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ...array_map(static fn (int $i, string $body): array => ['INSERT INTO ' . $table . ' (id, body) VALUES (?, ?)', [$i + 1, $body]], array_keys($bodies), $bodies),
];
/** Two tables with the same index and one without it. */
$titles = [
    'CREATE TABLE posts (id INT PRIMARY KEY, title VARCHAR(100), n INT DEFAULT 0, FULLTEXT KEY posts_ft (title)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'CREATE TABLE pages (id INT PRIMARY KEY, title VARCHAR(100), FULLTEXT KEY pages_ft (title)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    'CREATE TABLE plain (id INT PRIMARY KEY, title VARCHAR(100)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ...array_map(static fn (array $row): array => ['INSERT INTO posts (id, title) VALUES (?, ?)', $row], [[1, 'apple post'], [2, 'pear post'], [3, 'apple apple'], [4, 'kiwi plum']]),
    ...array_map(static fn (array $row): array => ['INSERT INTO pages (id, title) VALUES (?, ?)', $row], [[1, 'apple post'], [2, 'plum page'], [3, 'plum plum']]),
    ...array_map(static fn (array $row): array => ['INSERT INTO plain (id, title) VALUES (?, ?)', $row], [[1, 'apple post'], [2, 'pear'], [3, 'plum'], [4, 'kiwi']]),
];
/** @var \Closure(string, list<string>): list<array{string, list<string>}> $each One statement for each search, which it has twice. */
$each = static fn (string $sql, array $searches): array => array_map(static fn (string $search): array => [$sql, [$search, $search]], $searches);

return [
    'a boolean search and its operators' => [
        'origin' => 'Shared: MATCH (…) AGAINST (? IN BOOLEAN MODE) as a filter and as a value, as Moodle and a search form send it',
        // MariaDB writes the zeros of a rounded relevance.
        'gaps' => ['servers-disagree'],
        'steps' => [
            ...$articles,
            ...$each($boolean, [
                'apple', '+apple', '-apple', '~apple', '<apple', '>apple', '+apple +banana', '+apple -banana', 'apple -banana', '-banana apple', '+apple banana', 'banana +apple',
                '+kiwi banana apple', '+zzz apple', 'apple +zzz', '-apple -banana', '-apple apple', 'apple -apple', '~apple apple', 'apple ~apple', 'apple ~banana', '+apple ~banana',
                '>apple <apple', '<apple >apple', '>apple >apple', '<apple ~apple', '+apple <banana', '+apple >banana', '<apple +banana +cherry', 'apple apple apple', 'kiwi banana apple',
                // A word that the index does not have: it is too short, or a stop word.
                'the', '+the apple', '-the apple', 'an apple', '+an apple', 'Apple +BANANA', '+café', 'JOSE', 'thé', '+THÉ', 'mir привет',
            ]),
            // The relevance rounded, as a filter with a threshold, and counted.
            ['SELECT id, ROUND(MATCH (title, body) AGAINST (? IN BOOLEAN MODE), 4) AS score FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC, id', ['+apple banana', '+apple banana']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) > 0.5 ORDER BY id', ['apple banana kiwi']],
            ['SELECT COUNT(*) FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE)', ['apple -banana']],
            ['SELECT id FROM articles WHERE NOT MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY id', ['apple orange']],
            ['SELECT id, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS score FROM articles ORDER BY id', ['<apple >kiwi ~banana']],
            'SELECT id FROM articles WHERE MATCH (title, body) AGAINST (NULL IN BOOLEAN MODE) ORDER BY id',
        ],
    ],
    'a boolean search with groups' => [
        'origin' => 'Shared: the parentheses of a boolean search, also one inside another, and the operators before them',
        'steps' => [
            ...$articles,
            ...$each($boolean, [
                '(apple)', '(apple banana)', '+(apple banana)', '-(apple banana)', '+apple +(banana orange)', '+apple +(>banana <orange)', '+(apple banana) -(orange kiwi)',
                '+(+apple +banana) orange', '+((apple banana) kiwi) -cherry', '(+apple -banana) kiwi', '(apple banana) (orange kiwi)', '(+apple) (+kiwi)', '+apple (-banana)',
                '+(apple -banana)', 'apple (+banana)', '+apple (+banana)', '(apple ~banana)', '(apple) ~(banana)', '>(apple banana) orange', '<(apple banana) orange',
                '+(>apple <kiwi) banana', 'apple -(banana orange)', '-(banana) apple', '+()', '()', '(()) apple', '+(zzz) apple', '+(apple) +(zzz) +(banana)', '~(apple) apple',
                '(-apple) apple', '+(>(apple) <(kiwi))', 'apple(banana)', '+(apple +(banana -(cherry)))',
                // A word of digits is a word like any other.
                '(2024) apple', '+(123 apple) -(banana)', '+(2024 привет) >(123)',
            ]),
        ],
    ],
    'the start of a word, and a phrase' => [
        'origin' => 'Shared: word* and "some words" in a boolean search',
        'steps' => [
            ...$articles,
            ...$each($boolean, [
                'app*', 'apple*', '+app* +ban*', '-app* orange', '~app* apple', '<apple >app*', 'app app*', 'kiw*', 'zzz*', 'caf*', 'при*', '*apple', '+*app', '*app*', 'apple,ban*', '12*',
                '"apple banana"', '"banana apple"', '"apple pie"', '"an apple"', '"apple a day"', '"apple day"', '"the cherry"', '"cherry and the banana"', '"the"', '"apple"', '"apple apple"',
                '"apple zzz" apple', '"zzz apple" apple', '"apple banana" apple', '+"apple banana" +cherry', '+"the" apple', '+"" apple', '-"the" apple', '+" " apple', '+"zzz" apple',
                '-"apple banana" apple', '~"apple banana" apple', '<"apple banana" apple', '>"apple banana" apple', '+kiwi +"apple banana"', '"apple pie" "an apple"', '"orange apple"',
                '"well known"', '"well-known"', '"thé à la menthe"', '"the a la menthe"', '"café josé"', '"apple', 'apple"', '""', '"apple"banana',
            ]),
        ],
    ],
    'what a boolean search takes for a word' => [
        'origin' => 'Shared: the texts that a visitor types in a search box, with their punctuation, digits and other alphabets',
        // MariaDB looks for "o'brien" as two words where MySQL looks for one that no row has.
        'gaps' => ['servers-disagree'],
        'steps' => [
            ...$articles,
            ...$each($boolean, [
                '+ apple', '- apple banana', 'apple-banana', 'apple+banana', 'apple~banana', 'apple<banana', 'apple>banana', 'apple*banana', 'apple%banana', '%',
                "+o'neil", "+o'brien", "o'br*", "o'bri*", "+don't tell", "-don't tell", '+apple,banana', '-apple,banana kiwi', 'kiwi -apple,banana', 'apple,a,banana', 'a,apple',
                '+well-known', 'foo_bar', '+foo', '2024-01', '123', '+123 +foo_bar', 'x_1', '+&', '+rock +& +roll', '日本語', '日*', "+apple\tbanana", "\tkiwi", "+apple\nbanana",
            ]),
        ],
    ],
    'a search in natural language, sorted by its relevance' => [
        'origin' => 'Omeka S and a site of its own: MATCH (…) AGAINST (?) in the WHERE and in the ORDER BY, with the id to break a tie',
        'gaps' => ['servers-disagree'],
        'steps' => [
            ...$articles,
            ...$each($natural, [
                'apple', 'apple banana', 'banana apple orange kiwi cherry', 'apple apple', 'zzz', '', 'APPLE Banana', 'cafe', 'JOSÉ', 'the', 'an', 'it is a', 'foo_bar', 'foo', '123',
                '2024-01', 'привет', 'well-known', "don't", 'menthe the',
                // Only the quotes and a star on its own mean something here.
                '+apple -banana', '(apple) ~banana', '"apple banana"', '"apple banana" kiwi', 'app*', 'app *', 'kiw * banana', '* kiwi', '*kiwi', '**', '*', 'kiwi * *', '@ % "',
            ]),
            ['SELECT id, ROUND(MATCH (title, body) AGAINST (?), 4) AS score FROM articles WHERE MATCH (title, body) AGAINST (?) ORDER BY MATCH (title, body) AGAINST (?) DESC, id LIMIT 3', ['apple banana', 'apple banana', 'apple banana']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY MATCH (title, body) AGAINST (? IN NATURAL LANGUAGE MODE) DESC, id DESC', ['orange kiwi', 'orange kiwi']],
            ['SELECT a.id FROM articles a WHERE MATCH (a.title, a.body) AGAINST (?) > 0.3 ORDER BY MATCH (a.title, a.body) AGAINST (?) DESC, a.id', ['apple banana kiwi', 'apple banana kiwi']],
            ['SELECT id, MATCH (title, body) AGAINST (?) AS fruit, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS both_of_them FROM articles ORDER BY fruit DESC, id LIMIT 4', ['apple', '+apple +orange']],
            ['SELECT COUNT(*), ROUND(MAX(MATCH (title, body) AGAINST (?)), 4), ROUND(SUM(MATCH (title, body) AGAINST (?)), 4) FROM articles', ['apple', 'apple']],
            'SELECT id FROM articles WHERE MATCH (title, body) AGAINST (NULL) ORDER BY id',
            'SELECT id, MATCH (title, body) AGAINST (NULL) FROM articles WHERE id < 3 ORDER BY id',
        ],
    ],
    'the mistakes of a search' => [
        'origin' => 'Shared: what the servers refuse of a search, also when no row is looked at',
        'gaps' => ['servers-disagree'],
        'steps' => [
            ...$articles,
            'CREATE TABLE notes (id INT PRIMARY KEY, title VARCHAR(200), FULLTEXT KEY notes_ft (title)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ...$each($boolean, [
                '+', '-', '~', '<', '>', 'apple +', '++apple', '+-apple', '+apple +-banana', '<>apple', '+(apple', 'apple)', ')', '(', '(()', '(apple (banana)', '+)', '*', 'apple**',
                '"apple banana"*', '@', 'apple@2', '+"apple banana"@', '"apple banana"@x', '"apple banana"@2x', '"apple banana"@+',
            ]),
            ...$each($natural, ['"apple banana" *', 'kiwi * *']),
            // No row is looked at.
            ['SELECT id FROM notes WHERE MATCH (title) AGAINST (? IN BOOLEAN MODE)', ['+']],
            ['SELECT id FROM articles WHERE id = 99 AND MATCH (title, body) AGAINST (? IN BOOLEAN MODE)', ['apple)']],
            ['SELECT id FROM notes WHERE MATCH (title) AGAINST (? IN BOOLEAN MODE)', ['+(apple) ok']],
            // The words must be the same for every row.
            'SELECT id FROM articles WHERE MATCH (title, body) AGAINST (title) ORDER BY id',
            'SELECT id FROM articles WHERE MATCH (title, body) AGAINST (CONCAT(\'app\', \'le\')) ORDER BY id',
            // MySQL takes 32 groups in a search, and MariaDB as many as fit one inside another.
            ...$each($boolean, [implode(' ', array_fill(0, 32, '(apple)')), implode(' ', array_fill(0, 33, '(apple)')), str_repeat('(', 33) . 'apple' . str_repeat(')', 33)]),
            // A phrase takes 128 words.
            ...$each($boolean, ['"' . implode(' ', array_fill(0, 128, 'apple')) . '"', '"' . implode(' ', array_fill(0, 129, 'apple')) . '"']),
            // A mistake in words that are only known when the rows are read, in a statement that counts, sorts or writes.
            "SET @words = '+apple +'",
            'SELECT COUNT(*) FROM articles WHERE MATCH (title, body) AGAINST (@words IN BOOLEAN MODE)',
            'SELECT id FROM articles WHERE MATCH (title, body) AGAINST (CONCAT(\'+apple \', \'+\') IN BOOLEAN MODE) ORDER BY id DESC',
            'SELECT MAX(MATCH (title, body) AGAINST (@words IN BOOLEAN MODE)) FROM articles',
            'UPDATE articles SET title = \'changed\' WHERE MATCH (title, body) AGAINST (@words IN BOOLEAN MODE)',
            'DELETE FROM articles WHERE MATCH (title, body) AGAINST (@words IN BOOLEAN MODE)',
            'SELECT COUNT(*) FROM articles',
            'SELECT COUNT(*) FROM articles WHERE title = \'changed\'',
        ],
    ],
    'the columns of MATCH and the index that has them' => [
        'origin' => 'Shared: a table with two full-text indexes, another one with the same columns, and one without an index',
        'steps' => [
            ...$articles,
            'ALTER TABLE articles ADD FULLTEXT KEY articles_title (title)',
            // After it MySQL only estimates how many rows the table has, and the relevance of a word depends on that number.
            'ANALYZE TABLE articles',
            'CREATE TABLE drafts (id INT PRIMARY KEY, title VARCHAR(200), body TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ['INSERT INTO drafts (id, title, body) VALUES (?, ?, ?)', [1, 'banana', 'banana banana']],
            ['INSERT INTO drafts (id, title, body) VALUES (?, ?, ?)', [2, 'apple', 'kiwi']],
            // Each index counts its own words.
            ['SELECT id, MATCH (title) AGAINST (?) AS score FROM articles WHERE MATCH (title) AGAINST (?) ORDER BY score DESC, id', ['apple banana', 'apple banana']],
            ['SELECT id, MATCH (body, title) AGAINST (?) AS score FROM articles WHERE MATCH (body, title) AGAINST (?) ORDER BY score DESC, id', ['apple banana', 'apple banana']],
            ['SELECT id, MATCH (title) AGAINST (? IN BOOLEAN MODE) AS in_title, MATCH (title, body) AGAINST (? IN BOOLEAN MODE) AS anywhere FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY id', ['kiwi', 'kiwi', 'kiwi']],
            ['SELECT `a`.`id` FROM `articles` AS `a` WHERE MATCH (`a`.`title`, `a`.`body`) AGAINST (?) ORDER BY `a`.`id`', ['cherry']],
            ['SELECT articles.id FROM articles WHERE MATCH (articles.title, articles.body) AGAINST (?) ORDER BY articles.id', ['cherry']],
            ['SELECT found.id FROM (SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE)) found ORDER BY found.id DESC', ['+banana -orange']],
            ['SELECT a.id, d.id FROM articles a JOIN drafts d ON d.title = a.title WHERE MATCH (a.title, a.body) AGAINST (?) ORDER BY a.id', ['apple']],
            // No index has exactly these columns.
            ['SELECT id FROM articles WHERE MATCH (body) AGAINST (?)', ['apple']],
            ['SELECT id FROM drafts WHERE MATCH (title, body) AGAINST (?)', ['banana']],
            ['SELECT id FROM drafts WHERE MATCH (title) AGAINST (? IN BOOLEAN MODE)', ['+banana']],
            ['SELECT a.id FROM articles a JOIN drafts d ON d.id = a.id WHERE MATCH (a.title, d.body) AGAINST (?)', ['apple']],
            // An index that is made later, and one that is dropped.
            'CREATE FULLTEXT INDEX drafts_ft ON drafts (title, body)',
            'ANALYZE TABLE drafts',
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM drafts WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['banana kiwi', 'banana kiwi']],
            ['SELECT d.id, a.id FROM drafts d JOIN articles a ON a.id = d.id WHERE MATCH (d.title, d.body) AGAINST (?) AND MATCH (a.title, a.body) AGAINST (?) ORDER BY d.id', ['banana kiwi', 'apple']],
            'ALTER TABLE articles DROP INDEX articles_title',
            ['SELECT id FROM articles WHERE MATCH (title) AGAINST (?)', ['apple']],
        ],
    ],
    'an index on a column that tells the case' => [
        'origin' => 'Shared: a full-text index on a column with utf8mb4_bin, as a site may have chosen for its codes',
        'steps' => [
            'CREATE TABLE labels (id INT PRIMARY KEY, label VARCHAR(200) COLLATE utf8mb4_bin, FULLTEXT KEY labels_ft (label)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ...array_map(
                static fn (array $label): array => ['INSERT INTO labels (id, label) VALUES (?, ?)', $label],
                [[1, 'Apple banana'], [2, 'apple Banana'], [3, 'APPLE'], [4, 'café José'], [5, 'cafe jose'], [6, 'The then THE thé'], [7, 'apple apple'], [8, 'apple banana']],
            ),
            ...$each('SELECT id, MATCH (label) AGAINST (? IN BOOLEAN MODE) AS score FROM labels WHERE MATCH (label) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC, id', [
                'apple', 'Apple', 'APPLE', '+apple +banana', '+apple +Banana', 'app*', 'App*', '"Apple banana"', '"apple banana"', '"apple apple"', '"Apple"', '"café José"', 'café', 'cafe', 'José', 'jose', 'the', 'The', 'THE', 'thé', 'then',
            ]),
            ...$each('SELECT id, MATCH (label) AGAINST (?) AS score FROM labels WHERE MATCH (label) AGAINST (?) ORDER BY score DESC, id', ['apple Banana', 'CAFÉ', 'cafe']),
        ],
    ],
    'the relevance after each write' => [
        'origin' => 'Omeka S, FulltextSearch::save() and delete(): the same search before and after the rows of the table change',
        'gaps' => ['fulltext-deleted-rows'],
        'steps' => [
            'CREATE TABLE pages (id INT PRIMARY KEY, title VARCHAR(200), body TEXT, FULLTEXT KEY pages_ft (title, body)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            // An empty table.
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour', 'harbour']],
            ['SELECT COUNT(*) FROM pages WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE)', ['+harbour -lights']],
            ['INSERT INTO pages (id, title, body) VALUES (?, ?, ?)', [1, 'Harbour lights', 'The harbour at night']],
            // The only row has the word: it is not worth nothing.
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour', 'harbour']],
            ['INSERT INTO pages (id, title, body) VALUES (?, ?, ?)', [2, 'Lighthouse keepers', 'A lighthouse, and nothing else for miles']],
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour', 'harbour']],
            ['INSERT INTO pages (id, title, body) VALUES (?, ?, ?)', [3, 'Fishing boats', 'Boats in the harbour']],
            ['INSERT INTO pages (id, title, body) VALUES (?, ?, ?)', [4, 'Mountain huts', 'Nothing about the sea']],
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour lighthouse', 'harbour lighthouse']],
            ['SELECT id, ROUND(MATCH (title, body) AGAINST (? IN BOOLEAN MODE), 3) AS score FROM pages WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY score DESC, id', ['harbour >boats', 'harbour >boats']],
            // The search of a statement that writes. The words that the row had are not the ones it has now.
            ['UPDATE pages SET body = ? WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE)', ['Far from any harbour', '+mountain -harbour']],
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour lighthouse', 'harbour lighthouse']],
            ['SELECT id FROM pages WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) ORDER BY id', ['sea nothing']],
            // One word alone weighs what the rows of the table give it.
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['mountain', 'mountain']],
            // In any other search InnoDB also counts the row as it was among the rows with "mountain", which weighs less.
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['mountain lighthouse', 'mountain lighthouse']],
            ['DELETE FROM pages WHERE MATCH (title, body) AGAINST (?)', ['boats']],
            ['SELECT id FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY MATCH (title, body) AGAINST (?) DESC, id', ['harbour lighthouse', 'harbour lighthouse']],
            // And it counts the row that is gone among the ones with "harbour".
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour lighthouse', 'harbour lighthouse']],
            'DELETE FROM pages',
            ['SELECT id, MATCH (title, body) AGAINST (?) AS score FROM pages WHERE MATCH (title, body) AGAINST (?) ORDER BY score DESC, id', ['harbour', 'harbour']],
        ],
    ],
    'the start of a word that a row has in several words' => [
        'origin' => 'Shared: word* on rows with several words that start like that, and in a search that also has a phrase',
        'gaps' => ['fulltext-prefix'],
        'steps' => [
            ...$articles,
            ['INSERT INTO articles (id, title, body) VALUES (?, ?, ?)', [15, 'lights', 'lights lights lights lighthouse']],
            ['INSERT INTO articles (id, title, body) VALUES (?, ?, ?)', [16, 'lighthouse', 'lighthouse lighthouse lights lighter']],
            ...$each($boolean, ['light*', '+light* -lighter', '"apple banana" kiw*', '-oran* "an apple"']),
        ],
    ],
    'a search next to another table with the same index' => [
        'origin' => 'Shared: two tables with the same full-text index in one statement, where each query reads one of them',
        'steps' => [
            ...$articles,
            'CREATE TABLE notes (id INT PRIMARY KEY, title VARCHAR(200), body TEXT, FULLTEXT KEY notes_ft (title, body)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ['INSERT INTO notes (id, title, body) VALUES (?, ?, ?)', [1, 'banana', 'banana split']],
            ['INSERT INTO notes (id, title, body) VALUES (?, ?, ?)', [2, 'apple', 'apple tart']],
            ['INSERT INTO notes (id, title, body) VALUES (?, ?, ?)', [3, 'kiwi', 'green']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) UNION ALL SELECT id + 100 FROM notes WHERE MATCH (title, body) AGAINST (?) ORDER BY id', ['banana', 'banana']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) AND id NOT IN (SELECT id FROM notes) ORDER BY id', ['apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) AND id IN (SELECT id FROM notes WHERE MATCH (title, body) AGAINST (?)) ORDER BY id', ['apple', 'apple banana']],
            ['SELECT id, (SELECT COUNT(*) FROM notes) AS notes FROM articles WHERE MATCH (title, body) AGAINST (?) ORDER BY id', ['kiwi']],
            // An alias with the name of the other table.
            ['SELECT id FROM articles notes WHERE MATCH (title, body) AGAINST (?) ORDER BY id', ['kiwi']],
            ['SELECT a.id FROM articles a WHERE EXISTS (SELECT 1 FROM notes n WHERE n.id = a.id AND MATCH (n.title, n.body) AGAINST (?)) ORDER BY a.id', ['apple banana']],
            ['SELECT a.id, n.id FROM articles a JOIN notes n ON n.id = a.id WHERE MATCH (n.title, n.body) AGAINST (?) ORDER BY a.id', ['apple banana']],
            ['WITH found AS (SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?)) SELECT n.id FROM notes n JOIN found ON found.id = n.id ORDER BY n.id', ['apple']],
            // A statement that writes one of them with what it finds in the other.
            ['INSERT INTO notes SELECT id + 100, title, body FROM articles WHERE MATCH (title, body) AGAINST (?)', ['cherry']],
            ['UPDATE notes SET title = ? WHERE id IN (SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?))', ['found', 'apple']],
            ['DELETE FROM notes WHERE id IN (SELECT id + 100 FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE))', ['+cherry -apple']],
            'SELECT id, title FROM notes ORDER BY id',
        ],
    ],
    'a statement that writes the rows that it searches' => [
        'origin' => 'Shared: a DELETE and an UPDATE that ask for the relevance of a row after they have written others',
        'steps' => [
            // The relevance of "apple" in the third row is under the threshold with the first two rows, and over it without them.
            ...$fruits('picked', 'apple', 'apple', 'apple', 'pear', 'pear'),
            ['DELETE FROM picked WHERE id <= 2 OR MATCH (body) AGAINST (?) > 0.1', ['apple']],
            'SELECT id FROM picked ORDER BY id',
            // And here it is over the threshold with them.
            ...$fruits('eaten', 'pear', 'pear', 'apple', 'pear', 'pear'),
            ['DELETE FROM eaten WHERE id <= 2 OR MATCH (body) AGAINST (?) > 0.3', ['apple']],
            'SELECT id FROM eaten ORDER BY id',
            ...$fruits('peeled', 'apple', 'apple', 'apple', 'pear', 'pear'),
            ['UPDATE peeled SET body = ? WHERE id <= 2 OR MATCH (body) AGAINST (?) > 0.1', ['pear', 'apple']],
            'SELECT id, body FROM peeled ORDER BY id',
            // The relevance that is assigned is the one of the text that the row had.
            ...$fruits('sliced', 'apple', 'apple', 'apple', 'pear', 'pear'),
            ['UPDATE sliced SET body = ?, n = ROUND(MATCH (body) AGAINST (?) * 1000) WHERE id > 3', ['gone', 'pear']],
            'SELECT id, body, n FROM sliced ORDER BY id',
            // The rows that a statement adds to the table that it searches do not count for it.
            ...$fruits('grown', 'apple', 'apple', 'apple', 'pear', 'pear'),
            ['INSERT INTO grown SELECT id + 10, body, n FROM grown WHERE id = 4 OR MATCH (body) AGAINST (?) > 0.1', ['apple']],
            'SELECT id FROM grown ORDER BY id',
        ],
    ],
    'the tables that a search finds its index in' => [
        'origin' => 'Shared: two indexes on the same columns, a temporary table with an index and one without it, and a name that looks like a search',
        'steps' => [
            ...$articles,
            'CREATE TABLE twice (id INT PRIMARY KEY, title VARCHAR(200), FULLTEXT KEY one (title), FULLTEXT KEY two (title)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ['INSERT INTO twice (id, title) VALUES (?, ?)', [1, 'apple']],
            ['INSERT INTO twice (id, title) VALUES (?, ?)', [2, 'pear']],
            ['SELECT id FROM twice WHERE MATCH (title) AGAINST (?) ORDER BY id', ['apple']],
            // MyISAM leaves out a word that half of the rows have: this one is in one of three.
            'CREATE TEMPORARY TABLE drafts (id INT PRIMARY KEY, body TEXT, FULLTEXT KEY drafts_ft (body)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ['INSERT INTO drafts (id, body) VALUES (?, ?)', [1, 'apple strudel']],
            ['INSERT INTO drafts (id, body) VALUES (?, ?)', [2, 'pear tart']],
            ['INSERT INTO drafts (id, body) VALUES (?, ?)', [3, 'plum cake']],
            ['SELECT id FROM drafts WHERE MATCH (body) AGAINST (?) ORDER BY id', ['apple']],
            ['SELECT id FROM drafts WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) ORDER BY id', ['+tart -plum']],
            // A temporary table hides the one with its name, and its index.
            'CREATE TEMPORARY TABLE articles (id INT PRIMARY KEY, title VARCHAR(200), body TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?)', ['apple']],
            'DROP TEMPORARY TABLE articles',
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) ORDER BY id', ['kiwi']],
            'SELECT id AS `MATCH (nope) AGAINST (x)` FROM articles WHERE id = 1',
            'SELECT id, title AS `a) AGAINST (b` FROM articles WHERE MATCH (title, body) AGAINST (\'kiwi\') ORDER BY id',
        ],
    ],
    'the rows of a search without an order' => [
        'origin' => 'Shared: a search form that asks for the best rows with LIMIT and no ORDER BY',
        'steps' => [
            ...$articles,
            'CREATE TABLE picks (id INT PRIMARY KEY) ENGINE=InnoDB',
            // The harness sorts rows that come without an order: a LIMIT tells which ones were the first.
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1', ['apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 4', ['apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1, 3', ['apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1', ['orange']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1', ['apple banana']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN BOOLEAN MODE) LIMIT 1', ['orange -apple']],
            ['SELECT id FROM articles WHERE id > 3 AND MATCH (title, body) AGAINST (?) > 0 LIMIT 1', ['apple']],
            ['SELECT id FROM articles WHERE (id BETWEEN 4 AND 14 AND (MATCH (title, body) AGAINST (?))) AND title IS NOT NULL LIMIT 1', ['apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) AND MATCH (title, body) AGAINST (?) LIMIT 1', ['orange', 'apple']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) AND MATCH (title, body) AGAINST (?) LIMIT 1', ['apple', 'orange']],
            ['SELECT best.id FROM (SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1) best', ['orange']],
            ['SELECT (SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1) AS best', ['banana cherry']],
            ['INSERT INTO picks SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) LIMIT 1', ['orange']],
            'SELECT id FROM picks',
            // Without the index of the search, the rows come as the table has them.
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (?) OR id = 9 LIMIT 2', ['apple']],
            ['SELECT id FROM articles WHERE NOT MATCH (title, body) AGAINST (?) LIMIT 2', ['apple']],
        ],
    ],
    'the table of a search in each shape of a statement' => [
        'origin' => 'Shared: the parts of EXCEPT and INTERSECT, the names of WITH, a column with another name, and DELETE … USING, with two tables that have the same index',
        'steps' => [
            ...$titles,
            'CREATE TABLE odd (id INT PRIMARY KEY, `ti``tle` VARCHAR(100), FULLTEXT KEY odd_ft (`ti``tle`)) ENGINE=InnoDB',
            'INSERT INTO odd VALUES (1, \'apple mine\')',
            'INSERT INTO odd VALUES (2, \'plum\')',
            // Each part of a set of queries has its own tables.
            ['SELECT id FROM posts EXCEPT SELECT id FROM pages WHERE MATCH (title) AGAINST (?) ORDER BY 1', ['plum']],
            ['SELECT id FROM posts INTERSECT SELECT id FROM pages WHERE MATCH (title) AGAINST (?) ORDER BY 1', ['plum']],
            ['SELECT id FROM posts WHERE MATCH (title) AGAINST (?) INTERSECT SELECT id FROM pages WHERE MATCH (title) AGAINST (?) ORDER BY 1', ['apple', 'plum']],
            ['SELECT id FROM plain EXCEPT SELECT id FROM pages WHERE MATCH (title) AGAINST (?) ORDER BY 1', ['apple']],
            ['SELECT id FROM posts WHERE id IN (SELECT id FROM posts EXCEPT SELECT id FROM pages WHERE MATCH (title) AGAINST (?)) ORDER BY id', ['plum']],
            // A name of WITH hides the table with that name.
            ['WITH posts AS (SELECT id, title FROM pages) SELECT id, MATCH (title) AGAINST (?) AS score FROM posts ORDER BY id', ['plum']],
            ['WITH posts AS (SELECT id, title FROM plain) SELECT id FROM posts WHERE MATCH (title) AGAINST (?)', ['plum']],
            ['SELECT id FROM posts WHERE id IN (WITH posts AS (SELECT id, title FROM pages) SELECT id FROM posts WHERE MATCH (title) AGAINST (?)) AND MATCH (title) AGAINST (?)', ['plum', 'pear']],
            // The names that a list or an alias gives to the columns.
            ['WITH x (id, title) AS (SELECT id, title FROM posts) SELECT id FROM x WHERE MATCH (title) AGAINST (?) ORDER BY id', ['apple']],
            ['WITH x (i, t) AS (SELECT * FROM (SELECT id, title FROM posts) y) SELECT i FROM x WHERE MATCH (t) AGAINST (?) ORDER BY i', ['apple']],
            ['SELECT x.id FROM (SELECT id, title AS heading FROM posts) x WHERE MATCH (x.heading) AGAINST (?) ORDER BY x.id', ['apple']],
            ['SELECT x.id FROM (SELECT id, id AS `was from`, title FROM posts) x WHERE MATCH (x.title) AGAINST (?) ORDER BY x.id', ['apple']],
            ['SELECT posts.id FROM posts JOIN pages USING (title) WHERE MATCH (title) AGAINST (?) ORDER BY posts.id', ['apple']],
            // A name with a back-quote, and MATCH without its parentheses.
            ['SELECT id FROM odd WHERE MATCH (odd.`ti``tle`) AGAINST (?)', ['apple']],
            ['SELECT `a``b`.id FROM posts AS `a``b` WHERE MATCH (`a``b`.title) AGAINST (?) ORDER BY 1', ['apple']],
            ['SELECT id FROM posts WHERE MATCH title AGAINST (?) ORDER BY id', ['apple']],
            // The statements that write.
            ['INSERT INTO plain SELECT id + 10, title FROM plain EXCEPT SELECT id, title FROM posts WHERE MATCH (title) AGAINST (?)', ['apple']],
            ['DELETE FROM x USING posts AS x JOIN plain AS y ON x.id = y.id WHERE MATCH (x.title) AGAINST (?)', ['kiwi']],
            ['DELETE FROM pages USING posts AS pages JOIN plain ON plain.id = pages.id WHERE MATCH (pages.title) AGAINST (?)', ['pear']],
            'SELECT id FROM plain ORDER BY id',
            'SELECT id FROM posts ORDER BY id',
            'SELECT id FROM pages ORDER BY id',
        ],
    ],
    'the columns that a search cannot have' => [
        'origin' => 'Shared: a table or a column that is not there, one that two tables have, the columns of two tables, an expression, and the rows of a subquery that are not the ones of a table',
        'gaps' => ['servers-disagree'],
        'steps' => [
            ...$titles,
            ['SELECT id FROM nosuch WHERE MATCH (title) AGAINST (?)', ['apple']],
            ['UPDATE nosuch SET title = ? WHERE MATCH (title) AGAINST (?)', ['x', 'apple']],
            ['INSERT INTO plain SELECT id, title FROM nosuch WHERE MATCH (title) AGAINST (?)', ['apple']],
            ['SELECT id FROM posts WHERE MATCH (nosuch) AGAINST (? IN BOOLEAN MODE)', ['+']],
            ['SELECT id FROM posts WHERE MATCH (title, nosuch) AGAINST (?)', ['apple']],
            ['SELECT id FROM posts WHERE MATCH (nosuch.title) AGAINST (?)', ['apple']],
            ['SELECT p.id FROM posts p WHERE MATCH (posts.title) AGAINST (?)', ['apple']],
            ['SELECT p.id FROM posts p JOIN pages g ON g.id = p.id WHERE MATCH (title) AGAINST (?)', ['apple']],
            ['SELECT p.id FROM posts p JOIN pages g ON g.id = p.id WHERE MATCH (p.title, g.title) AGAINST (?)', ['apple']],
            ['SELECT x.id FROM (SELECT id, UPPER(title) AS title FROM posts) x WHERE MATCH (x.title) AGAINST (?)', ['apple']],
            ['SELECT x.id FROM (SELECT id, n AS title FROM posts) x WHERE MATCH (x.title) AGAINST (?)', ['apple']],
            ['SELECT x.id FROM (SELECT DISTINCT id, title FROM posts) x WHERE MATCH (x.title) AGAINST (?)', ['apple']],
            ['SELECT x.id FROM (SELECT id, title FROM posts UNION ALL SELECT id, title FROM pages) x WHERE MATCH (x.title) AGAINST (?)', ['apple']],
            // MySQL does not search the table of a query around the one of the MATCH. MariaDB does.
            ['SELECT id FROM posts WHERE EXISTS (SELECT 1 FROM plain WHERE plain.id = posts.id AND MATCH (posts.title) AGAINST (?)) ORDER BY id', ['apple']],
        ],
    ],
    'the words of a search that are not a literal' => [
        'origin' => 'Shared: a variable, a function and a subquery as the words, also in a statement that writes, and a column, which has other words in each row',
        'steps' => [
            ...$titles,
            "SET @w = 'apple'",
            'SELECT id FROM posts WHERE MATCH (title) AGAINST (@w) ORDER BY id',
            "SELECT id FROM posts WHERE MATCH (title) AGAINST (CONCAT('+', @w, ' -post') IN BOOLEAN MODE)",
            'SELECT id, MATCH (title) AGAINST ((SELECT title FROM plain WHERE id = 3)) AS score FROM pages ORDER BY id',
            "SELECT id FROM pages WHERE MATCH (title) AGAINST ((SELECT title FROM posts WHERE MATCH (title) AGAINST ('kiwi'))) ORDER BY id",
            'WITH c AS (SELECT title FROM plain WHERE id = 3) SELECT id FROM pages WHERE MATCH (title) AGAINST ((SELECT title FROM c)) ORDER BY id',
            'SELECT id FROM posts WHERE MATCH (title) AGAINST (@nothing)',
            'SELECT id FROM posts WHERE id = 1 AND MATCH (title) AGAINST (title)',
            'SELECT id FROM posts WHERE MATCH (title) AGAINST ((SELECT title FROM plain WHERE plain.id = posts.id))',
            'SELECT id FROM posts WHERE MATCH (title) AGAINST (nosuch)',
            'UPDATE posts SET n = 1 WHERE id = 1 AND MATCH (title) AGAINST (title)',
            'UPDATE posts SET n = 2 WHERE MATCH (title) AGAINST (@w)',
            "DELETE FROM pages WHERE id = 1 OR MATCH (title) AGAINST (CONCAT('pl', 'um')) > 0.1",
            'SELECT id, n FROM posts ORDER BY id',
            'SELECT id FROM pages ORDER BY id',
        ],
    ],
    'a boolean search with a limit and without an order' => [
        'origin' => 'Shared: MySQL 8.4 gives the rows that it indexed first when the search is all the WHERE and has no "+", "-" or phrase, and MariaDB the best ones',
        'gaps' => ['fulltext-first-rows'],
        'steps' => [
            ...$fruits('picked', 'one apple', 'apple apple apple', 'pear', 'apple apple', 'plum', 'fig', 'an apple', 'apple apple apple apple'),
            ['SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) LIMIT 1', ['apple']],
            ['SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) LIMIT 1', ['+apple']],
            ['SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) > 0 LIMIT 1', ['apple']],
            ['SELECT id FROM picked WHERE MATCH (body) AGAINST (? IN BOOLEAN MODE) AND id > 0 LIMIT 1', ['apple']],
            ['SELECT id FROM picked WHERE MATCH (body) AGAINST (?) LIMIT 1', ['apple']],
        ],
    ],
    'what the server says that its index leaves out' => [
        'origin' => 'Moodle 5.3, search/engine/simpledb/classes/engine.php: a word that the index does not have, with a "+", finds nothing, so it is left out of the search',
        'steps' => [
            'SELECT @@innodb_ft_min_token_size',
            'SELECT @@innodb_ft_enable_stopword',
            'SELECT @@innodb_ft_server_stopword_table',
            'SELECT @@innodb_ft_max_token_size AS longest',
            "SHOW VARIABLES LIKE 'innodb_ft_min_token_size'",
            "SHOW VARIABLES LIKE 'innodb_ft_enable_stopword'",
        ],
    ],
    'what a search cannot do yet' => [
        'origin' => 'Shared: the words that a search adds on its own, and the words that only have to be near each other',
        'gaps' => ['fulltext-unsupported'],
        'steps' => [
            ...$articles,
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? WITH QUERY EXPANSION) ORDER BY id', ['kiwi']],
            ['SELECT id FROM articles WHERE MATCH (title, body) AGAINST (? IN NATURAL LANGUAGE MODE WITH QUERY EXPANSION) ORDER BY id', ['kiwi']],
            ...$each($boolean, ['"apple banana"@2', '"apple cherry" @ 3', '+"apple day"@4 pie']),
        ],
    ],
];
