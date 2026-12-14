<?php
// Load optional local .env file without overriding platform environment variables
if (!function_exists('odjms_load_env_file')) {
    function odjms_load_env_file($envPath) {
        if (!is_file($envPath)) {
            return;
        }
        $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '#') === 0 || strpos($line, '=') === false) {
                continue;
            }
            list($key, $val) = explode('=', $line, 2);
            $key = trim($key);
            $val = trim($val);
            if ($key === '') {
                continue;
            }
            if ((substr($val, 0, 1) === '"' && substr($val, -1) === '"') ||
                (substr($val, 0, 1) === "'" && substr($val, -1) === "'")) {
                $val = substr($val, 1, -1);
            }
            if (getenv($key) === false && !isset($_ENV[$key]) && !isset($_SERVER[$key])) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
                $_SERVER[$key] = $val;
            }
        }
    }
}

if (!function_exists('odjms_env')) {
    function odjms_env($keys, $default = '') {
        foreach ((array)$keys as $key) {
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return $val;
            }
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                return $_ENV[$key];
            }
            if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
                return $_SERVER[$key];
            }
        }
        return $default;
    }
}

odjms_load_env_file(__DIR__ . '/.env');
odjms_load_env_file(dirname(__DIR__, 2) . '/.env');

if (!defined('base_app')) {
    define('base_app', str_replace('\\', '/', __DIR__) . '/');
}

if (!defined('base_url')) {
    $appUrl = odjms_env(array('APP_URL', 'BASE_URL', 'RENDER_EXTERNAL_URL'), '');
    if ($appUrl !== '') {
        $detectedBaseUrl = rtrim($appUrl, '/') . '/';
    } else {
        $isHttps = (
            (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') ||
            (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]) === 'https') ||
            (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && strtolower($_SERVER['HTTP_X_FORWARDED_SSL']) === 'on') ||
            (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        );
        $scheme = $isHttps ? 'https' : 'http';
        $rawHost = !empty($_SERVER['HTTP_X_FORWARDED_HOST'])
            ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_HOST'])[0])
            : (!empty($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost');

        $subPath = '';
        if (!empty($_SERVER['DOCUMENT_ROOT'])) {
            $docRoot = str_replace('\\', '/', rtrim((string)realpath($_SERVER['DOCUMENT_ROOT']), '/\\'));
            $appRoot = str_replace('\\', '/', rtrim((string)realpath(__DIR__), '/\\'));
            if ($docRoot !== '' && $appRoot !== '' && strpos($appRoot, $docRoot) === 0) {
                $subPath = trim(substr($appRoot, strlen($docRoot)), '/');
            }
        }
        $detectedBaseUrl = $scheme . '://' . $rawHost . ($subPath !== '' ? '/' . $subPath . '/' : '/');
    }
    define('base_url', $detectedBaseUrl);
}

if (!defined('dev_data')) {
    define('dev_data', array());
}

// Parse optional DATABASE_URL / MYSQL_URL (e.g. mysql://user:pass@host:port/dbname?ssl-mode=REQUIRED)
$dbUrl = odjms_env(array('MYSQL_URL', 'MYSQL_PUBLIC_URL', 'DATABASE_URL'), '');
$parsedDb = array();
if ($dbUrl !== '') {
    $parts = parse_url($dbUrl);
    if (is_array($parts)) {
        $parsedDb['host'] = isset($parts['host']) ? $parts['host'] : '';
        $parsedDb['port'] = isset($parts['port']) ? (string)$parts['port'] : '';
        $parsedDb['user'] = isset($parts['user']) ? urldecode($parts['user']) : '';
        $parsedDb['pass'] = isset($parts['pass']) ? urldecode($parts['pass']) : '';
        $parsedDb['name'] = isset($parts['path']) ? ltrim($parts['path'], '/') : '';
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $queryParams);
            if (!empty($queryParams['ssl-mode'])) {
                $parsedDb['ssl'] = $queryParams['ssl-mode'];
            } elseif (!empty($queryParams['sslmode'])) {
                $parsedDb['ssl'] = $queryParams['sslmode'];
            }
        }
    }
}

if (!defined('DB_SERVER')) {
    define('DB_SERVER', odjms_env(array('DB_HOST', 'DB_SERVER', 'MYSQL_HOST', 'MYSQLHOST'), isset($parsedDb['host']) ? $parsedDb['host'] : ''));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', (int)odjms_env(array('DB_PORT', 'MYSQL_PORT', 'MYSQLPORT'), !empty($parsedDb['port']) ? $parsedDb['port'] : '3306'));
}
if (!defined('DB_USERNAME')) {
    define('DB_USERNAME', odjms_env(array('DB_USERNAME', 'DB_USER', 'MYSQL_USER', 'MYSQLUSER'), isset($parsedDb['user']) ? $parsedDb['user'] : ''));
}
if (!defined('DB_PASSWORD')) {
    $envPass = getenv('DB_PASSWORD');
    if ($envPass === false) {
        $envPass = getenv('DB_PASS');
    }
    if ($envPass === false) {
        $envPass = getenv('MYSQL_PASSWORD');
    }
    if ($envPass === false) {
        $envPass = getenv('MYSQLPASSWORD');
    }
    if ($envPass === false && isset($_ENV['DB_PASSWORD'])) {
        $envPass = $_ENV['DB_PASSWORD'];
    }
    if ($envPass === false) {
        $envPass = isset($parsedDb['pass']) ? $parsedDb['pass'] : '';
    }
    define('DB_PASSWORD', $envPass);
}
if (!defined('DB_NAME')) {
    define('DB_NAME', odjms_env(array('DB_NAME', 'DB_DATABASE', 'MYSQL_DATABASE', 'MYSQLDATABASE'), isset($parsedDb['name']) ? $parsedDb['name'] : ''));
}
if (!defined('DB_SSL')) {
    define('DB_SSL', odjms_env(array('DB_SSL', 'DB_SSL_MODE', 'MYSQL_SSL'), isset($parsedDb['ssl']) ? $parsedDb['ssl'] : ''));
}
if (!defined('DB_SSL_CA')) {
    define('DB_SSL_CA', odjms_env(array('DB_SSL_CA', 'DB_SSL_CA_CERT', 'MYSQL_SSL_CA'), ''));
}
if (!defined('CF_API_TOKEN')) {
    define('CF_API_TOKEN', odjms_env(array('CF_API_TOKEN', 'CLOUDFLARE_API_TOKEN'), ''));
}
if (!defined('CF_ACCOUNT_ID')) {
    define('CF_ACCOUNT_ID', odjms_env(array('CF_ACCOUNT_ID', 'CLOUDFLARE_ACCOUNT_ID'), ''));
}
if (!defined('CF_D1_DATABASE_ID')) {
    define('CF_D1_DATABASE_ID', odjms_env(array('CF_D1_DATABASE_ID', 'CLOUDFLARE_D1_DATABASE_ID', 'D1_DATABASE_ID'), ''));
}
?>
