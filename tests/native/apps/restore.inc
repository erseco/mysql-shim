// Private Omeka test stage only. The archive never leaves its originating guest.
if (isset($_POST['recovery'])) {
    $phase = $_POST['recovery'];
    $step = 'setup';
    try {
        $services = $application->getServiceManager();
        $auth = $services->get('Omeka\AuthenticationService');
        $source = '/persist/mutable/db/omeka.mysql.sqlite';
        $copy = '/persist/mutable/db/recovered.sqlite';
        $manifest = '/persist/mutable/db/recovered.json';
        $ini = OMEKA_PATH . '/config/database.ini';
        if (!in_array($phase, ['backup', 'verify', 'select-copy'], true)
            || !$auth->hasIdentity() || !$wrapped instanceof MysqlShim\Doctrine\Dbal2\Connection
            || $wrapped->getAttribute(1000) !== true || $library['diagnostics']['database']['modules']
            || $library['sha256'] !== 'INSTALLED_SHA'
            || $engine->pdo()->query('PRAGMA database_list')->fetchColumn(2) !== ($phase === 'verify' ? $copy : $source)
            || is_link($copy) || is_link($manifest) || !is_file($source) || getenv('OMEKA_DB_CONNECTION_URL')) {
            throw new RuntimeException('Unexpected fixture');
        }
        foreach (['Common', 'EasyAdmin'] as $name) {
            if ($services->get('Omeka\ModuleManager')->getModule($name)->getState() !== 'active') {
                throw new RuntimeException('Inactive module');
            }
        }
        $result = ['phase' => $phase, 'php' => PHP_VERSION, 'sqlite' => $library['diagnostics']['sqlite']];
        $step = 'api';
        $api = $services->get('Omeka\ApiManager');
        $title = 'Árbol España Κρήτη العربية';
        $html = '<p>La Gomera</p>';
        $backup = OMEKA_PATH . '/files/backup/*.sql.gz';
        if ($phase === 'backup') {
            if (file_exists($copy) || file_exists($manifest) || glob($backup) || $api->search('items')->getTotalResults()) {
                throw new RuntimeException('Expected an empty, fresh recovery test');
            }
            $property = $api->search('properties', ['term' => 'dcterms:title'])->getContent()[0];
            $api->create('items', [
                'dcterms:title' => [['type' => 'literal', 'property_id' => $property->id(), '@value' => $title]],
                'o:media' => [['o:ingester' => 'html', 'html' => $html, 'o:is_public' => true]],
                'o:is_public' => true,
            ]);
        }
        if ($phase !== 'select-copy') {
            $items = $api->search('items')->getContent();
            $media = $api->search('media')->getContent();
            if (count($items) !== 1 || (string) $items[0]->displayTitle() !== $title
                || count($media) !== 1 || $media[0]->mediaData()['html'] !== $html
                || $media[0]->item()->id() !== $items[0]->id()) {
                throw new RuntimeException('Unexpected item or media');
            }
        }
        $snapshot = static function ($db): array {
            $pdo = $db->getWrappedConnection()->engine()->pdo();
            $tables = $db->executeQuery("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'omeka' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME")->fetchFirstColumn();
            $state = ['tables' => $tables, 'keys' => [], 'rows' => [], 'digests' => []];
            foreach ($tables as $table) {
                $name = $pdo->quote($table);
                foreach ($pdo->query("PRAGMA foreign_key_list($name)", PDO::FETCH_ASSOC) as $key) {
                    unset($key['id']);
                    $state['keys'][] = [$table, $key];
                }
                // EasyAdmin excludes the contents of these tables.
                if (in_array($table, ['job', 'session', 'log', 'fulltext_search'], true)) {
                    continue;
                }
                $hashes = [];
                foreach ($pdo->query("SELECT * FROM $name", PDO::FETCH_NUM) as $row) {
                    $hashes[] = hash('sha256', serialize($row));
                }
                sort($hashes, SORT_STRING);
                $state['rows'][$table] = count($hashes);
                $state['digests'][$table] = hash('sha256', implode($hashes));
            }
            sort($state['keys']);
            if (!$state['keys'] || $pdo->query('PRAGMA foreign_key_check')->fetch() !== false) {
                throw new RuntimeException('Missing or broken foreign keys');
            }
            return $state;
        };
        if ($phase === 'backup') {
            $step = 'job';
            $em = $services->get('Omeka\EntityManager');
            $job = new Omeka\Entity\Job();
            $job->setStatus(Omeka\Entity\Job::STATUS_IN_PROGRESS);
            $job->setClass(EasyAdmin\Job\DatabaseBackup::class);
            $job->setArgs([]);
            $job->setOwner($auth->getIdentity());
            $em->persist($job);
            $em->flush();
            final class RecoveryStatement extends PDOStatement
            {
                public static int $pulls = 0;
                public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                {
                    if ($this->queryString === 'SELECT * FROM `item`') {
                        ++self::$pulls;
                    }
                    return parent::fetch($mode, $cursorOrientation, $cursorOffset);
                }
            }
            $engine->pdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecoveryStatement::class]);
            (new EasyAdmin\Job\DatabaseBackup($job, $services))->perform();
            $step = 'archive';
            $files = glob($backup);
            if (count($files) !== 1 || RecoveryStatement::$pulls !== 2 || $wrapped->getAttribute(1000) !== true) {
                throw new RuntimeException('Unexpected or buffered export');
            }
            $result['pulls'] = RecoveryStatement::$pulls;
            $statements = MysqlShim\SqlScanner::split(gzdecode(file_get_contents($files[0])));
            $step = 'inspect';
            $state = $snapshot($connection);
            $step = 'target';
            // Restore the guest's own new gzip only. Never accept a dump or path as input.
            $params = $connection->getParams();
            if ($params['path'] !== $source || isset($params['pdo']) || isset($params['url']) || is_file($copy)) {
                throw new RuntimeException('Unsafe target');
            }
            $params['path'] = $copy;
            $target = Doctrine\DBAL\DriverManager::getConnection($params);
            $handle = $target->getWrappedConnection()->engine()->pdo();
            if ($handle->query('PRAGMA database_list')->fetchColumn(2) !== $copy
                || $handle->query("SELECT 1 FROM sqlite_master WHERE name='item'")->fetch()) {
                throw new RuntimeException('Expected fresh target');
            }
            foreach ($statements as $i => $statement) {
                $step = 'restore-' . $i;
                $target->executeStatement($statement);
            }
            $step = 'compare';
            if ($state !== $snapshot($target)) {
                throw new RuntimeException('Restored content differs');
            }
            $target->close();
            $result['statements'] = count($statements);
            file_put_contents($manifest, json_encode($state, JSON_THROW_ON_ERROR));
        } else {
            $step = 'reopen';
            $state = json_decode(file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
            if ($phase === 'verify' && $state !== $snapshot($connection)) {
                throw new RuntimeException('Reopened content differs');
            }
        }
        if ($phase !== 'verify') {
            // Only in this disposable guest. The standard loader writes the original ini again on boot.
            $step = 'switch';
            $config = str_replace($source, $copy, file_get_contents($ini), $count);
            if ($count !== 1 || !is_file($copy) || !file_put_contents($ini, $config)) {
                throw new RuntimeException('Expected a separate restored file');
            }
            $auth->clearIdentity();
        }
        $answers[] = $result + ['tables' => count($state['tables']), 'compared' => count($state['rows']),
            'rows' => array_sum($state['rows']), 'foreignKeyColumns' => count($state['keys'])];
    } catch (Throwable $e) {
        $answers[] = ['step' => $step, 'exception' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine()];
    }
}
