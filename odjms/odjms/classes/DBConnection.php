<?php
if (!defined('DB_SERVER')) {
    require_once(__DIR__ . "/../initialize.php");
}
require_once(__DIR__ . "/D1Connection.php");

class DBConnection
{
    private $host = DB_SERVER;
    private $port = DB_PORT;
    private $username = DB_USERNAME;
    private $password = DB_PASSWORD;
    private $database = DB_NAME;

    public $conn;

    public function __construct()
    {
        if (!isset($this->conn)) {
            $cfToken = defined('CF_API_TOKEN') ? CF_API_TOKEN : '';
            $cfAccount = defined('CF_ACCOUNT_ID') ? CF_ACCOUNT_ID : '';
            $cfDbId = defined('CF_D1_DATABASE_ID') ? CF_D1_DATABASE_ID : '';

            if (!empty($cfToken) && !empty($cfAccount) && !empty($cfDbId)) {
                $this->conn = new D1MysqliAdapter($cfAccount, $cfDbId, $cfToken);
                return;
            }

            if (empty($this->host) || empty($this->username) || empty($this->database)) {
                echo 'Database configuration is missing. Please set CF_API_TOKEN, CF_ACCOUNT_ID, and CF_D1_DATABASE_ID environment variables.';
                exit;
            }

            if (function_exists('mysqli_report')) {
                mysqli_report(MYSQLI_REPORT_OFF);
            }

            $this->conn = mysqli_init();
            if (!$this->conn) {
                echo 'Cannot initialize database connection';
                exit;
            }

            $this->conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);

            $flags = 0;
            $sslMode = defined('DB_SSL') ? strtolower((string)DB_SSL) : '';
            $sslCa = defined('DB_SSL_CA') ? (string)DB_SSL_CA : '';

            if (in_array($sslMode, array('1', 'true', 'yes', 'on', 'require', 'required', 'verify_ca', 'verify_identity'), true) || !empty($sslCa)) {
                $caPath = null;
                if (!empty($sslCa)) {
                    if (strpos($sslCa, '-----BEGIN') !== false) {
                        $caTempFile = sys_get_temp_dir() . '/odjms_db_ca_' . md5($sslCa) . '.pem';
                        if (!is_file($caTempFile)) {
                            @file_put_contents($caTempFile, $sslCa);
                        }
                        $caPath = $caTempFile;
                    } elseif (is_file($sslCa)) {
                        $caPath = $sslCa;
                    }
                }
                if ($caPath === null && is_file('/etc/ssl/certs/ca-certificates.crt')) {
                    $caPath = '/etc/ssl/certs/ca-certificates.crt';
                }

                $verifyCert = in_array($sslMode, array('verify_ca', 'verify_identity'), true) || (!empty($sslCa) && $sslMode !== 'no_verify');
                if (defined('MYSQLI_OPT_SSL_VERIFY_SERVER_CERT')) {
                    $this->conn->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, $verifyCert);
                }
                $this->conn->ssl_set(null, null, $caPath, null, null);
                $flags = MYSQLI_CLIENT_SSL;
                if (!$verifyCert && defined('MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT')) {
                    $flags |= MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
                }
            }

            $port = !empty($this->port) ? (int)$this->port : 3306;
            $connected = @$this->conn->real_connect($this->host, $this->username, $this->password, $this->database, $port, null, $flags);

            if (!$connected || $this->conn->connect_errno) {
                error_log('Database connection failed (' . $this->conn->connect_errno . '): ' . $this->conn->connect_error);
                echo 'Cannot connect to database server';
                $this->conn = null;
                exit;
            }

            $this->conn->set_charset('utf8mb4');
        }
    }

    public function __destruct()
    {
        if (class_exists('mysqli', false) && $this->conn instanceof mysqli && !$this->conn->connect_errno) {
            @$this->conn->close();
        }
    }
}
?>
