<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auto_upgrade.php';

// Force HTTPS and set secure cookie parameters globally
if (PHP_SAPI !== 'cli') {
    // Send HSTS header
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');

    // Force HTTPS redirect if not local
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || 
               (!empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443) ||
               (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
               
    $host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST) ?: '';
    $isLocal = ($host === 'localhost' || $host === '127.0.0.1' || strpos($host, '192.168.') === 0 || strpos($host, '10.') === 0);

    if (!$isHttps && !$isLocal) {
        $redirectUrl = 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
        header('Location: ' . $redirectUrl, true, 301);
        exit;
    }

    // Set secure session cookie parameters
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params([
            'lifetime' => defined('SESSION_LIFETIME') ? SESSION_LIFETIME : 86400,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);
        session_start();
    }
}

class Database {
    private static ?PDO $instance = null;

    public static function connect(): PDO {
        if (self::$instance === null) {
            try {
                self::$instance = new PDO(
                    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                    DB_USER,
                    DB_PASS,
                    [
                        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES   => false,
                        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
                    ]
                );
                
                // Set connection timezone to UTC so NOW() returns UTC
                // All timestamps stored as UTC; displayed in user's timezone
                @self::$instance->exec("SET time_zone = '+00:00'");
                
            } catch (PDOException $e) {
                die("Database connection failed. Check config.php");
            }

            // Auto-upgrade DB schema if needed (runs once)
            autoUpgradeIfNeeded();
        }
        return self::$instance;
    }

    public static function reconnect(): PDO {
        self::$instance = null;
        return self::connect();
    }
}

// ─── Auth helpers ────────────────────────────────────────

// Site-wide access must be assigned by the operator, never from editable profile fields.
function siteAdminId(): int {
    return (int)filter_var(getenv('MAILVIBEE_ADMIN_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
}

function isSiteAdmin(): bool {
    $id = siteAdminId();
    return $id > 0 && (int)($_SESSION['user_id'] ?? 0) === $id;
}

function requireSiteAdmin(): void {
    requireLogin();
    if (!isSiteAdmin()) {
        http_response_code(403);
        exit('Administrator access required.');
    }
}

function requireLogin(): void {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) {
        header('Location: /portal/login.php');
        exit;
    }
}

function currentUser(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    $db = Database::connect();
    try {
        $stmt = $db->prepare("SELECT id, name, email, signature, created_at FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        $stmt = $db->prepare("SELECT id, name, email, created_at FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if ($user) $user['signature'] = '';
    }
    return $user ?: null;
}

function isLoggedIn(): bool {
    return !empty($_SESSION['user_id']);
}

// ─── CSRF ────────────────────────────────────────────────

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken()) . '">';
}

function verifyCsrf(): void {
    if (!is_string($_POST['csrf_token'] ?? null) || empty($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
               || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
               || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);
               
        if ($isAjax) {
            jsonResponse(['success' => false, 'error' => 'Session expired. Please refresh the page.'], 403);
        }
        
        setFlash('error', 'Session expired. Please try again.');
        $back = '/portal/' . basename($_SERVER['SCRIPT_NAME'] ?? 'dashboard.php');
        header('Location: ' . $back);
        exit;
    }
}

// ─── Flash messages ──────────────────────────────────────

function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

// ─── Sanitize ────────────────────────────────────────────

function sanitize(string $input): string {
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

function jsonResponse(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ─── Security Helpers ────────────────────────────────────

function securePasswordHash(string $password): string {
    if (defined('PASSWORD_ARGON2ID')) {
        try {
            return password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 2
            ]);
        } catch (Throwable $t) {}
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function verifyPasswordStrength(string $password): ?string {
    if (strlen($password) < 12) {
        return 'Password must be at least 12 characters long.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Password must contain at least one uppercase letter.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'Password must contain at least one lowercase letter.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Password must contain at least one number.';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        return 'Password must contain at least one special character.';
    }
    return null;
}
