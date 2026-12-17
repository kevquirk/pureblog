<?php

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Session, CSRF, and login helpers
// ---------------------------------------------------------------------------

function start_admin_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => base_path() ?: '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function csrf_token(): string
{
    start_admin_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    $token = csrf_token();
    return '<input type="hidden" name="csrf_token" value="' . e($token) . '">';
}

function verify_csrf(): void
{
    start_admin_session();
    $token = isset($_POST['csrf_token']) ? (string) $_POST['csrf_token'] : '';

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if ($token === '' || !is_string($sessionToken) || !hash_equals($sessionToken, $token)) {
        http_response_code(403);
        exit('Invalid CSRF token.');
    }
}

function is_admin_logged_in(): bool
{
    return !empty($_SESSION['is_admin']);
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) {
        return $ip === $cidr;
    }

    [$subnet, $prefixRaw] = explode('/', $cidr, 2);
    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $prefix = (int) $prefixRaw;
    $maxPrefix = strlen($ipBin) * 8;
    if ($prefix < 0 || $prefix > $maxPrefix) {
        return false;
    }

    $fullBytes = intdiv($prefix, 8);
    $remBits = $prefix % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }
    if ($remBits > 0) {
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
            return false;
        }
    }

    return true;
}

/**
 * Resolve the client IP address, trusting CF-Connecting-IP only when
 * REMOTE_ADDR belongs to Cloudflare's published edge proxy ranges.
 */
function get_client_ip(): string
{
    $remoteAddr = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remoteAddr === '') {
        return '';
    }

    $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cfIp === '' || filter_var($cfIp, FILTER_VALIDATE_IP) === false) {
        return $remoteAddr;
    }

    $cloudflareCidrs = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    foreach ($cloudflareCidrs as $cidr) {
        if (ip_in_cidr($remoteAddr, $cidr)) {
            return $cfIp;
        }
    }

    return $remoteAddr;
}

function get_login_failure_state(string $ip): array
{
    $file = PUREBLOG_DATA_PATH . '/login-failures.json';
    if (!is_file($file)) {
        return ['failures' => 0, 'lockout_until' => 0];
    }
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data) || !isset($data[$ip])) {
        return ['failures' => 0, 'lockout_until' => 0];
    }
    return [
        'failures'      => (int) ($data[$ip]['failures'] ?? 0),
        'lockout_until' => (int) ($data[$ip]['lockout_until'] ?? 0),
    ];
}

function record_login_failure(string $ip): array
{
    $file = PUREBLOG_DATA_PATH . '/login-failures.json';
    if (!is_dir(PUREBLOG_DATA_PATH)) {
        mkdir(PUREBLOG_DATA_PATH, 0755, true);
    }

    $fp = fopen($file, 'c+');
    $data = [];
    if ($fp !== false) {
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
    }

    $now = time();
    foreach (array_keys($data) as $storedIp) {
        $until = (int) ($data[$storedIp]['lockout_until'] ?? 0);
        if ($until > 0 && $until < $now - 3600) {
            unset($data[$storedIp]);
        }
    }

    $entry = $data[$ip] ?? ['failures' => 0, 'lockout_until' => 0];
    $entry['failures'] = (int) $entry['failures'] + 1;
    if ($entry['failures'] >= 5) {
        $entry['lockout_until'] = $now + (5 * 60);
    }
    $data[$ip] = $entry;

    if ($fp !== false) {
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($data, JSON_PRETTY_PRINT));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    } else {
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }

    return [
        'failures'      => (int) $entry['failures'],
        'lockout_until' => (int) ($entry['lockout_until'] ?? 0),
    ];
}

function clear_login_failures(string $ip): void
{
    $file = PUREBLOG_DATA_PATH . '/login-failures.json';
    if (!is_file($file)) {
        return;
    }
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data)) {
        return;
    }
    unset($data[$ip]);
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
}

// Derive unique remember-me cookie name based on site URL to prevent collisions.
function get_remember_me_cookie_name(): string
{
    return 'pb_remember_' . substr(hash('sha256', get_base_url()), 0, 8);
}

function set_remember_me_cookie(): void
{
    $selector  = bin2hex(random_bytes(16));
    $validator = bin2hex(random_bytes(32));
    $expires   = time() + (90 * 24 * 60 * 60);

    $file   = PUREBLOG_DATA_PATH . '/remember-me.json';
    $tokens = [];
    if (is_file($file)) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        if (is_array($decoded)) {
            $tokens = $decoded;
        }
    }

    $now = time();
    foreach (array_keys($tokens) as $storedSelector) {
        if ((int) ($tokens[$storedSelector]['expires'] ?? 0) < $now) {
            unset($tokens[$storedSelector]);
        }
    }

    $tokens[$selector] = [
        'validator_hash' => hash('sha256', $validator),
        'expires'        => $expires,
    ];

    if (!is_dir(PUREBLOG_DATA_PATH)) {
        mkdir(PUREBLOG_DATA_PATH, 0755, true);
    }
    if (file_put_contents($file, json_encode($tokens, JSON_PRETTY_PRINT), LOCK_EX) === false) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    setcookie(get_remember_me_cookie_name(), $selector . ':' . $validator, [
        'expires'  => $expires,
        'path'     => base_path() ?: '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_remember_me_cookie(): void
{
    $cookieName = get_remember_me_cookie_name();
    $cookie = $_COOKIE[$cookieName] ?? '';
    if ($cookie !== '') {
        $parts = explode(':', $cookie, 2);
        if (count($parts) === 2) {
            $file = PUREBLOG_DATA_PATH . '/remember-me.json';
            if (is_file($file)) {
                $tokens = json_decode((string) @file_get_contents($file), true);
                if (is_array($tokens)) {
                    unset($tokens[$parts[0]]);
                    file_put_contents($file, json_encode($tokens, JSON_PRETTY_PRINT), LOCK_EX);
                }
            }
        }
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    setcookie($cookieName, '', [
        'expires'  => time() - 3600,
        'path'     => base_path() ?: '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_all_remember_me_tokens(): void
{
    $file = PUREBLOG_DATA_PATH . '/remember-me.json';
    if (is_file($file)) {
        file_put_contents($file, json_encode([], JSON_PRETTY_PRINT), LOCK_EX);
    }
}

function maybe_restore_admin_from_cookie(): void
{
    if (is_admin_logged_in()) {
        return;
    }
    $cookieName = get_remember_me_cookie_name();
    $cookie = $_COOKIE[$cookieName] ?? '';
    if ($cookie === '') {
        return;
    }
    $parts = explode(':', $cookie, 2);
    if (count($parts) !== 2) {
        return;
    }
    [$selector, $validator] = $parts;

    $file = PUREBLOG_DATA_PATH . '/remember-me.json';
    if (!is_file($file)) {
        return;
    }
    $tokens = json_decode((string) @file_get_contents($file), true);
    if (!is_array($tokens) || !isset($tokens[$selector])) {
        return;
    }

    $entry = $tokens[$selector];
    if ((int) ($entry['expires'] ?? 0) < time()) {
        unset($tokens[$selector]);
        file_put_contents($file, json_encode($tokens, JSON_PRETTY_PRINT), LOCK_EX);
        return;
    }

    if (!hash_equals((string) ($entry['validator_hash'] ?? ''), hash('sha256', $validator))) {
        return;
    }

    unset($tokens[$selector]);
    file_put_contents($file, json_encode($tokens, JSON_PRETTY_PRINT), LOCK_EX);
    session_regenerate_id(true);
    $_SESSION['is_admin'] = true;
    set_remember_me_cookie();
}

function require_admin_login(): void
{
    maybe_restore_admin_from_cookie();
    if (!is_admin_logged_in()) {
        header('Location: ' . base_path() . '/admin/index.php');
        exit;
    }
}

// Set site-specific session name to prevent collisions across multiple pureblog installations.
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('pb_session_' . substr(hash('sha256', get_base_url()), 0, 8));
}
