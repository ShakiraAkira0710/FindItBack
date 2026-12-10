<?php
define('DB_HOST', 'localhost');
define('DB_NAME', 'findly_db');
define('DB_USER', 'root');
define('DB_PASS', '');
define('BASE_URL', '/LostandFoundSystem/');

// Trusted canonical application URL used for verification & password-reset links (never trust HTTP_HOST)
define('APP_URL', 'http://localhost/LostandFoundSystem/');

// Prevent raw PHP error/path disclosure in HTTP responses while preserving server diagnostics in logs
if (PHP_SAPI !== 'cli') {
    error_reporting(E_ALL);
    @ini_set('display_errors', '0');
    @ini_set('display_startup_errors', '0');
    @ini_set('log_errors', '1');
}

// Optional external mail secrets file kept strictly outside XAMPP htdocs document root (never commit real passwords)
$_fibExternalMailConfig = getenv('FIB_MAIL_CONFIG_FILE') ?: dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_config' . DIRECTORY_SEPARATOR . 'finditback_mail.php';
if (is_string($_fibExternalMailConfig) && $_fibExternalMailConfig !== '' && is_file($_fibExternalMailConfig)) {
    require_once $_fibExternalMailConfig;
}
unset($_fibExternalMailConfig);

// Helper to resolve constant from environment variable -> fallback
$_fibEnvOrDefault = static function (string $envKey, $default) {
    $val = getenv($envKey);
    return ($val !== false && $val !== '') ? $val : $default;
};

// Gmail / PHPMailer SMTP configuration (prefer _config/finditback_mail.php or FIB_* environment variables)
if (!defined('SMTP_ENABLED')) {
    $envEnabled = getenv('FIB_SMTP_ENABLED');
    define('SMTP_ENABLED', $envEnabled !== false && in_array(strtolower(trim((string)$envEnabled)), ['1', 'true', 'yes', 'on'], true));
}
if (!defined('SMTP_HOST')) {
    define('SMTP_HOST', (string)$_fibEnvOrDefault('FIB_SMTP_HOST', 'smtp.gmail.com'));
}
if (!defined('SMTP_PORT')) {
    define('SMTP_PORT', (int)$_fibEnvOrDefault('FIB_SMTP_PORT', 587));
}
if (!defined('SMTP_ENCRYPTION')) {
    define('SMTP_ENCRYPTION', strtolower(trim((string)$_fibEnvOrDefault('FIB_SMTP_ENCRYPTION', 'tls')))); // 'tls' (587) or 'ssl' (465)
}
if (!defined('SMTP_USER')) {
    define('SMTP_USER', (string)$_fibEnvOrDefault('FIB_SMTP_USER', ''));
}
if (!defined('SMTP_PASS')) {
    define('SMTP_PASS', (string)$_fibEnvOrDefault('FIB_SMTP_PASS', ''));
}
if (!defined('MAIL_FROM_EMAIL')) {
    define('MAIL_FROM_EMAIL', (string)$_fibEnvOrDefault('FIB_MAIL_FROM_EMAIL', 'noreply@ctu.edu.ph'));
}
if (!defined('MAIL_FROM_NAME')) {
    define('MAIL_FROM_NAME', (string)$_fibEnvOrDefault('FIB_MAIL_FROM_NAME', 'FindItBack - Campus Lost & Found'));
}
if (!defined('ADMIN_NOTIFICATION_EMAIL')) {
    define('ADMIN_NOTIFICATION_EMAIL', (string)$_fibEnvOrDefault('FIB_ADMIN_NOTIFICATION_EMAIL', ''));
}
unset($_fibEnvOrDefault);

// Security Headers
if (php_sapi_name() !== 'cli' && !headers_sent()) {
    header("X-Content-Type-Options: nosniff");
    header("X-Frame-Options: SAMEORIGIN");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline';");
}
