<?php

namespace Stilmark\Database;

use Stilmark\Database\Sqli;

class Dba
{
    /**
     * Zero-argument, read-only SQL functions that remain permitted as
     * unquoted string values for backwards compatibility. Anything
     * else shaped like an expression must be passed explicitly via
     * Dba::expr() or it is escaped as a plain string.
     */
    private const SAFE_FUNCTIONS = [
        'NOW()', 'CURDATE()', 'CURTIME()', 'SYSDATE()',
        'UTC_DATE()', 'UTC_TIME()', 'UTC_TIMESTAMP()',
        'CURRENT_DATE()', 'CURRENT_TIME()', 'CURRENT_TIMESTAMP()',
        'LOCALTIME()', 'LOCALTIMESTAMP()',
        'CURRENT_USER()', 'SESSION_USER()', 'SYSTEM_USER()', 'USER()',
        'CURRENT_ROLE()', 'DATABASE()', 'SCHEMA()', 'VERSION()',
        'CONNECTION_ID()', 'LAST_INSERT_ID()', 'ROW_COUNT()',
        'FOUND_ROWS()', 'UUID()'
    ];

    /**
     * Magic write-path values kept for backwards compatibility.
     * INCREMENT()/DECREMENT() expand to column arithmetic on the
     * (now identifier-validated) column name.
     */
    private const MAGIC_VALUES = ['NOW()', 'CURDATE()', 'INCREMENT()', 'DECREMENT()'];

    /**
     * JSON_* constructors permitted as unquoted json_contains values,
     * restricted to literal arguments (numbers, quoted strings,
     * punctuation) — no parentheses, unquoted identifiers, operators
     * or subqueries can reach the SQL string.
     */
    private const JSON_EXPRESSION_PATTERN =
        '/^JSON_(?:ARRAY|OBJECT|QUOTE|EXTRACT|UNQUOTE|VALID)\(\s*(?:[\d\s.,+\-*\/%]|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")*\)$/i';

    protected $sqli;
    private ?string $table, $tableAlias, $tableName;
    private int $limit, $offset;
    private array $values, $columns, $visible, $join, $with, $where, $operators, $orderBy, $groupBy, $having, $subQuery;
    private bool $persist, $debug;

    public bool $softDelete, $silentUpdate;
    public array $fillable, $dates, $hidden, $json;

    function __construct()
    {
    	$this->sqli = (isset($GLOBALS['Sqli'])) ? $GLOBALS['Sqli']:new Sqli();
        $this->init();
    }

    function init() {
        $this->table = '';
        $this->tableAlias = null;
        $this->values = [];
        $this->columns = [];
        $this->visible = [];
        $this->hidden = [];
        $this->fillable = [];
        $this->dates = [];
        $this->json = [];
        $this->softDelete = false;
        $this->join = [];
        $this->with = [];
        $this->where = [];
        $this->operators = ['=', '!=', '>=', '<=', '>', '<', 'LIKE', 'NOT LIKE', 'IS', 'IS NOT', 'IN', 'NOT IN'];
        $this->orderBy = [];
        $this->groupBy = [];
        $this->having = [];
        $this->limit = 0;
        $this->offset = 0;
        $this->persist = false;
        $this->silentUpdate = false;
        $this->subQuery = [];
        $this->debug = false;
    }

    public static function instance() {
        return new Dba();
    }

    /*
     * Setters
     */

    /**
     * Wrap a trusted raw SQL expression for use as a condition or
     * write value. Never wrap request-controlled data.
     */
    public static function expr(string $sql): Expr
    {
        return new Expr($sql);
    }

    private function isTrustedExpression($value): bool
    {
        if ($value instanceof Expr) {
            return true;
        }
        return is_string($value)
            && in_array(strtoupper($value), self::SAFE_FUNCTIONS, true);
    }

    private function isJsonExpression($value): bool
    {
        return is_string($value) && preg_match(self::JSON_EXPRESSION_PATTERN, $value) === 1;
    }

    private static function isIdentifier($name): bool
    {
        return is_string($name) && preg_match(
            '/^([A-Za-z_][A-Za-z0-9_$]*|`[^`\x00-\x1f]+`)(\.([A-Za-z_][A-Za-z0-9_$]*|`[^`\x00-\x1f]+`))*$/',
            $name
        ) === 1;
    }

    private static function isJsonColumn($name): bool
    {
        if (self::isIdentifier($name)) {
            return true;
        }
        return is_string($name) && preg_match(
            '/^([A-Za-z_][A-Za-z0-9_$]*|`[^`\x00-\x1f]+`)(\.([A-Za-z_][A-Za-z0-9_$]*|`[^`\x00-\x1f]+`))?\s*(->>|->)\s*(\'[^\']*\'|"[^"]*")$/',
            $name
        ) === 1;
    }

    private function requireIdentifier($name, string $context = 'identifier')
    {
        if (!self::isIdentifier($name)) {
            throw new \InvalidArgumentException('Invalid '.$context.' rejected by Stilmark\\Database identifier validation');
        }
        return $name;
    }

    private function requireJsonColumn($name)
    {
        if (!self::isJsonColumn($name)) {
            throw new \InvalidArgumentException('Invalid JSON column rejected by Stilmark\\Database identifier validation');
        }
        return $name;
    }

    function table($table)
    {
        if (is_array($table)) {
            $this->tableAlias = key($table);
            $this->tableName = current($table);
            $this->requireIdentifier($this->tableName, 'table name');
            $this->requireIdentifier($this->tableAlias, 'table alias');
            $this->table = $this->tableName.' '.$this->tableAlias;
        } else {
            $this->requireIdentifier($table, 'table name');
            $this->table = $this->tableName = $table;
        }
        return $this;
    }

    function dates($dates = [])
    {
        if (!is_array($dates)) {
            $dates = [$dates];
        }
        $this->dates = $dates;
        return $this;
    }

    function includeDeleted() {
        $this->softDelete = false;
        return $this;
    }

    function columns($columns = [])
    {
        if (!is_array($columns)) {
            $columns = [$columns];
        }
        $this->columns = array_merge($this->columns, $columns);
        return $this;
    }

    function fillable($columns = [])
    {
        if (!is_array($columns)) {
            $columns = [$columns];
        }
        $this->fillable = array_merge($this->fillable, $columns);
        return $this;
    }

    function hidden($columns = [])
    {
        if (!is_array($columns)) {
            $columns = [$columns];
        }
        $this->hidden = $columns;
        return $this;
    }

    function json($columns = [])
    {
        if (!is_array($columns)) {
            $columns = [$columns];
        }
        $this->json = $columns;
        return $this;
    }

    function visible($columns = [])
    {
        if (!is_array($columns)) {
            $columns = [$columns];
        }

        foreach($columns AS $column) {
            if (preg_match('/([a-z_]+)$/i', $column, $match)) {
                $this->visible[$match[0]] = $column;
            }
        }

        return $this;
    }

    function values($values = [])
    {
        $this->values = array_merge($this->values, $values);
        return $this;
    }

    function where($conditions = [])
    {
        $this->where[] = ['operator' => 'AND', 'conditions' => $conditions];
        return $this;
    }

    function orWhere($conditions = [])
    {
        $this->where[] = ['operator' => 'OR', 'conditions' => $conditions];
        return $this;
    }

    function whereJsonContains($column, $value)
    {
        $this->where[] = [
            'operator' => 'AND', 
            'conditions' => [
                $column => ['json_contains' => $value]
            ]
        ];
        return $this;
    }

    function orWhereJsonContains($column, $value)
    {
        $this->where[] = [
            'operator' => 'OR', 
            'conditions' => [
                $column => ['json_contains' => $value]
            ]
        ];
        return $this;
    }

    function setConditions($conditions)
    {
        if ($conditions) {
            if (is_array($conditions)) {
                $this->where($conditions);
            } else {
                $this->where(['id' => $conditions]);
            }
        }
    }

    function orderBy($orderBy = [])
    {
        if (!is_array($orderBy)) {
            $orderBy = [$orderBy];
        }
        $this->orderBy = array_merge($this->orderBy, $orderBy);
        return $this;
    }

    function groupBy($groupBy = [])
    {
        if (!is_array($groupBy)) {
            $groupBy = [$groupBy];
        }
        $this->groupBy = array_merge($this->groupBy, $groupBy);;
        return $this;
    }

    function having($having = '')
    {
        $this->having = $having;
        return $this;
    }

    function limit(int $limit = 0, int $offset = 0): Dba
    {
        $this->limit = $limit;
        $this->offset = $offset;
        return $this;
    }

    function offset(int $offset = 0): Dba
    {
        $this->offset = $offset;
        return $this;
    }

    function join($join = [])
    {
        $this->join = $join;
        return $this;
    }

    function subQuery($key = 'id', $query = '')
    {
        $this->requireIdentifier($key, 'subquery column');
        $this->subQuery[$key] = $query;
        return $this;
    }

    function silentUpdate()
    {
        $this->silentUpdate = true;
        return $this;
    }

    function debug()
    {
        $this->sqli->debug = $this->debug = true;
        return $this;
    }

    /*
     * Assemble query
     */

    function makeSelectQuery()
    {
        $sql = sprintf(
            'SELECT %s FROM %s %s %s %s %s %s',
            $this->getColumns(),
            $this->table,
            $this->getJoin(),
            $this->getWhere(),
            $this->getGroup(),
            $this->getOrder(),
            $this->getLimit()
        );

        return trim($sql);
    }

    function getValues()
    {
        $values = $this->values;

        foreach($values AS $column => $value) {
            if ($this->fillable && !in_array($column, $this->fillable)) {
                unset($values[$column]);
                continue;
            }
            $this->requireIdentifier($column, 'column name');
            if (!in_array($value, self::MAGIC_VALUES, true) && !$value instanceof Expr) {
               if (!is_null($value)) {
                    $value = $this->sqli->val($value);
                } else {
                    $value = 'null';
                }
            } elseif ($value === 'INCREMENT()') {
                $value = $column.' + 1';
            } elseif ($value === 'DECREMENT()') {
                $value = $column.' - 1';
            }
            $values[$column] = $column.'='.$value;
        }

        if (count($values)) {
            return 'SET '. implode(', ', array_unique($values));
        }
    }

    function getColumns()
    {
        $columns = $this->columns;

        if (!count($columns)) {
            $columns = array_keys($this->visible);
        }

        if (!count($columns) && !count($this->visible)) {
            $columns = ['*'];
            if (count($this->join) > 0) {
                foreach($this->join AS $table => $join) {
                    $columns[] = $table.'.*';
                }
            }
        }

        if ($this->hidden) {
            foreach($this->hidden AS $key) {
                $columns[$key] = 'null ' . $key;
            }
        }

        foreach($columns AS $key => $value) {
            if (count($this->visible)) {
                if (isset($this->visible[$value])) {
                    $columns[$key] = $this->visible[$value];
                } else {
                    unset($columns[$key]);    
                }
                continue;
            }
            if (!strpos($value, '.') && !strpos($value, '(') && !str_starts_with($value, 'null')) {
                $columns[$key] = ($this->tableAlias ?? $this->table).'.'.$value;
            }
        }

        return implode(', ', array_unique($columns));
    }

   function getJoin()
   {
        if (empty($this->join)) {
            return false;
        }
        $joins = [];
        foreach($this->join AS $table => $join) {
            $joins[] = $join;
        }
        return implode(' ', $joins);
    }

    function getWhere()
    {
        if (!$this->where) {
            return false;
        }

        if ($this->softDelete && !$this->persist) {
            array_unshift($this->where, [
                'operator' => 'AND',
                'conditions' => [
                    'deleted_at IS' => null
                ]
            ]);
        }

        $filterSet = [];

        foreach($this->where AS $n => $where) {

            $filter = [];

            foreach($where['conditions'] AS $column => $value) {

                $column = trim(preg_replace('/\s+/', ' ', $column));
                $operator = '=';

                if (strpos($column, ':')) {
                    $arg = explode(':',$column);
                    if (count($arg) == 2) {
                        $column = trim($arg[0]);
                        $operator = strtoupper(trim(end($arg)));
                    }
                } elseif (strpos($column, ' ')) {
                    $arg = explode(' ', $column);
                    $column = $arg[0];
                    $end = implode( ' ',array_slice($arg, 1));
                    $operator = strtoupper($end);
                }

                if (is_array($value) && isset($value['json_contains'])) {
                    $this->requireJsonColumn($column);
                } else {
                    $this->requireIdentifier($column, 'column name');
                }

                if (!is_array($value)) {

                    if (in_array($operator, $this->operators)) {
                        if (!is_null($value) && !$this->isTrustedExpression($value)) {
                            $value = $this->sqli->val($value);
                        }
                    } else {
                        $operator = '=';
                    }

                    if (is_null($value)) {
                        $value = 'null';
                    }

                    $filter[] = (!strpos($column, '.') ? ($this->tableAlias ?? $this->table).'.':'').$column.' '.$operator.' '.$value;

                } elseif (isset($value['json_contains'])) {
                    // Handle JSON_CONTAINS operations
                    $jsonValue = $value['json_contains'];
                    if (!$this->isTrustedExpression($jsonValue) && !$this->isJsonExpression($jsonValue)) {
                        $jsonValue = $this->sqli->val($jsonValue);
                    }
                    $filter[] = 'JSON_CONTAINS('.(!strpos($column, '.') ? ($this->tableAlias ?? $this->table).'.':'').$column.', '.$jsonValue.')';

                } else {

                    if (!in_array($operator, ['IN', 'NOT IN'])) {
                        $operator = 'IN';
                    }

                    $filter[] = (!strpos($column, '.') ? ($this->tableAlias ?? $this->table).'.':'').$column.' '.$operator.' ('.$this->sqli->implodeVal($value).')';
                }
            }

            if (!empty($this->subQuery)) {
                foreach($this->subQuery AS $key => $query) {
                    $filter[] = ($this->tableAlias ?? $this->table).'.'.$key.' IN ('.$query.')';
                }
            }

            if (count($filter) > 0) {
                $filterSet[] = ($n > 0 ? $where['operator'].' ':'').'('.implode(' AND ', $filter).')';
            }
        }

        if (count($filterSet)) {
            return 'WHERE '.implode(' ',$filterSet);
        }
    }

    function getGroup()
    {
        if (empty($this->groupBy)) {
            return false;
        }
        $str = 'GROUP BY '.implode(', ', $this->groupBy);
        if (!empty($this->having)) {
            $str .= ' HAVING '.implode(', ', $this->having);
        }
        return $str;
    }

    function getOrder()
    {
        if (empty($this->orderBy)) {
            return false;
        }
        return 'ORDER BY '.implode(', ', $this->orderBy);

    }

    function getLimit()
    {
        if ($this->limit == 0) {
            return false;
        }
        return 'LIMIT '.$this->offset.','.$this->limit;
    }

    /*
     * Create / replace
     */

    function create()
    {
        $this->persist = true;

        if (!count($this->values)) {
            return false;
        }
        if (count($this->dates) && in_array('created_at', $this->dates)) {
            $this->values(['created_at' => 'NOW()']);
        }
        if (count($this->dates) && in_array('updated_at', $this->dates)) {
            $this->values(['updated_at' => 'NOW()']);
        }
        $sql = sprintf('INSERT INTO %s %s', $this->tableName, $this->getValues());
        $this->sqli->query($sql);

        return ['id' => $this->sqli->insert_id() ?? null];
    }

    function replace()
    {
        $this->persist = true;

        if (!count($this->values)) {
            return false;
        }
        if (count($this->dates) && in_array('updated_at', $this->dates)) {
            $this->values(['updated_at' => 'NOW()']);
        }
        $sql = sprintf('REPLACE INTO %s %s', $this->table, $this->getValues());
        $this->sqli->query($sql);

        return ['id' => $this->sqli->insert_id()];
    }

    /*
     * Update
     */

    function updateById(Int $id, Array $values = [])
    {
        $this->persist = true;

        if (count($values)) {
            $this->values($values);
        }
        if (count($this->dates) && !$this->silentUpdate && in_array('updated_at', $this->dates)) {
            $this->values(['updated_at' => 'NOW()']);
        }
        $sql = sprintf('UPDATE %s %s WHERE id=%d', $this->table, $this->getValues(), $id);
        $this->sqli->query($sql);

        return ['affected_rows' => $this->sqli->affected_rows()];
    }

    function update($conditions = false)
    {
        $this->persist = true;
        $this->setConditions($conditions);

        if ($this->dates && !$this->silentUpdate && in_array('updated_at', $this->dates)) {
            $this->values(['updated_at' => 'NOW()']);
        }

        if (!$this->where) {
            die('Missing where conditions'.PHP_EOL);
        }

        $sql = sprintf('UPDATE %s %s %s', $this->table, $this->getValues(), $this->getWhere());
        $this->sqli->query($sql);

        return ['affected_rows' => $this->sqli->affected_rows()];
    }

    /*
     * Delete
     */

    function delete($conditions = false)
    {
        $this->persist = true;
        $this->setConditions($conditions);

        if (!count($this->where)) {
            die('Delete query requires WHERE scope');
        }
        if ($this->softDelete) {
            $sql = sprintf('UPDATE %s SET deleted_at = NOW() %s', $this->table, $this->getWhere());
            $this->sqli->query($sql);
        } else {
            $sql = sprintf('DELETE FROM %s %s', $this->table, $this->getWhere());
            $this->sqli->query($sql);
        }

        return ['affected_rows' => $this->sqli->affected_rows()];
    }

    function hardDelete($conditions = false)
    {
        $this->softDelete = false;
        return $this->delete($conditions);
    }

    function truncate()
    {
        $sql = sprintf('TRUNCATE %s', $this->table);
        $this->sqli->query($sql);

        return ['affected_rows' => $this->sqli->affected_rows()];
    }

    /*
     * Getters
     */

    function get(
        $conditions = null
    ){
        if (is_null($conditions)) {
            return [];
        }

        if (!is_array($conditions)) {
            $conditions = ['id' => $conditions];
        }

        return $this->where($conditions)->row();
    }

    function getAll(
        array $conditions = []
    ){
        return $this->where($conditions)->list();
    }

    function getGrouped(
        string $column,
        array $conditions = []
    ){
        return $this->where($conditions)->groupId( $column );
    }

    function with(array $tables)
    {
        $this->with = $tables;
        return $this;
    }

    /*
     * Fetch rows
     */

    function row( $conditions = false )
    {
        $this->setConditions($conditions);
        return $this->sqli->row( $this->makeSelectQuery(), $this->json );
    }

    function rowKeys() {
        return $this->sqli->keys( $this->makeSelectQuery() );
    }

    function rowValues( $conditions = false ) {
        $this->setConditions($conditions);
        return $this->sqli->values( $this->makeSelectQuery() );
    }

    /*
     * Fetch lists
     */

    function list( $id = null )
    {
    	if ($id != null) {
    		return $this->sqli->listId( $this->makeSelectQuery(), $id, $this->json);
    	} else {
    		return $this->sqli->list( $this->makeSelectQuery(), $this->json );
    	}
    }

    function groupId( $id = 'id' )
    {
        return $this->sqli->groupId( $this->makeSelectQuery(), $id, $this->json);
    }

    function listId( $id = 'id' )
    {
        return $this->list( $id );
    }

    function listFlat()
    {
        return $this->sqli->listFlat( $this->makeSelectQuery() );
    }

    // Aliases

    function idList( $id = 'id' )
    {
        return $this->listId( $id );
    }

    function groupedList( $id = 'id' )
    {
        return $this->groupId( $id );
    }

    function flatList()
    {
        return $this->listFlat();
    }

    function insert()
    {
        return $this->create();
    }

    function set($values = [])
    {
        return $this->values($values);
    }

    function rowId( int $id )
    {
        return $this->row($id);
    }

}
