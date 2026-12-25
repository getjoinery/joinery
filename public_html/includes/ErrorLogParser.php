<?php
require_once(__DIR__ . '/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/Globalvars.php'));

/**
 * Reads the site's web server error log and picks out what PHP said in it.
 *
 * PHP-FPM hands its messages to Apache, which writes them as
 *   [time] [proxy_fcgi:error] [pid N:tid N] [remote IP:port] AH01071: Got error 'PHP message: PHP Warning:  ... in FILE on line N; PHP message: ...'
 * with several messages to a line. PHP inside Apache writes
 *   [time] [php:warn] [pid N] [client IP:port] PHP Warning:  ... in FILE on line N
 * and PHP's own log file [time] PHP Warning:  ... in FILE on line N. All three are read.
 * An uncaught exception our own handler caught (FileErrorLogger) is a JSON object
 * where PHP's words would stand.
 *
 * @version 2.1 - the apache_error_log setting names an error log and no other file (isErrorLog())
 * @version 2.0 - PHP-FPM's lines and our handler's entries in them, every level in the recent list, logPath(), problem()
 */
class ErrorLogParser {
    /** How much of the log's end is read. Both lists come from the same read. */
    const TAIL_BYTES = 8388608;

    /** What PHP calls its own messages. A cut one is still known by it. */
    const TYPES = 'PHP (?:(?:Recoverable fatal|Catchable fatal|Fatal|Parse|Core|Compile) error|(?:Core |Compile |User )?Warning|Notice|Deprecated|Strict Standards)';

    private $logFile;
    private $named_by_setting = false;
    private $tailBytes;
    private static $readFrom = null;
    private $cacheDuration = 60; // Cache parsed results for 60 seconds
    private static $cache = null;
    private static $cacheTime = 0;
    private $lastParsingStats = [];
    
    public function __construct($logFile = null, $tailBytes = self::TAIL_BYTES) {
        if ($logFile) {
            $this->logFile = $logFile;
        } else {
            $this->logFile = self::logPath();
            $this->named_by_setting = trim((string)Globalvars::get_instance()->get_setting('apache_error_log')) !== '';
        }
        $this->tailBytes = $tailBytes;
    }
    
    /** The site's error log: the apache_error_log setting, else logs/error.log in the site folder. */
    public static function logPath(): string {
        $path = trim((string)Globalvars::get_instance()->get_setting('apache_error_log'));
        return $path !== '' ? $path : PathHelper::getSiteRoot() . '/logs/error.log';
    }

    /**
     * Whether a path given in the settings is one the error pages may show: a
     * file named as an error log, really in the site's logs folder or under
     * /var/log. The pages print what the file holds, so any other would be read
     * out to whoever can change the setting: the site's config, or an access
     * log with the one-time codes of the addresses in it.
     */
    public static function isErrorLog(string $path): bool {
        $real = realpath($path);
        if ($real === false) { // not there: judged by the folder it would be in
            $real = (realpath(dirname($path)) ?: dirname($path)) . '/' . basename($path);
        }
        if (stripos(basename($real), 'error') === false) {
            return false;
        }
        foreach (array(PathHelper::getSiteRoot() . '/logs', '/var/log') as $folder) {
            $folder = realpath($folder) ?: $folder;
            if (strpos($real, $folder . '/') === 0) {
                return true;
            }
        }
        return false;
    }

    /** Why the log cannot be read, for the person looking; null when it can. */
    public function problem(): ?string {
        if ($this->named_by_setting && !self::isErrorLog($this->logFile)) {
            return 'The error log setting has to name an error log in the site\'s logs folder or under /var/log.';
        }
        if (!file_exists($this->logFile)) {
            return 'There is no error log at ' . $this->logFile . '.';
        }
        return is_readable($this->logFile) ? null : 'The error log at ' . $this->logFile . ' cannot be read by the website.';
    }

    /**
     * Get recent errors from log file, newest first
     * @param int $limit Maximum number of errors to return
     * @return array
     */
    public function getRecentErrors($limit = 100) {
        $allErrors = $this->parseLogFile();
        usort($allErrors, function($a, $b) {
            return $b['unix_time'] - $a['unix_time'];
        });

        return array_slice($allErrors, 0, $limit);
    }
    
    /**
     * Get grouped errors with counts
     * @return array
     */
    public function getGroupedErrors() {
        $allErrors = $this->parseLogFile();
        $grouped = [];
        
        // Store stats for debugging
        $this->lastParsingStats = [
            'errors_parsed' => count($allErrors),
            'groups_created' => 0
        ];
        
        foreach ($allErrors as $error) {
            $hash = $error['hash'] ?? $this->generateHash($error);
            
            if (!isset($grouped[$hash])) {
                $grouped[$hash] = [
                    'type' => $error['type'],
                    'level' => $error['level'],
                    'message' => $error['message'],
                    'file' => $error['file'],
                    'line' => $error['line'],
                    'count' => 0,
                    'first_seen' => $error['timestamp'],
                    'last_seen' => $error['timestamp'],
                    'first_unix' => $error['unix_time'],
                    'last_unix' => $error['unix_time'],
                    'user_ids' => [],
                    'request_uris' => [],
                    'sample_trace' => $error['trace'] ?? null
                ];
            }
            
            $grouped[$hash]['count']++;
            $grouped[$hash]['last_seen'] = $error['timestamp'];
            $grouped[$hash]['last_unix'] = $error['unix_time'];
            
            if ($error['user_id'] && !in_array($error['user_id'], $grouped[$hash]['user_ids'])) {
                $grouped[$hash]['user_ids'][] = $error['user_id'];
            }
            
            if ($error['request_uri'] && !in_array($error['request_uri'], $grouped[$hash]['request_uris'])) {
                $grouped[$hash]['request_uris'][] = $error['request_uri'];
            }
        }
        
        $this->lastParsingStats['groups_created'] = count($grouped);
        return $grouped;
    }
    
    /**
     * Get parsing statistics from last operation
     * @return array
     */
    public function getLastParsingStats() {
        return $this->lastParsingStats;
    }
    
    /**
     * Parse the log file
     * @return array
     */
    private function parseLogFile() {
        if (self::$cache !== null && (time() - self::$cacheTime) < $this->cacheDuration) {
            return self::$cache;
        }
        if ($this->problem() !== null) {
            return [];
        }

        $errors = [];
        self::$readFrom = null;
        foreach ($this->readTail() as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (self::$readFrom === null && preg_match('/^\[([^\]]+)\]/', $line, $m)) {
                self::$readFrom = self::timeOf($m[1]);
            }
            foreach ($this->parseLine($line) as $error) {
                $errors[] = $error;
            }
        }

        self::$cache = $errors;
        self::$cacheTime = time();
        return $errors;
    }

    /**
     * What PHP said in one log line: none, one, or several messages.
     * @param string $line
     * @return array
     */
    private function parseLine($line) {
        if (!preg_match('/^(?:\[([^\]]+)\]\s+)?(.*)$/s', $line, $m)) {
            return [];
        }
        $timestamp = $m[1];
        if (preg_match('/AH01071: Got error \'(.*)$/s', $m[2], $fpm)) {
            // Apache writes a control character, a backslash and a byte above ASCII as a C escape.
            $said = preg_split('/(?:^|; )PHP message: /', stripcslashes(preg_replace('/\'(?:, referer: .*)?$/s', '', $fpm[1])));
        } else {
            $said = [preg_replace('/^(?:\[[^\]]*\]\s+)*/', '', $m[2])];
        }

        $errors = [];
        foreach ($said as $text) {
            if (strncmp($text, '{"timestamp":', 13) === 0) {
                $errors[] = $this->parseEntry($text);
                continue;
            }
            if (!preg_match('/^(' . self::TYPES . '):\s+(.*)$/s', $text, $php)) {
                continue;
            }
            $message = $php[2];
            $file = '';
            $line_num = 0;
            // An uncaught exception names FILE:LINE and then its trace; the rest end in
            // 'on line N'. One the server cut short names neither, and stays as it is.
            if (preg_match('/^(.*?) in (\/[^\s:]+?)(?: on line (\d+)|:(\d+)(?=\n|$))/s', $message, $at)) {
                $message = $at[1];
                $file = $at[2];
                $line_num = intval($at[3] !== '' ? $at[3] : $at[4]);
            }
            $error = [
                'timestamp' => $timestamp,
                'unix_time' => self::timeOf($timestamp),
                'level' => self::levelOf($php[1]),
                'type' => $php[1],
                'message' => trim($message),
                'file' => $file,
                'line' => $line_num,
                'user_id' => null,
                'request_uri' => $this->extractRequestUri($line),
                'request_method' => 'UNKNOWN',
                'ip_address' => $this->extractIpAddress($line),
                'user_agent' => '',
                'hash' => null
            ];
            $error['hash'] = $this->generateHash($error);
            $errors[] = $error;
        }
        return $errors;
    }

    /**
     * An entry our own handler wrote (FileErrorLogger): one JSON object, often
     * cut inside its trace. What comes before the trace is read field by field.
     */
    private function parseEntry($text) {
        $entry = json_decode($text, true);
        if (!is_array($entry)) {
            $entry = [];
            foreach (['timestamp', 'unix_time', 'level', 'type', 'message', 'file', 'line', 'user_id', 'request_uri', 'request_method', 'ip_address', 'user_agent'] as $field) {
                if (preg_match('/"' . $field . '":("(?:[^"\\\\]|\\\\.)*"|-?\d+(?=[,}]))/s', $text, $value)) {
                    $entry[$field] = json_decode($value[1], true);
                }
            }
        }
        $entry += ['timestamp' => '', 'level' => 'ERROR', 'type' => '', 'message' => '', 'file' => '', 'line' => 0, 'user_id' => null,
            'request_uri' => null, 'request_method' => 'UNKNOWN', 'ip_address' => 'unknown', 'user_agent' => ''];
        $entry['unix_time'] = (int)($entry['unix_time'] ?? strtotime((string)$entry['timestamp']));
        foreach (['type', 'message', 'file'] as $field) {
            $entry[$field] = (string)$entry[$field];
        }
        // Never the entry's own hash: it stands behind the browser's name, where a cut can take it.
        $entry['hash'] = $this->generateHash($entry);
        return $entry;
    }

    /** Apache writes "Wed Aug 20 11:30:39.792566 2025". */
    private static function timeOf($timestamp) {
        return strtotime(preg_replace('/\.\d+/', '', $timestamp));
    }

    /** The page's level for a PHP message type ('PHP Fatal error', 'PHP Warning', ...). */
    private static function levelOf($type) {
        switch ($type) {
            case 'PHP Notice':
            case 'PHP Deprecated':
            case 'PHP Strict Standards':
                return 'INFO';
        }
        if (str_ends_with($type, 'Warning')) {
            return 'WARNING';
        }
        return 'ERROR';
    }

    /**
     * Extract request URI from error line if present
     * @param string $line
     * @return string|null
     */
    private function extractRequestUri($line) {
        if (preg_match('/REQUEST_URI:\s*([^\s]+)/', $line, $matches)) {
            return $matches[1];
        }
        return null;
    }
    
    /**
     * Extract IP address from Apache error line
     * @param string $line
     * @return string
     */
    private function extractIpAddress($line) {
        if (preg_match('/\[(?:client|remote)\s+([^\]]+?)(?::\d+)?\]/', $line, $matches)) {
            return $matches[1];
        }
        return 'unknown';
    }
    
    /**
     * Generate hash for error grouping
     * @param array $error
     * @return string
     */
    private function generateHash($error) {
        // Normalize message by replacing numbers with N
        $message = preg_replace('/\d+/', 'N', $error['message']);
        $identifier = $error['type'] . '::' . $message . '::' . $error['file'] . '::' . $error['line'];
        return md5($identifier);
    }
    
    /** The lines in the log's last $tailBytes bytes, read as one block. */
    private function readTail() {
        $size = (int)filesize($this->logFile);
        $from = max(0, $size - $this->tailBytes);
        $tail = (string)file_get_contents($this->logFile, false, null, $from, $this->tailBytes);
        $lines = explode("\n", $tail);
        if ($from > 0) {
            array_shift($lines); // cut mid-line
        }
        return $lines;
    }

    /** The time of the first line the last read looked at; null when it found none. */
    public function readFrom(): ?int {
        return self::$readFrom ?: null;
    }

    /**
     * Clear the cache
     */
    public function clearCache() {
        self::$cache = null;
        self::$cacheTime = 0;
    }
}