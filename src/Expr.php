<?php

namespace Stilmark\Database;

/**
 * Explicit trusted raw SQL expression.
 *
 * Values wrapped in Expr are concatenated into generated SQL without
 * escaping. Construct only from developer-controlled literals — never
 * from request data. Plain string values are always escaped, except
 * the fixed zero-argument allowlist kept for backwards compatibility
 * (see Dba::$safeFunctions).
 */
final class Expr
{
    private string $sql;

    public function __construct(string $sql)
    {
        $this->sql = $sql;
    }

    public function __toString(): string
    {
        return $this->sql;
    }
}
