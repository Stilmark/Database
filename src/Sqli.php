<?php

namespace Stilmark\Database;

class Sqli
{
    private array $result;
    private object $mysqli;
    private ?string $error = null;
    private bool $usable = false;
    private ?string $unusableReason = null;
    public bool $debug;

    function __construct(?object $mysqli = null)
	{
        $this->debug = false;
        $this->result = [];

        // Test seam: an already-connected mysqli(-compatible) object may
        // be injected. Consumer usage (new Sqli()) is unaffected.
        if ($mysqli !== null) {
            $this->mysqli = $mysqli;
            $this->initCharset();
            return;
        }

        $host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
        $user = $_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: '';
        $pass = $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '';
        $name = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: null;

        $this->mysqli = mysqli_init();

        if ($this->mysqli === false) {
            $this->failConnection(0);
        }

        $flags = 0;
        if (filter_var($_ENV['DB_SSL'] ?? getenv('DB_SSL'), FILTER_VALIDATE_BOOLEAN)) {
            $this->mysqli->ssl_set(null, null, null, null, null);
            $flags = MYSQLI_CLIENT_SSL;
        }

        // PHP >= 8.1 default mysqli report mode throws
        // mysqli_sql_exception on failure; older modes return false.
        try {
            $connected = $this->mysqli->real_connect($host, $user, $pass, $name, null, null, $flags);
        } catch (\mysqli_sql_exception $e) {
            $this->failConnection($e->getCode());
        }

        if (!$connected || $this->mysqli->connect_errno) {
            $this->failConnection($this->mysqli->connect_errno);
        }

        $this->initCharset();
	}

    // Charset establishment is mandatory: escaping is only reliable
    // once the connection charset is known (CR-06). On failure the
    // object exists but stays unusable — query() returns false and
    // val() throws rather than emit mis-escaped values.
    private function initCharset()
    {
        $charset = ($_ENV['DB_CHARSET'] ?? getenv('DB_CHARSET')) ?: 'utf8mb4';

        try {
            $ok = $this->mysqli->set_charset($charset);
        } catch (\mysqli_sql_exception|\Error $e) {
            $this->error = $this->unusableReason = self::describeThrowable($e);
            $this->logFailure('set_charset', (int)$e->getCode());
            return;
        }

        if ($ok !== true) {
            $errno = 0;
            try { $errno = (int)$this->mysqli->errno; } catch (\Throwable $t) {}
            $this->error = $this->unusableReason = self::describeError($errno);
            $this->logFailure('set_charset', $errno);
            return;
        }

        $this->usable = true;
    }

    private function failConnection($errno)
    {
        error_log('Stilmark\Database connection failed (errno ' . (int)$errno . ')');
        die('Database connection failed.');
    }

    // Structured, sanitized error details. Server error text is never
    // returned or logged: mysqli messages embed SQL fragments, rejected
    // values and connection details inside quotes. PHP \Error messages
    // are fixed engine strings with no user data.
    private static function describeError($errno): string
    {
        return 'mysqli error ' . (int)$errno;
    }

    private static function describeThrowable(\Throwable $e): string
    {
        return ($e instanceof \Error)
            ? 'mysqli runtime error: ' . $e->getMessage()
            : self::describeError($e->getCode());
    }

    private function logFailure(string $operation, $errno): void
    {
        error_log('Stilmark\Database ' . $operation . ' failed (errno ' . (int)$errno . ')');
    }

    public function __call($method, $args){

        $this->debug(current($args));

        if(method_exists($this, $method)) {
            return $this->$method(...$args);
        } else {
            throw new Exception("Method doesn't exist");
        }
    }

    private function debug($sql)
    {
        if ($this->debug) {
            die($sql.';'.PHP_EOL);
        }
    }

    private function decodeJsonFields($row, $jsonFields = [])
    {
        if (empty($jsonFields) || empty($row)) {
            return $row;
        }
        
        foreach ($jsonFields as $field) {
            if (isset($row[$field]) && !is_null($row[$field])) {
                $decoded = json_decode($row[$field], true);
                $row[$field] = $decoded !== null ? $decoded : $row[$field];
            }
        }
        
        return $row;
    }

    private function query($sql)
    {
        // Every operation starts clean so lastError() reflects the
        // latest call, not a stale failure (CR-04).
        $this->error = null;

        if (!$this->usable) {
            $this->error = 'connection unusable — ' . ($this->unusableReason ?? 'mysqli error 0');
            $this->logFailure('query', 0);
            return false;
        }

        // mysqli_sql_exception covers server/query failures; \Error
        // covers calls on an uninitialized/closed mysqli object.
        try {
            $result = $this->mysqli->query($sql);
        } catch (\mysqli_sql_exception|\Error $e) {
            $this->error = self::describeThrowable($e);
            $this->logFailure('query', (int)$e->getCode());
            return false;
        }

        if ($result === false) {
            $errno = 0;
            try { $errno = (int)$this->mysqli->errno; } catch (\Throwable $t) {}
            $this->error = self::describeError($errno);
            $this->logFailure('query', $errno);
        }

        return $result;
    }

    function lastError()
    {
        return $this->error;
    }

    private function row($sql, $jsonFields = [])
    {
        if ($query = $this->query($sql)) {
            $this->result = $query->fetch_assoc() ?? [];
            $query->free();
            return $this->decodeJsonFields($this->result, $jsonFields);
        }
    }

    private function key($sql)
    {
        return array_keys($this->row($sql))[0];
    }

    private function keys($sql)
    {
        $row = $this->row($sql) ?? [];
        return array_keys($row);
    }

    private function value($sql)
    {
        return array_values($this->row($sql))[0];
    }

    private function values($sql)
    {
        $row = $this->row($sql) ?? [];
        return array_values($row);
    }

    private function list($sql, $jsonFields = [])
    {
        $this->result = [];
        if ($query = $this->query($sql)) {
            while ($row = $query->fetch_assoc()) {
                $this->result[] = $this->decodeJsonFields($row, $jsonFields);
            }
            $query->free();
            return $this->result;
        }
    }

    private function listId($sql, $key = 'id', $jsonFields = [])
    {
        $this->result = [];
        if (strpos($key, ' ')) {
            $keys = explode(' ', $key);
        }

        if ($query = $this->query($sql)) {
            while ($row = $query->fetch_assoc()) {
                $this->result[$row[$key]] = $this->decodeJsonFields($row, $jsonFields);
            }
            $query->free();
            return $this->result;
        }
    }

    private function groupId($sql, $key = 'id', $jsonFields = [])
    {
        $this->result = [];
        if ($query = $this->query($sql)) {
            while ($row = $query->fetch_assoc()) {
                $this->result[$row[$key]][] = $this->decodeJsonFields($row, $jsonFields);
            }
            $query->free();
            return $this->result;
        }
    }

    private function listFlat($sql)
    {
        $this->debug($sql);

        $this->result = [];
        if ($query = $this->query($sql)) {
            while ($row = $query->fetch_assoc()) {
                $this->result[current($row)] = next($row);
            }
            $query->free();
            return $this->result;
        }
    }

    function insert_id()
    {
        try {
            return $this->mysqli->insert_id;
        } catch (\Throwable $e) {
            return null;
        }
    }

    function affected_rows()
    {
        try {
            return $this->mysqli->affected_rows;
        } catch (\Throwable $e) {
            return null;
        }
    }

    function implodeVal($array, $isString = false)
    {
        foreach($array AS $n => $value) {
            $array[$n] = $this->val($value, $isString);
        }
        return implode(', ', $array);
    }

    function val($value, $isString = false)
    {
        // Trusted raw expressions are concatenated unescaped
        if ($value instanceof Expr) {
            return (string) $value;
        }

        // Quote if not a number or a numeric string
        if ($isString || !$this->isDecimalNumber($value)) {
            // Fail closed (CR-05): a value that cannot be escaped must
            // never reach SQL — not as '', not partially escaped. The
            // RuntimeException aborts assembly before query() runs.
            if (!$this->usable) {
                throw new \RuntimeException(
                    'Stilmark\\Database\\Sqli::val() — connection unusable; value not emitted'
                );
            }
            try {
                $escaped = $this->mysqli->real_escape_string($value ?? '');
            } catch (\mysqli_sql_exception|\Error $e) {
                $this->error = self::describeThrowable($e);
                $this->logFailure('real_escape_string', (int)$e->getCode());
                throw new \RuntimeException(
                    'Stilmark\\Database\\Sqli::val() — escaping failed; value not emitted', 0, $e
                );
            }
            if ($escaped === false) {
                $errno = 0;
                try { $errno = (int)$this->mysqli->errno; } catch (\Throwable $t) {}
                $this->error = self::describeError($errno);
                $this->logFailure('real_escape_string', $errno);
                throw new \RuntimeException(
                    'Stilmark\\Database\\Sqli::val() — escaping failed; value not emitted'
                );
            }
            $value = "'" . $escaped . "'";
        }

        return $value;
    }

    function isDecimalNumber($n)
    {
        return (string)(float)$n === (string)$n;
    }

    public static function instance()
    {
        return new sqli();
    }

    function info()
    {
        try {
            return $this->mysqli->info;
        } catch (\Throwable $e) {
            return null;
        }
    }

    function close()
    {
        try {
            $this->mysqli->close();
        } catch (\Throwable $e) {
        }
    }

    // Aliases
    private function idList($sql)
    {
        return $this->listId($sql);
    }

    private function flatList($sql)
    {
        return $this->listFlat($sql);
    }

    private function groupedList($sql)
    {
        return $this->groupId($sql);
    }

}