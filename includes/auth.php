<?php
declare(strict_types=1);

// Secure session configuration
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) &&
                    $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// Session inactivity timeout: 30 minutes
function check_session_timeout(): void
{
    $timeout = 1800;

    if (
        !empty($_SESSION['last_activity']) &&
        time() - $_SESSION['last_activity'] > $timeout
    ) {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: /agri_inventory/auth/login.php?expired=1');
        exit;
    }

    $_SESSION['last_activity'] = time();
}

// CSRF token generation
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// CSRF validation
function verify_csrf_token(?string $token): bool
{
    return isset($_SESSION['csrf_token']) &&
        is_string($token) &&
        hash_equals($_SESSION['csrf_token'], $token);
}

// Get logged-in user
function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    return [
        'id' => (int)$_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'role' => $_SESSION['role'],
        'zone_id' => isset($_SESSION['zone_id']) &&
                     $_SESSION['zone_id'] !== null
            ? (int)$_SESSION['zone_id']
            : null,
        'sub_depot_id' => isset($_SESSION['sub_depot_id']) &&
                          $_SESSION['sub_depot_id'] !== null
            ? (int)$_SESSION['sub_depot_id']
            : null
    ];
}

// Check authentication
function require_login(): void
{
    check_session_timeout();

    if (empty($_SESSION['user_id'])) {
        header('Location: /agri_inventory/auth/login.php');
        exit;
    }
}

// Restrict access by role
function require_role(string $role): void
{
    require_login();

    if ($_SESSION['role'] !== $role) {
        http_response_code(403);
        exit('Access denied.');
    }
}

// Restrict Zone users to their own Zone
function require_zone_access(int $zone_id): void
{
    require_role('zone');

    if ((int)$_SESSION['zone_id'] !== $zone_id) {
        http_response_code(403);
        exit('You are not authorized to access this zone.');
    }
}

// Restrict Sub-depot users to their own Sub-depot
function require_sub_depot_access(int $sub_depot_id): void
{
    require_role('sub_depo');

    if (
        empty($_SESSION['sub_depot_id']) ||
        (int)$_SESSION['sub_depot_id'] !== $sub_depot_id
    ) {
        http_response_code(403);
        exit('You are not authorized to access this sub-depot.');
    }
}

// Login user
function login_user(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['role'] = $user['role'];

    $_SESSION['zone_id'] = isset($user['zone_id']) &&
                           $user['zone_id'] !== null
        ? (int)$user['zone_id']
        : null;

    $_SESSION['sub_depot_id'] = isset($user['sub_depot_id']) &&
                                $user['sub_depot_id'] !== null
        ? (int)$user['sub_depot_id']
        : null;

    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Logout user
function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => 'Lax'
        ]);
    }

    session_destroy();
}
