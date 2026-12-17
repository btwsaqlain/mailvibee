<?php
/**
 * BounceHandler - Categorize SMTP errors correctly
 * Looks for SMTP codes anywhere in the message, not just at position 0
 */
class BounceHandler {
    
    const SOFT_BOUNCE = 'soft';
    const HARD_BOUNCE = 'hard';
    const AUTH_FAIL   = 'auth_fail';
    const CONN_FAIL   = 'conn_fail';
    const UNKNOWN     = 'unknown';
    
    /**
     * Categorize SMTP error message
     */
    public static function categorize($errorMessage) {
        $msg = trim($errorMessage);
        $msgLower = strtolower($msg);
        
        // 1. Check for AUTH failures (5xx auth codes or "auth" keyword)
        if (preg_match('/\b(535|530|538)\b/', $msg) || 
            stripos($msg, 'auth') !== false ||
            stripos($msg, 'incorrect authentication') !== false ||
            stripos($msg, 'authentication failed') !== false) {
            return [
                'type' => self::AUTH_FAIL,
                'code' => self::extractCode($msg, '5xx'),
                'message' => $msg,
                'should_disable_smtp' => true,
            ];
        }
        
        // 2. Check for connection failures
        if (stripos($msg, 'connection failed') !== false ||
            stripos($msg, 'connection timed out') !== false ||
            stripos($msg, 'no response') !== false ||
            stripos($msg, 'could not connect') !== false ||
            stripos($msg, 'name or service not known') !== false) {
            return [
                'type' => self::CONN_FAIL,
                'code' => '',
                'message' => $msg,
                'should_disable_smtp' => false,
            ];
        }
        
        // 3. Look for 5xx code anywhere (hard bounce)
        if (preg_match('/\b5\d{2}\b/', $msg, $m)) {
            return [
                'type' => self::HARD_BOUNCE,
                'code' => $m[0],
                'message' => $msg,
                'should_disable_smtp' => false,
            ];
        }
        
        // 4. Look for 4xx code (soft bounce)
        if (preg_match('/\b4\d{2}\b/', $msg, $m)) {
            return [
                'type' => self::SOFT_BOUNCE,
                'code' => $m[0],
                'message' => $msg,
                'should_disable_smtp' => false,
            ];
        }
        
        // 5. Recipient-specific keywords (hard bounce)
        $hardKeywords = ['user unknown', 'mailbox not found', 'no such user', 
                         'recipient rejected', 'address rejected', 'does not exist',
                         'invalid recipient', 'recipient address rejected'];
        foreach ($hardKeywords as $kw) {
            if (stripos($msg, $kw) !== false) {
                return [
                    'type' => self::HARD_BOUNCE,
                    'code' => '',
                    'message' => $msg,
                    'should_disable_smtp' => false,
                ];
            }
        }
        
        return [
            'type' => self::UNKNOWN,
            'code' => '',
            'message' => $msg,
            'should_disable_smtp' => false,
        ];
    }
    
    private static function extractCode($msg, $fallback = '') {
        if (preg_match('/\b(\d{3})\b/', $msg, $m)) {
            return $m[1];
        }
        return $fallback;
    }
    
    /**
     * Should this email be retried?
     */
    public static function shouldRetry($bounceType, $retryCount = 0) {
        if ($bounceType === self::SOFT_BOUNCE && $retryCount < 3) return true;
        if ($bounceType === self::CONN_FAIL && $retryCount < 2) return true;
        return false;
    }
    
    public static function getDomainBounceRate($db, $userId, $domain) {
        try {
            $stmt = $db->prepare("
                SELECT 
                    COUNT(*) as total,
                    SUM(CASE WHEN bounce_type IN ('hard','auth_fail') THEN 1 ELSE 0 END) as bad
                FROM campaign_emails ce
                JOIN campaigns c ON c.id = ce.campaign_id
                WHERE c.user_id = ? 
                AND ce.recipient_email LIKE ?
                AND ce.bounce_type IS NOT NULL
                AND ce.sent_at > DATE_SUB(NOW(), INTERVAL 7 DAY)
            ");
            $stmt->execute([$userId, '%@' . $domain]);
            $result = $stmt->fetch();
            if (!$result || $result['total'] == 0) return 0;
            return round(($result['bad'] / $result['total']) * 100, 2);
        } catch (Exception $e) {
            return 0;
        }
    }
}
