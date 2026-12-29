// Exercise only EasyAdmin's PHP data writer against the synthetic item table.
// Discard every chunk in the guest. Never invoke a shell or create a dump.
if (($_POST['mapping'] ?? '') === 'export') {
    $services = $application->getServiceManager();
    if (!$services->get('Omeka\AuthenticationService')->hasIdentity()) {
        throw new RuntimeException('An authenticated Omeka session is required.');
    }
    $export = new class (new Omeka\Entity\Job(), $services) extends EasyAdmin\Job\DatabaseBackup {
        public function rows(string $table, callable $write): void
        {
            $this->logger = $this->getServiceLocator()->get('Omeka\Logger');
            $this->connection = $this->getServiceLocator()->get('Omeka\Connection');
            $this->exportTableData($table, $write);
        }
    };
    $facts = ['insert' => false, 'finished' => false];
    try {
        $export->rows('item', static function (string $chunk) use (&$facts): void {
            if (str_starts_with($chunk, 'INSERT INTO ')) {
                $facts['insert'] = true;
            }
        });
        $facts['finished'] = true;
        // The separate mysqlnd cursor experiment counts pulls. For the
        // one-row fixture require at least the row and end-of-stream.
        if (class_exists(\MysqlSqliteBridge\Tests\Mysqlnd\Session::class, false)
            && property_exists(\MysqlSqliteBridge\Tests\Mysqlnd\Session::class, 'pulls')) {
            $facts['finished'] = \MysqlSqliteBridge\Tests\Mysqlnd\Session::$pulls >= 2;
        }
        /* LARGE_TABLE */
    } catch (Throwable $error) {
        $facts['exception'] = get_class($error);
        $facts['code'] = $error->getCode();
        $facts['driver_code'] = $error->errorInfo[1] ?? null;
    }
    $answers[] = $facts;
}
