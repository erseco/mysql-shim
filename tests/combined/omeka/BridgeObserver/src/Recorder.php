<?php

declare(strict_types=1);

namespace BridgeObserver;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Logging\LoggerChain;
use Doctrine\DBAL\Logging\SQLLogger;
use Laminas\Log\LoggerInterface;
use Laminas\Log\Writer\Stream;
use Laminas\Mvc\MvcEvent;

// What one PHP request did, appended to files under /tmp (not saved with the
// site). trace.jsonl has every statement and is written only while the file
// trace-on exists; the other files are always written.
final class Recorder implements SQLLogger
{
    // Where the records go: PHP's own file system in the browser; on a native
    // site the directory that BRIDGE_OBSERVER_DIR names.
    public static function dir(): string
    {
        return getenv('BRIDGE_OBSERVER_DIR') ?: '/tmp/bridge-observer';
    }

    private static ?self $instance = null;
    /** @var array{float, string, mixed, mixed}|null the statement that is running */
    private ?array $open = null;
    private array $trace = [];
    private array $failed = [];
    private array $php = [];
    private array $exceptions = [];
    private int $statements = 0;

    private function __construct(private readonly bool $tracing, private readonly Connection $connection) {}

    public static function attach(Connection $connection, LoggerInterface $logger): void
    {
        if (self::$instance) {
            return;
        }
        if (!is_dir(self::dir())) {
            mkdir(self::dir(), 0777, true);
        }
        $recorder = self::$instance = new self(is_file(self::dir() . '/trace-on'), $connection);
        $configuration = $connection->getConfiguration();
        $previous = $configuration->getSQLLogger();
        $configuration->setSQLLogger($previous ? new LoggerChain([$previous, $recorder]) : $recorder);
        if (method_exists($logger, 'addWriter')) {
            $logger->addWriter(new Stream(self::dir() . '/omeka.log'));
        }
        // Omeka's front script catches what the application lets through and
        // hands it to error_log(): keep that text where the drain can read it.
        ini_set('error_log', self::dir() . '/php.log');
        // Returning false leaves the error to PHP, as if nobody listened.
        set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use ($recorder): bool {
            $recorder->phpError($level, $message, $file, $line);
            return false;
        });
        register_shutdown_function(static function () use ($recorder): void {
            $recorder->flush();
        });
    }

    public static function mvcError(MvcEvent $event): void
    {
        $exception = $event->getParam('exception');
        if (self::$instance && $exception instanceof \Throwable) {
            self::$instance->exception($exception, (string) $event->getError());
        }
    }

    public static function record(\Throwable $exception, string $where): void
    {
        if (self::$instance) {
            self::$instance->exception($exception, $where);
        }
    }

    public function startQuery($sql, ?array $params = null, ?array $types = null): void
    {
        $this->closeUnfinished();
        ++$this->statements;
        $this->open = [microtime(true), (string) $sql, $params, $types];
    }

    public function stopQuery(): void
    {
        if ($this->open && $this->tracing) {
            $this->trace[] = $this->row($this->open) + ['ms' => round((microtime(true) - $this->open[0]) * 1000, 2)];
        }
        $this->open = null;
    }

    // Doctrine DBAL 2 does not tell the logger that a statement failed: it
    // never calls stopQuery() for it. The driver connection still holds the
    // error when the next statement starts or the request ends, unless
    // another statement succeeded in between without passing the logger.
    private function closeUnfinished(): void
    {
        if ($this->open) {
            $row = $this->row($this->open);
            try {
                $info = $this->connection->getWrappedConnection()->errorInfo();
                if (is_array($info) && !in_array($info[0] ?? null, [null, '', '00000'], true)) {
                    $row['error'] = ['sqlstate' => $info[0], 'code' => $info[1] ?? null, 'message' => self::text((string) ($info[2] ?? ''), 2000)];
                }
            } catch (\Throwable $e) {
                // No error to read: the runner asks the statement again alone.
            }
            $this->failed[] = $row;
            $this->open = null;
        }
    }

    private function exception(\Throwable $exception, string $where): void
    {
        $chain = [];
        for ($e = $exception; $e && count($chain) < 6; $e = $e->getPrevious()) {
            $one = [
                'class' => get_class($e),
                'code' => $e->getCode(),
                'message' => self::text($e->getMessage(), 6000),
                'at' => self::path($e->getFile()) . ':' . $e->getLine(),
            ];
            if ($e instanceof \Doctrine\DBAL\Exception\DriverException) {
                $one['sqlstate'] = $e->getSQLState();
                $one['error_code'] = $e->getErrorCode();
            }
            $chain[] = $one;
        }
        $frames = [];
        foreach (array_slice($exception->getTrace(), 0, 12) as $frame) {
            $frames[] = (isset($frame['class']) ? $frame['class'] . '::' : '') . ($frame['function'] ?? '')
                . (isset($frame['file']) ? ' ' . self::path($frame['file']) . ':' . ($frame['line'] ?? 0) : '');
        }
        $this->exceptions[] = ['where' => $where, 'chain' => $chain, 'trace' => $frames];
    }

    private function phpError(int $level, string $message, string $file, int $line): void
    {
        $key = $level . '|' . $message . '|' . $file . '|' . $line;
        if (isset($this->php[$key])) {
            ++$this->php[$key]['count'];
        } elseif (count($this->php) < 100) {
            $this->php[$key] = [
                'level' => $level,
                'message' => self::text($message, 2000),
                'at' => self::path($file) . ':' . $line,
                'count' => 1,
            ];
        }
    }

    private function flush(): void
    {
        $this->closeUnfinished();
        $last = error_get_last();
        if ($last && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            $this->phpError($last['type'], 'FATAL: ' . $last['message'], $last['file'], $last['line']);
        }
        $request = ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . preg_replace('~^.*?/playground/[^/]+/[^/]+~', '', $_SERVER['REQUEST_URI'] ?? '');
        $files = [
            'trace' => $this->trace,
            'failed' => $this->failed,
            'exceptions' => $this->exceptions,
            'php' => array_values($this->php),
        ];
        foreach ($files as $name => $rows) {
            if (!$rows) {
                continue;
            }
            $lines = '';
            foreach ($rows as $row) {
                $lines .= json_encode(['request' => $request] + $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
            }
            file_put_contents(self::dir() . "/$name.jsonl", $lines, FILE_APPEND);
        }
        file_put_contents(self::dir() . '/requests.count', "1\n", FILE_APPEND);
        file_put_contents(self::dir() . '/statements.count', $this->statements . "\n", FILE_APPEND);
        file_put_contents(self::dir() . '/memory.peak', memory_get_peak_usage(true) . "\n", FILE_APPEND);
    }

    private function row(array $open): array
    {
        [, $sql, $params, $types] = $open;
        return [
            'sql' => $sql,
            'params' => self::values($params),
            'types' => self::types($types),
        ];
    }

    private static function values($params)
    {
        if (!is_array($params)) {
            return $params;
        }
        $values = [];
        foreach ($params as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $value = ['DateTime' => $value->format('Y-m-d H:i:s.u P')];
            } elseif (is_resource($value)) {
                $value = ['resource' => get_resource_type($value)];
            } elseif (is_object($value)) {
                $value = ['object' => get_class($value)];
            } elseif (is_array($value)) {
                $value = self::values($value);
            } elseif (is_string($value)) {
                $value = mb_check_encoding($value, 'UTF-8') ? self::text($value, 4000) : ['base64' => base64_encode(substr($value, 0, 3000))];
            }
            $values[$key] = $value;
        }
        return $values;
    }

    private static function types($types)
    {
        if (!is_array($types)) {
            return $types;
        }
        $names = [1 => 'PARAM_INT', 2 => 'PARAM_STR', 3 => 'PARAM_LOB', 5 => 'PARAM_BOOL', 0 => 'PARAM_NULL',
            101 => 'PARAM_INT_ARRAY', 102 => 'PARAM_STR_ARRAY'];
        $result = [];
        foreach ($types as $key => $type) {
            if (is_object($type)) {
                $type = method_exists($type, 'getName') ? $type->getName() : get_class($type);
            } elseif (is_int($type)) {
                $type = $names[$type] ?? $type;
            }
            $result[$key] = $type;
        }
        return $result;
    }

    private static function text(string $text, int $limit): string
    {
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) . '…[' . mb_strlen($text) . ' characters]' : $text;
    }

    private static function path(string $file): string
    {
        return preg_replace('~^/(?:www/omeka|persist/addons)/~', '', $file);
    }
}
