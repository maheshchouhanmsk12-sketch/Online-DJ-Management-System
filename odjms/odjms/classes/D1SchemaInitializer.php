<?php
class D1SchemaInitializer
{
    /**
     * Split a SQLite/D1 SQL script into individual statements while preserving triggers and string literals.
     */
    public static function splitSqlStatements($sql)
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

    /**
     * Initialize an empty D1 database using odjms_db_d1.sql.
     */
    public static function initialize(D1MysqliAdapter $conn)
    {
        $sqlFile = __DIR__ . '/../database/odjms_db_d1.sql';
        if (!is_file($sqlFile)) {
            return false;
        }
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            return false;
        }
        foreach (self::splitSqlStatements($sql) as $stmt) {
            if ($conn->query($stmt) === false) {
                return false;
            }
        }
        return true;
    }
}
?>
