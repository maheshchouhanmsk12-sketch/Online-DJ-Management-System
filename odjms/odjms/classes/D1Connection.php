<?php
if (!defined('MYSQLI_ASSOC')) {
    define('MYSQLI_ASSOC', 1);
}
if (!defined('MYSQLI_NUM')) {
    define('MYSQLI_NUM', 2);
}
if (!defined('MYSQLI_BOTH')) {
    define('MYSQLI_BOTH', 3);
}

/**
 * Mysqli-compatible result wrapper for Cloudflare D1 query responses.
 */
class D1Result
{
    public $num_rows = 0;
    private $rows = array();
    private $pos = 0;

    public function __construct(array $rows = array())
    {
        $this->rows = array_values($rows);
        $this->num_rows = count($this->rows);
    }

    public function fetch_assoc()
    {
        if ($this->pos >= $this->num_rows) {
            return null;
        }
        return $this->rows[$this->pos++];
    }

    public function fetch_array($mode = MYSQLI_BOTH)
    {
        $row = $this->fetch_assoc();
        if ($row === null) {
            return null;
        }
        if ($mode === MYSQLI_ASSOC) {
            return $row;
        }
        $num = array_values($row);
        if ($mode === MYSQLI_NUM) {
            return $num;
        }
        return $num + $row;
    }

    public function fetch_all($mode = MYSQLI_NUM)
    {
        if ($mode === MYSQLI_ASSOC) {
            return $this->rows;
        }
        $out = array();
        foreach ($this->rows as $row) {
            $num = array_values($row);
            $out[] = ($mode === MYSQLI_NUM) ? $num : ($num + $row);
        }
        return $out;
    }

    public function data_seek($offset)
    {
        $offset = (int)$offset;
        if ($offset < 0 || $offset >= $this->num_rows) {
            return false;
        }
        $this->pos = $offset;
        return true;
    }

    public function free()
    {
        $this->rows = array();
        $this->num_rows = 0;
        $this->pos = 0;
    }

    public function close()
    {
        $this->free();
    }
}

/**
 * Mysqli-compatible prepared statement wrapper for Cloudflare D1.
 */
class D1Statement
{
    private $adapter;
    private $sql;
    private $types = '';
    private $params = array();
    private $result = false;
    public $errno = 0;
    public $error = '';

    public function __construct(D1MysqliAdapter $adapter, $sql)
    {
        $this->adapter = $adapter;
        $this->sql = (string)$sql;
    }

    public function bind_param($types, &...$vars)
    {
        $this->types = (string)$types;
        $this->params = array();
        foreach ($vars as &$var) {
            $this->params[] = &$var;
        }
        return true;
    }

    public function execute()
    {
        $bound = array();
        $typeLen = strlen($this->types);
        foreach ($this->params as $idx => $val) {
            if ($val === null) {
                $bound[] = null;
                continue;
            }
            $t = $idx < $typeLen ? $this->types[$idx] : 's';
            if ($t === 'i') {
                $bound[] = (int)$val;
            } elseif ($t === 'd') {
                $bound[] = (float)$val;
            } else {
                $bound[] = (string)$val;
            }
        }

        $res = $this->adapter->executeStatement($this->sql, $bound);
        if ($res === false) {
            $this->errno = $this->adapter->errno;
            $this->error = $this->adapter->error;
            $this->result = false;
            return false;
        }
        $this->errno = 0;
        $this->error = '';
        $this->result = ($res instanceof D1Result) ? $res : new D1Result(array());
        return true;
    }

    public function get_result()
    {
        return $this->result;
    }

    public function close()
    {
        return true;
    }
}

/**
 * HTTP client for the Cloudflare D1 REST API.
 */
class CloudflareD1Client
{
    private $accountId;
    private $databaseId;
    private $apiToken;
    private $timeout;
    private static $curlHandles = array();

    public function __construct($accountId, $databaseId, $apiToken, $timeout = 15)
    {
        $this->accountId = trim((string)$accountId);
        $this->databaseId = trim((string)$databaseId);
        $this->apiToken = trim((string)$apiToken);
        $this->timeout = (int)$timeout;
    }

    public function query($sql, array $params = array())
    {
        $url = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/d1/database/%s/query',
            rawurlencode($this->accountId),
            rawurlencode($this->databaseId)
        );

        $payload = array('sql' => (string)$sql);
        if (!empty($params)) {
            $payload['params'] = array_values($params);
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return array(
                'success' => false,
                'error' => 'Failed to encode D1 query payload as JSON.',
                'errno' => 1,
            );
        }

        $response = $this->postJson($url, $body);
        if (!$response['ok']) {
            return array(
                'success' => false,
                'error' => $response['error'],
                'errno' => $response['errno'],
            );
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            return array(
                'success' => false,
                'error' => 'Invalid JSON response from Cloudflare D1 API (HTTP ' . $response['status'] . ').',
                'errno' => $response['status'] ?: 1,
            );
        }

        if (empty($decoded['success'])) {
            $errMsg = 'Cloudflare D1 API error';
            $errCode = 1;
            if (!empty($decoded['errors']) && is_array($decoded['errors'])) {
                $parts = array();
                foreach ($decoded['errors'] as $err) {
                    if (!empty($err['message'])) {
                        $parts[] = $err['message'];
                    }
                    if ($errCode === 1 && !empty($err['code'])) {
                        $errCode = (int)$err['code'];
                    }
                }
                if (!empty($parts)) {
                    $errMsg = implode('; ', $parts);
                }
            }
            return array(
                'success' => false,
                'error' => $errMsg,
                'errno' => $errCode,
            );
        }

        $first = isset($decoded['result'][0]) && is_array($decoded['result'][0]) ? $decoded['result'][0] : array();
        if (isset($first['success']) && !$first['success']) {
            return array(
                'success' => false,
                'error' => isset($first['error']) ? (string)$first['error'] : 'D1 statement execution failed.',
                'errno' => 1,
            );
        }

        return array(
            'success' => true,
            'results' => isset($first['results']) && is_array($first['results']) ? $first['results'] : array(),
            'meta' => isset($first['meta']) && is_array($first['meta']) ? $first['meta'] : array(),
        );
    }

    private function postJson($url, $body)
    {
        $headers = array(
            'Authorization: Bearer ' . $this->apiToken,
            'Content-Type: application/json',
        );

        if (function_exists('curl_init')) {
            $key = $this->accountId . '|' . $this->databaseId;
            if (!isset(self::$curlHandles[$key])) {
                self::$curlHandles[$key] = curl_init();
            }
            $ch = self::$curlHandles[$key];
            curl_setopt_array($ch, array(
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
            ));

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($raw === false) {
                $err = curl_error($ch);
                $errno = curl_errno($ch);
                return array('ok' => false, 'status' => $status, 'body' => '', 'error' => $err ?: 'cURL request failed', 'errno' => $errno ?: 1);
            }
            return array('ok' => true, 'status' => $status, 'body' => $raw, 'error' => '', 'errno' => 0);
        }

        $context = stream_context_create(array(
            'http' => array(
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ),
        ));

        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header) && is_array($http_response_header)) {
            foreach ($http_response_header as $hdr) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $hdr, $m)) {
                    $status = (int)$m[1];
                }
            }
        }
        if ($raw === false) {
            $lastErr = error_get_last();
            return array(
                'ok' => false,
                'status' => $status,
                'body' => '',
                'error' => isset($lastErr['message']) ? $lastErr['message'] : 'HTTP request to Cloudflare D1 failed',
                'errno' => 1,
            );
        }
        return array('ok' => true, 'status' => $status, 'body' => $raw, 'error' => '', 'errno' => 0);
    }
}

/**
 * Mysqli-compatible connection adapter backed by Cloudflare D1.
 */
class D1MysqliAdapter
{
    public $connect_errno = 0;
    public $connect_error = '';
    public $errno = 0;
    public $error = '';
    public $insert_id = 0;
    public $affected_rows = 0;

    private $client;

    public function __construct($accountId, $databaseId, $apiToken)
    {
        $this->client = new CloudflareD1Client($accountId, $databaseId, $apiToken);
    }

    public function set_charset($charset)
    {
        return true;
    }

    public function real_escape_string($str)
    {
        return str_replace(array("\0", "'"), array('', "''"), (string)$str);
    }

    public function prepare($sql)
    {
        return new D1Statement($this, $sql);
    }

    public function query($sql)
    {
        return $this->executeStatement($sql, array());
    }

    public function executeStatement($sql, array $params = array())
    {
        $this->errno = 0;
        $this->error = '';
        $this->insert_id = 0;
        $this->affected_rows = 0;

        $translatedSql = self::translateSql($sql);
        $res = $this->client->query($translatedSql, $params);
        if (!$res['success']) {
            $this->errno = (int)$res['errno'];
            $this->error = (string)$res['error'];
            error_log('Cloudflare D1 query failed (' . $this->errno . '): ' . $this->error . ' | SQL: ' . $translatedSql);
            return false;
        }

        $meta = $res['meta'];
        $this->insert_id = isset($meta['last_row_id']) ? (int)$meta['last_row_id'] : 0;
        $this->affected_rows = isset($meta['changes']) ? (int)$meta['changes'] : 0;

        if (self::isRowReturningQuery($translatedSql)) {
            return new D1Result($res['results']);
        }

        return true;
    }

    public function close()
    {
        return true;
    }

    private static function isRowReturningQuery($sql)
    {
        $trimmed = ltrim((string)$sql);
        if (preg_match('/^(SELECT|PRAGMA|WITH|EXPLAIN)\b/i', $trimmed)) {
            return true;
        }
        return (bool)preg_match('/\bRETURNING\b/i', $trimmed);
    }

    /**
     * Translate common MySQL SQL constructs used in ODJMS into SQLite/D1 SQL.
     */
    public static function translateSql($sql)
    {
        $sql = trim((string)$sql);
        if ($sql === '') {
            return $sql;
        }

        // 1. Convert `INSERT INTO table SET col1 = val1, col2 = val2` to `INSERT INTO table (col1, col2) VALUES (val1, val2)`
        if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+(`[^`]+`|[a-zA-Z0-9_]+)\s+SET\s+(.+)$/is', $sql, $matches)) {
            $table = $matches[1];
            $assignments = self::splitTopLevelCommaList($matches[2]);
            $cols = array();
            $vals = array();
            foreach ($assignments as $assign) {
                $eqPos = self::findTopLevelEquals($assign);
                if ($eqPos !== false) {
                    $cols[] = trim(substr($assign, 0, $eqPos));
                    $vals[] = trim(substr($assign, $eqPos + 1));
                }
            }
            if (!empty($cols) && count($cols) === count($vals)) {
                $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ')';
            }
        }

        // 2. Replace unix_timestamp(...) outside string literals
        $sql = self::replaceFunctionCalls($sql, 'unix_timestamp', function ($args) {
            if (empty($args) || strtoupper(trim($args[0])) === 'CURRENT_TIMESTAMP') {
                return "CAST(strftime('%s', 'now') AS INTEGER)";
            }
            return "CAST(strftime('%s', " . $args[0] . ") AS INTEGER)";
        });

        // 3. Replace CONCAT(a, b, ...) outside string literals
        $sql = self::replaceFunctionCalls($sql, 'concat', function ($args) {
            if (empty($args)) {
                return "''";
            }
            $parts = array();
            foreach ($args as $arg) {
                $parts[] = "COALESCE(" . $arg . ", '')";
            }
            return '(' . implode(' || ', $parts) . ')';
        });

        // 4. Replace ORDER BY rand() outside string literals
        $sql = self::replaceFunctionCalls($sql, 'rand', function ($args) {
            return 'RANDOM()';
        });

        return $sql;
    }

    private static function splitTopLevelCommaList($str)
    {
        $items = array();
        $len = strlen($str);
        $start = 0;
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $str[$i];
            $next = ($i + 1 < $len) ? $str[$i + 1] : '';

            if ($inSingle) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === "'" && $next === "'") {
                    $i++;
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '"' && $next === '"') {
                    $i++;
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '`') {
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
            } elseif ($ch === '"') {
                $inDouble = true;
            } elseif ($ch === '`') {
                $inBacktick = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')' && $depth > 0) {
                $depth--;
            } elseif ($ch === ',' && $depth === 0) {
                $items[] = trim(substr($str, $start, $i - $start));
                $start = $i + 1;
            }
        }
        $tail = trim(substr($str, $start));
        if ($tail !== '') {
            $items[] = $tail;
        }
        return $items;
    }

    private static function findTopLevelEquals($str)
    {
        $len = strlen($str);
        $inBacktick = false;
        for ($i = 0; $i < $len; $i++) {
            $ch = $str[$i];
            if ($inBacktick) {
                if ($ch === '`') {
                    $inBacktick = false;
                }
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
            } elseif ($ch === '=') {
                return $i;
            }
        }
        return false;
    }

    private static function replaceFunctionCalls($sql, $funcName, callable $replacer)
    {
        $len = strlen($sql);
        $funcLen = strlen($funcName);
        $out = '';
        $i = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $out .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'" && $next === "'") {
                    $out .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    $inSingle = false;
                }
                $i++;
                continue;
            }
            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $next !== '') {
                    $out .= $next;
                    $i += 2;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = false;
                }
                $i++;
                continue;
            }
            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    $inBacktick = false;
                }
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $out .= $ch;
                $i++;
                continue;
            }

            $prevChar = ($i > 0) ? $sql[$i - 1] : '';
            $isBoundary = ($prevChar === '' || !ctype_alnum($prevChar) && $prevChar !== '_');
            if ($isBoundary && strncasecmp(substr($sql, $i, $funcLen), $funcName, $funcLen) === 0) {
                $j = $i + $funcLen;
                while ($j < $len && ctype_space($sql[$j])) {
                    $j++;
                }
                if ($j < $len && $sql[$j] === '(') {
                    $closeIdx = self::findMatchingParen($sql, $j);
                    if ($closeIdx !== false) {
                        $inner = substr($sql, $j + 1, $closeIdx - $j - 1);
                        $rawArgs = ($inner === '' || trim($inner) === '') ? array() : self::splitTopLevelCommaList($inner);
                        $translatedArgs = array();
                        foreach ($rawArgs as $arg) {
                            $translatedArgs[] = self::replaceFunctionCalls($arg, $funcName, $replacer);
                        }
                        $out .= $replacer($translatedArgs);
                        $i = $closeIdx + 1;
                        continue;
                    }
                }
            }

            $out .= $ch;
            $i++;
        }

        return $out;
    }

    private static function findMatchingParen($str, $openPos)
    {
        $len = strlen($str);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = $openPos; $i < $len; $i++) {
            $ch = $str[$i];
            $next = ($i + 1 < $len) ? $str[$i + 1] : '';

            if ($inSingle) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === "'" && $next === "'") {
                    $i++;
                } elseif ($ch === "'") {
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $next !== '') {
                    $i++;
                } elseif ($ch === '"') {
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '`') {
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
            } elseif ($ch === '"') {
                $inDouble = true;
            } elseif ($ch === '`') {
                $inBacktick = true;
            } elseif ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return false;
    }
}
?>
