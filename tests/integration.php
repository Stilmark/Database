<?php

/**
 * REM-006C CR-02 integration harness — validates real mysqli behaviour
 * (connect, query, charset, escaping round-trip, error handling) under
 * the PHP >= 8.1 default exception report mode.
 *
 * OPERATOR-RUN inside the approved LOCAL environment (Multipass):
 *
 *   php /www/stilmark/Database/tests/integration.php --env-file /www/legacy/.env
 *
 * Environment is loaded in PHP via Symfony Dotenv (the same loader the
 * library's bootstrap uses) — never by shell-sourcing .env files.
 * Without --env-file, the harness uses the process environment only.
 *
 * Safety:
 *   - REFUSES any DB_HOST outside {localhost, 127.0.0.1, ::1} — the
 *     LOCAL development server only; this harness cannot reach a
 *     remote/production database.
 *   - Connection-local TEMPORARY table only; no existing tables are
 *     read or written.
 *   - Secrets are never printed.
 *
 * Outcomes (unambiguous — a SKIP is never reported as a pass):
 *   exit 0 = ALL PASS, exit 1 = FAIL, exit 2 = SKIP/REFUSE
 */

require __DIR__ . '/../vendor/autoload.php';

use Stilmark\Database\Sqli;
use Symfony\Component\Dotenv\Dotenv;

// -- Args -----------------------------------------------------------

$envFile = null;
$childMode = false;
foreach (array_slice($argv, 1) as $i => $arg) {
    if ($arg === '--env-file' && isset($argv[$i + 2])) {
        $envFile = $argv[$i + 2];
    }
    if ($arg === '--connect-fail-child') {
        $childMode = true;
    }
}

if ($envFile !== null && is_file($envFile)) {
    (new Dotenv())->usePutenv(true)->load($envFile);
}

// -- Child mode: exercised by the connect-failure test below ---------
// Credentials are corrupted in-process AFTER env load — nothing is
// sourced from the shell and no values are printed.
if ($childMode) {
    foreach (['DB_PASSWORD', 'DB_DATABASE'] as $k) {
        putenv($k . '=__definitely_wrong__');
        $_ENV[$k] = '__definitely_wrong__';
    }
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

$host = getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? '');
if ($host === '') {
    echo "SKIP  no DB_* environment configured — pass --env-file or set env\n";
    exit(2);
}
if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
    echo "REFUSE DB_HOST is not a LOCAL host — this harness is restricted to the local development database\n";
    exit(2);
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
ok(strpos($err, 'dba__missing_table_xyz__') === false, 'lastError() carries no literals');

ok($sqli->value('SELECT 2 AS two') == 2, 'subsequent query succeeds');
ok($sqli->lastError() === null, 'lastError() cleared on success');

echo "\n== Connect failure (child process) ==\n";

$cmd = PHP_BINARY . ' ' . escapeshellarg(__FILE__);
if ($envFile !== null) {
    $cmd .= ' --env-file ' . escapeshellarg($envFile);
}
$cmd .= ' --connect-fail-child 2>&1';
exec($cmd, $out, $code);
$out = implode("\n", $out);
contains($out, 'Database connection failed.', 'generic connect-failure message');
ok(strpos($out, 'Access denied') === false, 'connect failure leaks no server detail');
ok(strpos($out, 'UNEXPECTED-CONNECT-OK') === false, 'bad credentials did not connect');

echo "\n==========================================\n";
if ($fail === 0) {
    echo "ALL PASS ($pass assertions)\n";
} else {
    echo "$pass passed, $fail failed\n";
}
exit($fail ? 1 : 0);
