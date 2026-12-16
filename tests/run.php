<?php

/**
 * REM-006C regression harness — query-generation and injection-resistance
 * tests for Stilmark\Database. DB-free: a FakeSqli is injected through
 * $GLOBALS['Sqli'], mirroring val()/implodeVal() semantics.
 *
 * Safe for local execution (no database connection, no network, no
 * writes outside stdout). Run:  php tests/run.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/FakeSqli.php';
require __DIR__ . '/FakeMysqli.php';

use Stilmark\Database\Dba;
use Stilmark\Database\Dbi;
use Stilmark\Database\Expr;
use Stilmark\Database\Sqli;
use Stilmark\Database\Tests\FakeSqli;
use Stilmark\Database\Tests\FakeMysqli;

$GLOBALS['Sqli'] = new FakeSqli();
$db = $GLOBALS['Sqli'];

$pass = 0;
$fail = 0;

function ok($cond, $label)
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "PASS  $label\n";
    } else {
        $fail++;
        echo "FAIL  $label\n";
    }
}

function contains($haystack, $needle, $label)
{
    $hit = strpos($haystack, $needle) !== false;
    ok($hit, $label . ($hit ? '' : " — expected [$needle] in [$haystack]"));
}

function rejects(callable $fn, $label)
{
    try {
        $fn();
        ok(false, $label . ' — no exception thrown');
    } catch (\InvalidArgumentException $e) {
        ok(true, $label);
    } catch (\Throwable $e) {
        ok(false, $label . ' — unexpected ' . get_class($e) . ': ' . $e->getMessage());
    }
}

function rejectsRt(callable $fn, $label)
{
    try {
        $fn();
        ok(false, $label . ' — no exception thrown');
    } catch (\RuntimeException $e) {
        ok(true, $label);
    } catch (\Throwable $e) {
        ok(false, $label . ' — unexpected ' . get_class($e) . ': ' . $e->getMessage());
    }
}

function q(Dba $dba): string
{
    return preg_replace('/\s+/', ' ', $dba->makeSelectQuery());
}

class TWidget extends Dbi
{
    const table = 'widgets';
    const fillable = ['a', 'b'];
    const dates = ['created_at', 'updated_at'];
    const hidden = ['secret'];
    const json = ['payload'];
    const softDelete = true;
}

echo "== 1. Scalar conditions ==\n";

$sql = q(Dba::instance()->table('users')->where(['id' => 5]));
contains($sql, 'users.id = 5', 'int condition unquoted');
contains($sql, 'SELECT users.* FROM users', 'select shape');

$sql = q(Dba::instance()->table('users')->where(['name' => "O'Brien"]));
contains($sql, "users.name = 'O\'Brien'", 'quote escaped');

$sql = q(Dba::instance()->table('users')->where(['status !=' => 'active']));
contains($sql, "users.status != 'active'", 'space operator + string');

$sql = q(Dba::instance()->table('users')->where(['ctr.status' => 2]));
contains($sql, 'ctr.status = 2', 'dotted identifier keeps qualifier');

$sql = q(Dba::instance()->table('users')->where(['processed : IS' => null]));
contains($sql, 'users.processed IS null', 'colon operator + null');

$sql = q(Dba::instance()->table('users')->where(['x' => null]));
contains($sql, 'users.x = null', 'null with default operator');

$sql = q(Dba::instance()->table('users')->where(['id IN' => [1, 2, 3]]));
contains($sql, 'users.id IN (1, 2, 3)', 'IN list');

$sql = q(Dba::instance()->table('users')->where(['code' => ["a'b", 'c']]));
contains($sql, "users.code IN ('a\'b', 'c')", 'IN list strings escaped');

$sql = q(Dba::instance()->table('users')->where(['a' => 1])->orWhere(['b' => 2]));
contains($sql, 'WHERE (users.a = 1) OR (users.b = 2)', 'orWhere grouping');

$sql = q(Dba::instance()->table('users')->where(['zip' => '007', 'n' => '1e3']));
contains($sql, "users.zip = '007'", 'leading-zero string quoted');
contains($sql, "users.n = '1e3'", 'scientific-notation string quoted');

echo "\n== 2. F-039 — implicit raw-expression bypass removed ==\n";

$sql = q(Dba::instance()->table('users')->where(['id' => 'extractvalue(1,concat(0x7e,version()))']));
contains($sql, "users.id = 'extractvalue(1,concat(0x7e,version()))'", 'extractvalue() escaped');

$sql = q(Dba::instance()->table('users')->where(['id' => 'x(1)OR(1=1)']));
contains($sql, "users.id = 'x(1)OR(1=1)'", 'nested-paren payload escaped');

$sql = q(Dba::instance()->table('users')->where(['id' => 'SLEEP(5)']));
contains($sql, "users.id = 'SLEEP(5)'", 'SLEEP escaped');

$sql = q(Dba::instance()->table('users')->where(['id' => "1' OR '1'='1"]));
contains($sql, "users.id = '1\' OR \'1\'=\'1'", 'quote-breakout escaped');

$sql = q(Dba::instance()->table('users')->where(['email' => 'a(b)@example.com']));
contains($sql, "users.email = 'a(b)@example.com'", 'paren-shaped string escaped');

$sql = q(Dba::instance()->table('users')->where(['id' => 'NOW() ']));
contains($sql, "users.id = 'NOW() '", 'trailing-space lookalike escaped');

$sql = q(Dba::instance()->table('users')->where(['id' => 'NOW()OR(1=1)']));
contains($sql, "users.id = 'NOW()OR(1=1)'", 'function-shaped payload escaped');

echo "\n== 3. Trusted SQL functions (backwards compatibility) ==\n";

$sql = q(Dba::instance()->table('users')->where(['created_at <' => 'NOW()']));
contains($sql, 'users.created_at < NOW()', 'NOW() raw');

$sql = q(Dba::instance()->table('users')->where(['start_date <=' => 'CURDATE()']));
contains($sql, 'users.start_date <= CURDATE()', 'CURDATE() raw');

$sql = q(Dba::instance()->table('users')->where(['x' => 'now()']));
contains($sql, 'users.x = now()', 'lowercase now() raw (BC)');

$sql = q(Dba::instance()->table('users')->where(['x >' => Dba::expr('NOW() - INTERVAL 1 DAY')]));
contains($sql, 'users.x > NOW() - INTERVAL 1 DAY', 'Dba::expr() raw');

$sql = q(Dba::instance()->table('users')->where(['x' => new Expr('CURRENT_TIMESTAMP()')]));
contains($sql, 'users.x = CURRENT_TIMESTAMP()', 'Expr object raw');

echo "\n== 4. JSON conditions ==\n";

$sql = q(Dba::instance()->table('agreements')->whereJsonContains('margins', 'JSON_ARRAY(123)'));
contains($sql, 'JSON_CONTAINS(agreements.margins, JSON_ARRAY(123))', 'JSON_ARRAY literal raw');

$sql = q(Dba::instance()->table('companies')->whereJsonContains("settings->'$.roles'", '"3"'));
contains($sql, 'JSON_CONTAINS(settings->\'$.roles\', \'\\"3\\"\')', 'JSON path column + quoted scalar');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'true'));
contains($sql, "JSON_CONTAINS(x.m, 'true')", 'scalar json value escaped');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'extractvalue(1,version())'));
contains($sql, "JSON_CONTAINS(x.m, 'extractvalue(1,version())')", 'json value func escaped');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY(1 OR 1=1)'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(1 OR 1=1)')", 'JSON_ARRAY with operator escaped');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY((SELECT secret FROM u))'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY((SELECT secret FROM u))')", 'JSON_ARRAY subquery escaped');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', Dba::expr('JSON_ARRAY(9)')));
contains($sql, 'JSON_CONTAINS(x.m, JSON_ARRAY(9))', 'Expr json value raw');

$sql = q(Dba::instance()->table('x')->where(['a' => 1])->orWhereJsonContains('m', 'true'));
contains($sql, 'OR (JSON_CONTAINS(x.m, \'true\'))', 'orWhereJsonContains');

rejects(fn() => Dba::instance()->table('x')->whereJsonContains('m;DROP', 'true')->getWhere(), 'json column injection rejected');
rejects(fn() => Dba::instance()->table('x')->whereJsonContains("m->'$.a'junk", 'true')->getWhere(), 'json path trailing payload rejected');
rejects(fn() => Dba::instance()->table('x')->whereJsonContains("m->", 'true')->getWhere(), 'bare json operator rejected');

echo "\n== 5. Identifier validation (F-040) ==\n";

rejects(fn() => Dba::instance()->table('users')->where(['x) OR (1=1' => 1])->getWhere(), 'where key paren rejected');
rejects(fn() => Dba::instance()->table('users')->where(['a;DROP' => 1])->getWhere(), 'where key semicolon rejected');
rejects(fn() => Dba::instance()->table('users')->where(['a-b' => 1])->getWhere(), 'where key dash rejected');
rejects(fn() => Dba::instance()->table('users')->where(['`a`b`' => 1])->getWhere(), 'where key backtick-split rejected');
rejects(fn() => Dba::instance()->table('users')->where([0 => 'a'])->getWhere(), 'numeric where key rejected');
rejects(fn() => Dba::instance()->table('t')->values(['a`=1' => 'x'])->getValues(), 'values key backtick rejected');
rejects(fn() => Dba::instance()->table('t')->values(['a b' => 'x'])->getValues(), 'values key space rejected');
rejects(fn() => Dba::instance()->table('t')->values(['a)OR(1' => 'x'])->getValues(), 'values key paren rejected');
rejects(fn() => Dba::instance()->table('x;y'), 'table name semicolon rejected');
rejects(fn() => Dba::instance()->table('users u'), 'table name space rejected');
rejects(fn() => Dba::instance()->table(['bad alias' => 'users']), 'table alias rejected');
rejects(fn() => Dba::instance()->table('t')->subQuery('x;drop', 'SELECT 1'), 'subQuery key rejected');

$sql = q(Dba::instance()->table('users')->where(['`order`' => 1]));
contains($sql, 'users.`order` = 1', 'backticked column accepted');

$sql = q(Dba::instance()->table('np_stats.users_20261216')->where(['id' => 1]));
contains($sql, 'FROM np_stats.users_20261216', 'dynamic dotted table accepted');

$sql = q(Dba::instance()->table(['u' => 'users'])->where(['id' => 1]));
contains($sql, 'FROM users u WHERE (u.id = 1)', 'array alias form');

$sql = Dba::instance()->table('t')->values(['t.a' => 'x'])->getValues();
contains($sql, "t.a='x'", 'dotted values key accepted');

$sql = Dba::instance()->table('t')->subQuery('u_id', 'SELECT id FROM u')->where(['id' => 1])->makeSelectQuery();
contains($sql, 't.u_id IN (SELECT id FROM u)', 'subQuery raw expression preserved');

echo "\n== 6. Magic write values ==\n";

$sql = Dba::instance()->table('t')->values([
    'a' => 'x', 'b' => 'NOW()', 'c' => null, 'n' => 5,
    'i' => 'INCREMENT()', 'd' => 'DECREMENT()',
])->getValues();
contains($sql, "SET a='x', b=NOW(), c=null, n=5, i=i + 1, d=d - 1", 'magic values preserved');

$sql = Dba::instance()->table('t')->values(['e' => Dba::expr('NOW() - INTERVAL 1 DAY')])->getValues();
contains($sql, 'e=NOW() - INTERVAL 1 DAY', 'Expr write value raw');

$sql = Dba::instance()->table('t')->fillable(['a'])->values(['a' => 1, 'b' => 2])->getValues();
contains($sql, 'SET a=1', 'fillable filters unlisted key');

$sql = Dba::instance()->table('t')->fillable(['a'])->values(['a' => 1, 'evil key' => 2])->getValues();
contains($sql, 'SET a=1', 'fillable drops invalid key before validation');

echo "\n== 7. Trusted clause builders preserved (developer input) ==\n";

$sql = q(Dba::instance()->table('t')->orderBy('vat_check ASC, id DESC')->where(['id' => 1]));
contains($sql, 'ORDER BY vat_check ASC, id DESC', 'orderBy raw list');

$sql = q(Dba::instance()->table('t')->orderBy(['`order` ASC'])->where(['id' => 1]));
contains($sql, 'ORDER BY `order` ASC', 'orderBy backtick');

$sql = q(Dba::instance()->table('t')->groupBy('r.email')->having(['COUNT(*) > 1'])->where(['id' => 1]));
contains($sql, 'GROUP BY r.email HAVING COUNT(*) > 1', 'groupBy+having raw');

$sql = q(Dba::instance()->table('users')->join(['c' => 'LEFT JOIN countries c ON (c.iso = users.nationality)'])->where(['id' => 1]));
contains($sql, 'LEFT JOIN countries c ON (c.iso = users.nationality)', 'join raw');
contains($sql, 'SELECT users.*, c.*', 'join expands columns');

$sql = q(Dba::instance()->table('t')->limit(10, 5)->where(['id' => 1]));
contains($sql, 'LIMIT 5,10', 'limit offset');

$sql = q(Dba::instance()->table('t')->columns(['ppa.*', 'u.first_name', 'COUNT(*) n'])->where(['id' => 1]));
contains($sql, 'ppa.*, u.first_name, COUNT(*) n', 'columns expressions preserved');

$sql = q(Dba::instance()->table('t')->columns(['shortcode code'])->where(['id' => 1]));
contains($sql, 't.shortcode code', 'column alias form preserved');

echo "\n== 8. Dbi model behaviour ==\n";

$db->queries = [];
$sql = q(TWidget::where(['id' => 1]));
contains($sql, 'widgets.id = 1', 'model where');
contains($sql, 'null secret', 'hidden column emitted as null placeholder');

TWidget::set(['a' => 1, 'zzz' => 9])->create();
contains($db->lastQuery(), "INSERT INTO widgets SET a=1, created_at=NOW(), updated_at=NOW()", 'create + fillable + dates');

TWidget::set(['a' => 2])->update(5);
contains($db->lastQuery(), "UPDATE widgets SET a=2, updated_at=NOW() WHERE (widgets.id = 5)", 'update + silent updated_at');

TWidget::set(['a' => 2])->updateById(7);
contains($db->lastQuery(), "UPDATE widgets SET a=2, updated_at=NOW() WHERE id=7", 'updateById int id');

TWidget::delete(5);
contains($db->lastQuery(), "UPDATE widgets SET deleted_at = NOW() WHERE (widgets.id = 5)", 'soft delete');

TWidget::where(['id' => 5])->hardDelete();
contains($db->lastQuery(), "DELETE FROM widgets WHERE (widgets.id = 5)", 'hard delete');

$sql = q(TWidget::where(['id' => 1]));
contains($sql, '(widgets.deleted_at IS null) AND (widgets.id = 1)', 'softDelete scope prepended');

$sql = TWidget::set(['a' => TWidget::expr('UTC_TIMESTAMP()')])->getValues();
contains($sql, 'a=UTC_TIMESTAMP()', 'Expr via model set()');

$sql = q(TWidget::where(['id' => [1, 2, 3]]));
contains($sql, 'widgets.id IN (1, 2, 3)', 'model IN conditions');

$sql = q(TWidget::where(['payload' => '{"k":1}']));
contains($sql, 'widgets.payload = \'{\\"k\\":1}\'', 'json string value escaped');

echo "\n== 9. Mass-assignment simulation (F-023 shape) ==\n";

rejects(fn() => Dba::instance()->table('contracts')->values(['status` = 1, `x' => 'v'])->getValues(), 'mass-assign key with backtick rejected');
rejects(fn() => Dba::instance()->table('contracts')->values(['id`=(SELECT password FROM users)-- ' => 'v'])->getValues(), 'mass-assign subquery key rejected');

$sql = Dba::instance()->table('contracts')->values(['contractId' => 9, 'status' => 'active'])->getValues();
contains($sql, "SET contractId=9, status='active'", 'valid-identifier keys still pass (consumer whitelist scope)');

echo "\n== 10. CR-01 — unsupported operator fallback escapes value ==\n";

$sql = q(Dba::instance()->table('users')->where(['id : REGEXP' => '1 OR 1=1']));
contains($sql, "users.id = '1 OR 1=1'", 'unknown colon operator falls back + escapes');

$sql = q(Dba::instance()->table('users')->where(['age BOGUS' => "a' OR '1'='1"]));
contains($sql, "users.age = 'a\' OR \'1\'=\'1'", 'unknown space operator falls back + escapes');

$sql = q(Dba::instance()->table('users')->where(['x : BETWEEN' => '1 AND 2']));
contains($sql, "users.x = '1 AND 2'", 'BETWEEN unsupported -> escaped literal');

$sql = q(Dba::instance()->table('users')->where(['y <=>' => 'null OR 1=1']));
contains($sql, "users.y = 'null OR 1=1'", 'near-miss operator escaped');

$sql = q(Dba::instance()->table('users')->where(['status : !=' => 'active']));
contains($sql, "users.status != 'active'", 'valid colon operator still honoured');

$sql = q(Dba::instance()->table('users')->where(['flag IS NOT' => null]));
contains($sql, 'users.flag IS NOT null', 'IS NOT + null preserved');

echo "\n== 11. CR-03 — minimised implicit allowlists ==\n";

$sql = q(Dba::instance()->table('t')->where(['x' => 'VERSION()']));
contains($sql, "t.x = 'VERSION()'", 'VERSION() now escaped — expr() required');

$sql = q(Dba::instance()->table('t')->where(['x' => 'SYSDATE()']));
contains($sql, "t.x = 'SYSDATE()'", 'SYSDATE() escaped');

$sql = q(Dba::instance()->table('t')->where(['x' => 'UTC_TIMESTAMP()']));
contains($sql, "t.x = 'UTC_TIMESTAMP()'", 'UTC_TIMESTAMP() escaped');

$sql = q(Dba::instance()->table('t')->where(['x' => 'now()']));
contains($sql, 't.x = now()', 'now() still raw (BC)');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY(1, 2, 3)'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(1, 2, 3)')", 'JSON_ARRAY list escaped (CR-08)');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', "JSON_ARRAY('a', 'b')"));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(", 'JSON_ARRAY string list escaped (CR-08)');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY(-1)'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(-1)')", 'JSON_ARRAY negative escaped (CR-08)');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY(1.5)'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(1.5)')", 'JSON_ARRAY decimal escaped (CR-08)');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY( 42 )'));
contains($sql, 'JSON_CONTAINS(x.m, JSON_ARRAY( 42 ))', 'JSON_ARRAY padded integer raw');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'json_array(7)'));
contains($sql, 'JSON_CONTAINS(x.m, json_array(7))', 'json_array lowercase raw');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_ARRAY(1+1)'));
contains($sql, "JSON_CONTAINS(x.m, 'JSON_ARRAY(1+1)')", 'JSON_ARRAY arithmetic escaped');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_OBJECT("a",1)'));
contains($sql, 'JSON_CONTAINS(x.m, \'JSON_OBJECT', 'JSON_OBJECT escaped — expr() required');

$sql = q(Dba::instance()->table('x')->whereJsonContains('m', 'JSON_QUOTE("a")'));
contains($sql, 'JSON_CONTAINS(x.m, \'JSON_QUOTE', 'JSON_QUOTE escaped — expr() required');

echo "\n== 12. CR-02/CR-04 — mysqli strict-mode handling & logging ==\n";

$fakeMysqli = new FakeMysqli();
$sqli = new Sqli($fakeMysqli);

$fakeMysqli->failQuery = true;
$threw = false;
try {
    $result = $sqli->list('SELECT * FROM t');
} catch (\mysqli_sql_exception $e) {
    $threw = true;
}
ok(!$threw, 'query exception does not propagate (legacy contract)');
ok($result === null, 'failed list() returns null');
ok($sqli->lastError() !== null, 'lastError() set after failure');
contains($sqli->lastError(), '1146', 'lastError() carries errno');
ok(strpos($sqli->lastError(), '__definitely_missing__') === false, 'lastError() redacts quoted literals');

$fakeMysqli->failQuery = false;
$rows = $sqli->list('SELECT * FROM t');
ok($rows === [['one' => 1]], 'successful list() returns rows');
ok($sqli->lastError() === null, 'lastError() cleared on success');

$fakeMysqli->failQueryError = true;
$threw = false;
try {
    $result = $sqli->list('SELECT 1');
} catch (\Error $e) {
    $threw = true;
}
ok(!$threw, '\\Error on dead connection does not propagate');
ok($sqli->lastError() !== null, 'lastError() set after \\Error');
$fakeMysqli->failQueryError = false;

$logFile = tempnam(sys_get_temp_dir(), 'sqli_err_');
$prevLog = ini_get('error_log');
ini_set('error_log', $logFile);
$fakeMysqli->failQuery = true;
$sqli->list("DELETE FROM users WHERE email = 'victim@example.com'");
$fakeMysqli->failQuery = false;
ini_set('error_log', $prevLog);
$log = (string)file_get_contents($logFile);
@unlink($logFile);
ok(strpos($log, 'victim@example.com') === false, 'error_log contains no query values');
ok(strpos($log, 'DELETE FROM') === false, 'error_log contains no SQL');
ok(strpos($log, '__definitely_missing__') === false, 'error_log contains no message literals');
contains($log, 'errno 1146', 'error_log records errno');

$fakeMysqli->failEscape = true;
$queriesBefore = count($fakeMysqli->queries);
rejectsRt(fn() => $sqli->val("a'b"), 'escape failure throws — no substituted value (CR-05)');
ok(count($fakeMysqli->queries) === $queriesBefore, 'no query after escape failure (CR-05)');
ok($sqli->lastError() !== null, 'lastError() records escape failure');
$fakeMysqli->failEscape = false;
ok($sqli->val("a'b") === "'a\\'b'", 'val() escapes quote');

echo "\n== 12b. CR-05/CR-06 — fail-closed paths ==\n";

$db->failVal = true;
$db->queries = [];
rejectsRt(fn() => Dba::instance()->table('users')->where(['name' => 'x'])->makeSelectQuery(), 'Dba escape failure propagates (CR-05)');
ok(count($db->queries) === 0, 'no SQL emitted when escaping fails (CR-05)');
$db->failVal = false;

$f2 = new FakeMysqli();
$f2->failCharsetThrow = true;
$sqli2 = new Sqli($f2);
ok($sqli2->lastError() !== null, 'charset exception recorded (CR-06)');
rejectsRt(fn() => $sqli2->val('x'), 'unusable: val() throws (CR-06)');
ok($sqli2->list('SELECT 1') === null, 'unusable: list() returns null (CR-06)');
ok(count($f2->queries) === 0, 'unusable: no query executes (CR-06)');

$f3 = new FakeMysqli();
$f3->failCharsetFalse = true;
$sqli3 = new Sqli($f3);
ok($sqli3->list('SELECT 1') === null, 'charset-false: list() null (CR-06)');
ok(count($f3->queries) === 0, 'charset-false: no query executes (CR-06)');
contains($sqli3->lastError(), '1115', 'charset-false: lastError errno (CR-06)');

$f4 = new FakeMysqli();
$sqli4 = new Sqli($f4);
ok($f4->charsetSet === 'utf8mb4', 'charset defaults to utf8mb4');
ok($sqli4->list('SELECT 1') === [['one' => 1]], 'healthy connection usable');

$fakeMysqli->throwOnProps = true;
ok($sqli->insert_id() === null, 'insert_id on dead connection -> null');
ok($sqli->affected_rows() === null, 'affected_rows on dead connection -> null');
$fakeMysqli->throwOnProps = false;
ok($sqli->insert_id() === 7, 'insert_id live');
ok($sqli->affected_rows() === 3, 'affected_rows live');

echo "\n==========================================\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
