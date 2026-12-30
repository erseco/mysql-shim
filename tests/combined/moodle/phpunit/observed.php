<?php

declare(strict_types=1);
// Test only. Writes each statement that Moodle sends, as the connection receives it, and
// what the connection answered, as one JSON line in the file that B8_OBSERVE names.
// Nothing else changes: both methods end in the parent's.
defined('MOODLE_INTERNAL') || die();

trait b8_observed_statements
{
    /** @var array|null the statement that is running */
    private $b8pending = null;

    protected function query_start($sql, ?array $params, $type, $extrainfo = null)
    {
        $this->b8pending = ['sql' => $sql, 'params' => $params, 'sent' => $this->emulate_bound_params($sql, $params)];
        parent::query_start($sql, $params, $type, $extrainfo);
    }

    protected function query_end($result)
    {
        if ($this->b8pending !== null) {
            $line = $this->b8pending + [
                'ok' => $result !== false,
                'rows' => is_object($result) ? ($result->num_rows ?? null) : null,
                'affected' => $this->mysqli->affected_rows ?? null,
                'errno' => $result === false ? ($this->mysqli->errno ?? null) : 0,
                'error' => $result === false ? ($this->mysqli->error ?? null) : '',
            ];
            $this->b8pending = null;
            file_put_contents(getenv('B8_OBSERVE'), json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
        }
        parent::query_end($result);
    }
}
