<?php

namespace Stilmark\Database\Tests;

/**
 * mysqli-compatible stub injected into `new Sqli($fake)` to exercise
 * the real Sqli error-handling code without a database.
 *
 * Simulates PHP >= 8.1 default mysqli report mode: failures throw
 * mysqli_sql_exception rather than returning false. Toggle the $fail*
 * flags to control which operations throw; $throwOnProps makes the
 * connection-state properties throw \Error, mirroring property access
 * on a dead mysqli connection.
 */
class FakeMysqliResult
{
    private array $rows;
    private int $pos = 0;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function fetch_assoc()
    {
        return $this->rows[$this->pos++] ?? null;
    }

    public function free()
    {
    }
}

class FakeMysqli
{
    public int $errno = 0;
    public string $error = '';
    public string $info = '';
    public int $connect_errno = 0;

    public bool $failQuery = false;
    public bool $failQueryError = false;
    public bool $failEscape = false;
    public bool $failCharsetThrow = false;
    public bool $failCharsetFalse = false;
    public ?string $charsetSet = null;
    public bool $throwOnProps = false;
    public array $resultRows = [['one' => 1]];
    public array $queries = [];

    public int $insertIdValue = 7;
    public int $affectedRowsValue = 3;

    public function __get($name)
    {
        if ($this->throwOnProps) {
            throw new \Error('Property access is not allowed yet');
        }
        return match ($name) {
            'insert_id' => $this->insertIdValue,
            'affected_rows' => $this->affectedRowsValue,
            'errno' => $this->errno,
            'error' => $this->error,
            'info' => $this->info,
            'connect_errno' => $this->connect_errno,
            'connect_error' => $this->connect_errno ? $this->error : null,
            default => null,
        };
    }

    public function query($sql)
    {
        $this->queries[] = $sql;
        if ($this->failQueryError) {
            // \Error — what PHP >= 8.1 mysqli throws on a dead/uninitialized object
            throw new \Error('mysqli object is not fully initialized');
        }
        if ($this->failQuery) {
            throw new \mysqli_sql_exception(
                "Table 'app.__definitely_missing__' doesn't exist", 1146
            );
        }
        return new FakeMysqliResult($this->resultRows);
    }

    public function real_escape_string($value)
    {
        if ($this->failEscape) {
            throw new \mysqli_sql_exception('server has gone away', 2006);
        }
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

    public function set_charset($charset)
    {
        $this->charsetSet = $charset;
        if ($this->failCharsetThrow) {
            throw new \mysqli_sql_exception("Unknown character set: 'utf8mb9'", 1115);
        }
        if ($this->failCharsetFalse) {
            $this->errno = 1115;
            return false;
        }
        return true;
    }

    public function character_set_name()
    {
        return 'utf8mb4';
    }

    public function close()
    {
        if ($this->throwOnProps) {
            throw new \Error('mysqli object is already closed');
        }
        return true;
    }
}
