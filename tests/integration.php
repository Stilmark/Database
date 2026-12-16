<?php

/**
 * REM-006C CR-02 integration harness — validates real mysqli behaviour
 * (connect, query, charset, escaping round-trip, error handling) under
 * the PHP >= 8.1 default exception report mode.
 *
 * Run inside the application environment (Multipass), with the same
 * DB_* env vars the library consumes:
 *
 *   set -a; . /www/legacy/.env; set +a
 *   php /www/stilmark/Database/tests/integration.php
 *
 * Safety: metadata reads and a connection-local TEMPORARY table only.
 * No production tables are read or written. Skips cleanly (exit 0)
 * when no DB env is configured.
 */

require __DIR__ . '/../vendor/autoload.php';

use Stilmark\Database\Sqli;

// -- Child mode: exercised by the connect-failure test below ---------
if (($argv[1] ?? '') === '--connect-fail-child') {
    new Sqli();          // expected to die('Database connection failed.')
    echo "UNEXPECTED-CONNECT-OK\n";
    exit(0);
}

// -------------------------------------------------------------------

$pass = 0; $fail = 0;
function ok($cond, $label)
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $label\n"; }
    else       { $fail++; echo "FAIL  $label\n"; }
}
function contains($haystack, $needle, $label)
{
    ok(strpos((string)$haystack, $needle) !== false, $label);
}

if (!getenv('DB_HOST') && !($_ENV['DB_HOST'] ?? null)) {
    echo "SKIP  no DB_* environment configured — run inside the app environment\n";
    exit(0);
}

echo "== Connect & charset ==\n";

$sqli = new Sqli();      // dies generically on failure — that is the test
ok(true, 'connect succeeded');
contains($sqli->value('SELECT @@character_set_connection'), 'utf8mb4', 'default charset utf8mb4');
ok($sqli->value('SELECT 1 AS one') == 1, 'scalar select works');

echo "\n== Escaping round-trip (TEMPORARY table only) ==\n";

$sqli->query('CREATE TEMPORARY TABLE dba_itest (id INT AUTO_INCREMENT PRIMARY KEY, v VARCHAR(64))');
$payload = "o'clock \"quoted\" \\ backslash";
$sqli->query('INSERT INTO dba_itest SET v=' . $sqli->val($payload));
ok($sqli->insert_id() > 0, 'insert_id returned');
ok($sqli->affected_rows() === 1, 'affected_rows = 1');
$row = $sqli->row('SELECT v FROM dba_itest WHERE id=' . $sqli->insert_id());
ok($row['v'] === $payload, 'escaped value round-trips intact');
$sqli->query('DROP TEMPORARY TABLE dba_itest');

echo "\n== Error handling (CR-02/CR-04) ==\n";

$threw = false;
try {
    $r = $sqli->list('SELECT * FROM dba__missing_table_xyz__');
} catch (\mysqli_sql_exception $e) {
    $threw = true;
}
ok(!$threw, 'query failure does not throw mysqli_sql_exception');
ok($r === null, 'failed list() returns null');
$err = $sqli->lastError();
ok($err !== null, 'lastError() populated');
contains($err, '1146', 'lastError() carries errno');
ok(strpos($err, 'dba__missing_table_xyz__') === false, 'lastError() redacts quoted literals');

ok($sqli->value('SELECT 2 AS two') == 2, 'subsequent query succeeds');
ok($sqli->lastError() === null, 'lastError() cleared on success');

echo "\n== Connect failure (child process) ==\n";

$env = 'DB_PASSWORD=__definitely_wrong__ DB_DATABASE=__definitely_wrong__';
$cmd = $env . ' ' . PHP_BINARY . ' ' . escapeshellarg(__FILE__) . ' --connect-fail-child 2>&1';
exec($cmd, $out, $code);
$out = implode("\n", $out);
contains($out, 'Database connection failed.', 'generic connect-failure message');
ok(strpos($out, 'Access denied') === false, 'connect failure leaks no server detail');
ok(strpos($out, 'UNEXPECTED-CONNECT-OK') === false, 'bad credentials did not connect');

echo "\n==========================================\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
