<?php

namespace Stilmark\Database;

class Sqli
{
    private array $result;
    private object $mysqli;
    private ?string $error = null;
    public bool $debug;

    function __construct()
	{
        $this->debug = false;
        $this->result = [];

        $host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
        $user = $_ENV['DB_USERNAME'] ?? getenv('DB_USERNAME') ?: '';
        $pass = $_ENV['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '';
        $name = $_ENV['DB_DATABASE'] ?? getenv('DB_DATABASE') ?: null;

        $this->mysqli = mysqli_init();

        $flags = 0;
        if (filter_var($_ENV['DB_SSL'] ?? getenv('DB_SSL'), FILTER_VALIDATE_BOOLEAN)) {
            $this->mysqli->ssl_set(null, null, null, null, null);
            $flags = MYSQLI_CLIENT_SSL;
        }

        $this->mysqli->real_connect($host, $user, $pass, $name, null, null, $flags);

        if ($this->mysqli->connect_error) {
            error_log('Stilmark\Database connection failed: ' . $this->mysqli->connect_error);
            die('Database connection failed.');
        }

        $this->mysqli->set_charset(($_ENV['DB_CHARSET'] ?? getenv('DB_CHARSET')) ?: 'utf8mb4');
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
        $result = $this->mysqli->query($sql);

        if ($result === false) {
            $this->error = $this->mysqli->error;
            error_log('Stilmark\Database query failed: ' . $this->mysqli->error);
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
        return $this->mysqli->insert_id;
    }

    function affected_rows()
    {
        return $this->mysqli->affected_rows;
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
            $value = "'" .$this->mysqli->real_escape_string($value ?? ''). "'";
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
        return $this->mysqli->info;
    }

    function close()
    {
        $this->mysqli->close();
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