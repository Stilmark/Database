<?php

namespace Stilmark\Database;

class Sqli
{
    private array $result;
    private object $mysqli;
    private ?string $error = null;
    public bool $debug;

    function __construct(?object $mysqli = null)
	{
        $this->debug = false;
        $this->result = [];

        // Test seam: an already-connected mysqli(-compatible) object may
        // be injected. Consumer usage (new Sqli()) is unaffected.
        if ($mysqli !== null) {
            $this->mysqli = $mysqli;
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

        try {
            $this->mysqli->set_charset(($_ENV['DB_CHARSET'] ?? getenv('DB_CHARSET')) ?: 'utf8mb4');
        } catch (\mysqli_sql_exception $e) {
            $this->error = self::describeError($e->getCode(), $e->getMessage());
            $this->logFailure('set_charset', $e->getCode());
        }
	}

    private function failConnection($errno)
    {
        error_log('Stilmark\Database connection failed (errno ' . (int)$errno . ')');
        die('Database connection failed.');
    }

    // Redact quoted literals — mysqli error messages embed SQL
    // fragments and rejected values inside single quotes.
    private static function describeError($errno, $message): string
    {
        $message = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'[redacted]'", (string)$message);
        return 'mysqli error ' . (int)$errno . ': ' . $message;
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

        // mysqli_sql_exception covers server/query failures; \Error
        // covers calls on an uninitialized/closed mysqli object.
        try {
            $result = $this->mysqli->query($sql);
        } catch (\mysqli_sql_exception|\Error $e) {
            $this->error = self::describeError($e->getCode(), $e->getMessage());
            $this->logFailure('query', $e->getCode());
            return false;
        }

        if ($result === false) {
            $this->error = self::describeError($this->mysqli->errno, $this->mysqli->error);
            $this->logFailure('query', $this->mysqli->errno);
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
            try {
                $escaped = $this->mysqli->real_escape_string($value ?? '');
            } catch (\mysqli_sql_exception|\Error $e) {
                $this->error = self::describeError($e->getCode(), $e->getMessage());
                $this->logFailure('real_escape_string', $e->getCode());
                $escaped = '';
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