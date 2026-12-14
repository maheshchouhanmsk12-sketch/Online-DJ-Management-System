<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/../initialize.php';
require_once __DIR__ . '/../classes/D1Connection.php';

$cfToken = defined('CF_API_TOKEN') ? CF_API_TOKEN : '';
$cfAccount = defined('CF_ACCOUNT_ID') ? CF_ACCOUNT_ID : '';
$cfDbId = defined('CF_D1_DATABASE_ID') ? CF_D1_DATABASE_ID : '';

if ($cfToken === '' || $cfAccount === '' || $cfDbId === '') {
    fwrite(STDERR, "Missing CF_API_TOKEN, CF_ACCOUNT_ID, or CF_D1_DATABASE_ID.\n");
    exit(1);
}

$client = new CloudflareD1Client($cfAccount, $cfDbId, $cfToken, 30);

// Quick connectivity & permission check
$ping = $client->query('SELECT 1 AS ok');
if (!$ping['success']) {
    fwrite(STDERR, "Cloudflare D1 connection failed ({$ping['errno']}): {$ping['error']}\n");
    exit(1);
}

$sqlFile = __DIR__ . '/odjms_db_d1.sql';
if (!is_file($sqlFile)) {
    fwrite(STDERR, "Schema file not found: {$sqlFile}\n");
    exit(1);
}

/**
 * Split SQL script into individual statements, preserving BEGIN...END trigger blocks and string literals.
 */
function splitSqlStatements($sql)
{
    $statements = array();
    $len = strlen($sql);
    $buf = '';
    $inSingle = false;
    $inDouble = false;
    $inTrigger = false;

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if (!$inSingle && !$inDouble && $ch === '-' && $next === '-') {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            continue;
        }

        $buf .= $ch;

        if ($inSingle) {
            if ($ch === "'" && $next === "'") {
                $buf .= $next;
                $i++;
            } elseif ($ch === "'") {
                $inSingle = false;
            }
            continue;
        }

        if ($inDouble) {
            if ($ch === '"' && $next === '"') {
                $buf .= $next;
                $i++;
            } elseif ($ch === '"') {
                $inDouble = false;
            }
            continue;
        }

        if ($ch === "'") {
            $inSingle = true;
            continue;
        }
        if ($ch === '"') {
            $inDouble = true;
            continue;
        }

        if (!$inTrigger && preg_match('/\bCREATE\s+TRIGGER\b/i', $buf)) {
            $inTrigger = true;
        }

        if ($ch === ';') {
            if ($inTrigger) {
                if (preg_match('/\bEND\s*;\s*$/i', $buf)) {
                    $stmt = trim($buf);
                    if ($stmt !== '') {
                        $statements[] = $stmt;
                    }
                    $buf = '';
                    $inTrigger = false;
                }
            } else {
                $stmt = trim($buf);
                if ($stmt !== '') {
                    $statements[] = $stmt;
                }
                $buf = '';
            }
        }
    }

    $tail = trim($buf);
    if ($tail !== '') {
        $statements[] = $tail;
    }

    return $statements;
}

$fromMysql = in_array('--from-mysql', $argv, true) || (!empty(DB_SERVER) && !empty(DB_USERNAME) && !empty(DB_NAME));

$statements = splitSqlStatements(file_get_contents($sqlFile));
$schemaOnly = $fromMysql;

foreach ($statements as $stmt) {
    if ($schemaOnly && preg_match('/^\s*INSERT\b/i', $stmt)) {
        continue;
    }
    $res = $client->query($stmt);
    if (!$res['success']) {
        fwrite(STDERR, "D1 SQL error ({$res['errno']}): {$res['error']}\nStatement:\n{$stmt}\n");
        exit(1);
    }
}

if ($fromMysql) {
    echo "Migrating live data from MySQL (" . DB_SERVER . "/" . DB_NAME . ") to Cloudflare D1...\n";
    if (!class_exists('mysqli')) {
        fwrite(STDERR, "PHP mysqli extension is required for --from-mysql.\n");
        exit(1);
    }
    mysqli_report(MYSQLI_REPORT_OFF);
    $mysql = mysqli_init();
    $flags = 0;
    $sslMode = defined('DB_SSL') ? strtolower((string)DB_SSL) : '';
    $sslCa = defined('DB_SSL_CA') ? (string)DB_SSL_CA : '';
    if (in_array($sslMode, array('1', 'true', 'yes', 'on', 'require', 'required', 'verify_ca', 'verify_identity'), true) || !empty($sslCa)) {
        $caPath = null;
        if (!empty($sslCa)) {
            if (strpos($sslCa, '-----BEGIN') !== false) {
                $caPath = sys_get_temp_dir() . '/odjms_migrate_ca_' . md5($sslCa) . '.pem';
                file_put_contents($caPath, $sslCa);
            } elseif (is_file($sslCa)) {
                $caPath = $sslCa;
            }
        }
        $verifyCert = in_array($sslMode, array('verify_ca', 'verify_identity'), true);
        if (defined('MYSQLI_OPT_SSL_VERIFY_SERVER_CERT')) {
            $mysql->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, $verifyCert);
        }
        $mysql->ssl_set(null, null, $caPath, null, null);
        $flags = MYSQLI_CLIENT_SSL;
        if (!$verifyCert && defined('MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT')) {
            $flags |= MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
        }
    }
    $port = !empty(DB_PORT) ? (int)DB_PORT : 3306;
    if (!@$mysql->real_connect(DB_SERVER, DB_USERNAME, DB_PASSWORD, DB_NAME, $port, null, $flags) || $mysql->connect_errno) {
        fwrite(STDERR, "MySQL connection failed ({$mysql->connect_errno}): {$mysql->connect_error}\n");
        exit(1);
    }
    $mysql->set_charset('utf8mb4');

    $tables = array('event_list', 'package_list', 'booking_list', 'message_list', 'system_info', 'users');
    $client->query('PRAGMA foreign_keys = OFF');
    foreach ($tables as $tbl) {
        $client->query("DELETE FROM `{$tbl}`");
        $q = $mysql->query("SELECT * FROM `{$tbl}`");
        if (!$q) {
            fwrite(STDERR, "Failed reading MySQL table {$tbl}: {$mysql->error}\n");
            exit(1);
        }
        $count = 0;
        while ($row = $q->fetch_assoc()) {
            $cols = array_keys($row);
            $colSql = implode(', ', array_map(function ($c) { return "`{$c}`"; }, $cols));
            $placeholders = implode(', ', array_fill(0, count($cols), '?'));
            $params = array_values($row);
            $ins = $client->query("INSERT INTO `{$tbl}` ({$colSql}) VALUES ({$placeholders})", $params);
            if (!$ins['success']) {
                fwrite(STDERR, "Failed inserting into D1 {$tbl}: {$ins['error']}\n");
                exit(1);
            }
            $count++;
        }
        echo "  - {$tbl}: migrated {$count} rows\n";
    }
    $client->query('PRAGMA foreign_keys = ON');
    $mysql->close();
}

echo "Verifying Cloudflare D1 tables:\n";
foreach (array('event_list', 'package_list', 'booking_list', 'message_list', 'system_info', 'users') as $tbl) {
    $res = $client->query("SELECT COUNT(*) AS cnt FROM `{$tbl}`");
    $cnt = ($res['success'] && isset($res['results'][0]['cnt'])) ? $res['results'][0]['cnt'] : '?';
    echo "  - {$tbl}: {$cnt} rows\n";
}
echo "Done.\n";
