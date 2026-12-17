<?php
/**
 * Logger - Structured logging to file + database
 */

class Logger {
    
    const ERROR = 'ERROR';
    const WARN = 'WARN';
    const INFO = 'INFO';
    const DEBUG = 'DEBUG';
    
    private static $db = null;
    private static $logDir = null;
    
    public static function init($db = null, $logDir = null) {
        self::$db = $db;
        self::$logDir = $logDir ?: __DIR__ . '/../uploads/logs';
        
        // Create log directory if doesn't exist
        if (!is_dir(self::$logDir)) {
            mkdir(self::$logDir, 0755, true);
        }
    }
    
    /**
     * Main logging method
     */
    public static function log($level, $message, $context = []) {
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = [
            'timestamp' => $timestamp,
            'level' => $level,
            'message' => $message,
            'context' => $context,
            'user_id' => $_SESSION['user_id'] ?? null,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        
        // Log to file (always)
        self::logToFile($level, $logEntry);
        
        // Log to database if available (for dashboards)
        if (self::$db && in_array($level, [self::ERROR, self::WARN])) {
            self::logToDatabase($logEntry);
        }
    }
    
    private static function logToFile($level, $entry) {
        $logFile = self::$logDir . '/' . strtolower($level) . '-' . date('Y-m-d') . '.log';
        
        $line = json_encode($entry) . "\n";
        file_put_contents($logFile, $line, FILE_APPEND);
        
        // Rotate logs older than 30 days
        self::rotateOldLogs();
    }
    
    private static function logToDatabase($entry) {
        try {
            if (!self::$db) return;
            
            $stmt = self::$db->prepare("
                INSERT INTO logs (level, message, context, user_id, ip, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            
            $stmt->execute([
                $entry['level'],
                $entry['message'],
                json_encode($entry['context']),
                $entry['user_id'],
                $entry['ip']
            ]);
        } catch (Exception $e) {
            // Fail silently - don't break if logging fails
        }
    }
    
    private static function rotateOldLogs() {
        $files = glob(self::$logDir . '/*.log');
        $cutoffTime = time() - (30 * 24 * 60 * 60); // 30 days
        
        foreach ($files as $file) {
            if (filemtime($file) < $cutoffTime) {
                unlink($file);
            }
        }
    }
    
    // Convenience methods
    public static function error($message, $context = []) {
        self::log(self::ERROR, $message, $context);
    }
    
    public static function warn($message, $context = []) {
        self::log(self::WARN, $message, $context);
    }
    
    public static function info($message, $context = []) {
        self::log(self::INFO, $message, $context);
    }
    
    public static function debug($message, $context = []) {
        if (defined('DEBUG_MODE') && DEBUG_MODE) {
            self::log(self::DEBUG, $message, $context);
        }
    }
}

// Initialize logger in config.php
// Logger::init($db, __DIR__ . '/../uploads/logs');
