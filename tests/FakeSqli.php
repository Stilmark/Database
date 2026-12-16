<?php

namespace Stilmark\Database\Tests;

use Stilmark\Database\Expr;

/**
 * DB-free Sqli stand-in for query-generation tests.
 *
 * Mirrors Sqli::val()/isDecimalNumber()/implodeVal() semantics using a
 * character-for-character equivalent of mysqli real_escape_string
 * (\0, \n, \r, \, ', ", \x1a). All query methods record their SQL and
 * return canned results instead of touching a connection.
 */
class FakeSqli
{
    public bool $debug = false;
    public bool $failVal = false;
    public array $queries = [];
    public $rowResult = [];
    public $listResult = [];
    public $insertId = 1;
    public $affectedRows = 1;
    public ?string $error = null;

    private function escape($value): string
    {
        return strtr($value ?? '', [
            "\0" => '\\0',
            "\n" => '\\n',
            "\r" => '\\r',
            "\\" => '\\\\',
            "'" => "\\'",
            '"' => '\\"',
            "\x1a" => '\\Z',
        ]);
    }

    public function val($value, $isString = false)
    {
        if ($this->failVal) {
            // Mirrors Sqli::val() fail-closed behaviour (CR-05)
            throw new \RuntimeException('FakeSqli::val() — escaping failed; value not emitted');
        }
        if ($value instanceof Expr) {
            return (string) $value;
        }
        if ($isString || !$this->isDecimalNumber($value)) {
            $value = "'" . $this->escape($value) . "'";
        }
        return $value;
    }

    public function isDecimalNumber($n)
    {
        return (string)(float)$n === (string)$n;
    }

    public function implodeVal($array, $isString = false)
    {
        foreach ($array as $n => $value) {
            $array[$n] = $this->val($value, $isString);
        }
        return implode(', ', $array);
    }

    public function query($sql)
    {
        $this->queries[] = $sql;
        return true;
    }

    public function row($sql, $jsonFields = [])
    {
        $this->queries[] = $sql;
        return $this->rowResult;
    }

    public function keys($sql)
    {
        $this->queries[] = $sql;
        return array_keys($this->rowResult);
    }

    public function values($sql)
    {
        $this->queries[] = $sql;
        return array_values($this->rowResult);
    }

    public function list($sql, $jsonFields = [])
    {
        $this->queries[] = $sql;
        return $this->listResult;
    }

    public function listId($sql, $key = 'id', $jsonFields = [])
    {
        $this->queries[] = $sql;
        return $this->listResult;
    }

    public function idList($sql, $key = 'id')
    {
        return $this->listId($sql, $key);
    }

    public function groupId($sql, $key = 'id', $jsonFields = [])
    {
        $this->queries[] = $sql;
        return $this->listResult;
    }

    public function groupedList($sql, $key = 'id')
    {
        return $this->groupId($sql, $key);
    }

    public function listFlat($sql)
    {
        $this->queries[] = $sql;
        return $this->listResult;
    }

    public function flatList($sql)
    {
        return $this->listFlat($sql);
    }

    public function insert_id()
    {
        return $this->insertId;
    }

    public function affected_rows()
    {
        return $this->affectedRows;
    }

    public function lastError()
    {
        return $this->error;
    }

    public function info()
    {
        return '';
    }

    public function close()
    {
    }

    public function lastQuery(): string
    {
        return end($this->queries) ?: '';
    }
}
