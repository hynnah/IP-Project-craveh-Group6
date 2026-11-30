<?php
// Shared setup for every API endpoint: JSON header, DB connection, and the
// token check that protects the endpoints.
header('Content-Type: application/json');
ini_set('display_errors', '0');

// Security headers on every API response.
//
// These are cheap and they close real classes of mistake:
//   nosniff        a browser that guesses a response's type can be talked into
//                  running JSON as script; this forbids the guessing
//   frameguard     an API response has no business inside an <iframe>
//   no-referrer    keeps query strings and paths out of the Referer header
//                  sent to third parties
//   CSP            default-src 'none' says this response may load nothing at
//                  all, which is exactly right for JSON
//   no-store       authenticated responses carry someone's orders and address;
//                  they should not sit in a shared cache or a browser's disk
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
header('Cache-Control: no-store');

// MySQL returns TIMESTAMP columns in its session timezone, which on this
// install is the system clock. PHP defaults to UTC when php.ini sets no
// date.timezone, so strtotime() would read a Manila timestamp as a UTC one
// and land eight hours out. Pinning PHP to the same zone keeps the two
// systems agreeing about what time it is.
date_default_timezone_set('Asia/Manila');

// Any uncaught error (e.g. a failed query) becomes a JSON 500 instead of an HTML error page.
set_exception_handler(function ($e) {
    error_log($e);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error']);
});

// The session no longer carries identity — that is the token's job. It is kept
// only as scratch storage for a GUEST's cart, which belongs to nobody until
// they log in. Server-to-server endpoints (the payment webhook and the
// simulator) skip it entirely: they have no browser, and PHP locks the session
// file for a whole request, so a request holding the lock while calling
// another endpoint that wants it would deadlock.
if (!defined('CRAVEH_NO_SESSION')) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/jwt.php';

function respond($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function fail($error, $status) {
    respond(['success' => false, 'error' => $error], $status);
}

function readJsonBody() {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        fail('Invalid JSON payload', 400);
    }
    return $input;
}

// delivery_address is stored as JSON text; return it decoded (or null).
function decodeUserAddress($user) {
    $user['delivery_address'] = !empty($user['delivery_address'])
        ? json_decode($user['delivery_address'], true)
        : null;
    return $user;
}

// ── Token-based authentication ───────────────────────────────────────────

/** The verified claims of the bearer token on this request, if any. */
function authClaims(): ?array {
    static $claims = null;
    static $checked = false;
    if (!$checked) {
        $claims = jwt_verify(jwt_from_request());
        $checked = true;
    }
    return $claims;
}

function currentUserId(): ?int {
    $claims = authClaims();
    return isset($claims['sub']) ? (int) $claims['sub'] : null;
}

function requireLogin(): int {
    $id = currentUserId();
    if (!$id) {
        // 401 means "no usable credentials", which is what the client needs to
        // know to go and get a new token.
        fail('Authentication required', 401);
    }
    return $id;
}

// The role is read from the database rather than taken from the token. A
// token is valid until it expires, so a role baked into one would keep a
// revoked administrator working for up to two hours.
function currentRole(): ?string {
    global $conn;
    $id = currentUserId();
    if (!$id) {
        return null;
    }
    $stmt = $conn->prepare('SELECT role FROM users WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row['role'] ?? null;
}

function isAdmin(): bool {
    return currentRole() === 'admin';
}

function requireAdmin(): int {
    $id = requireLogin();
    if (!isAdmin()) {
        // 403, not 401: the credentials were fine, the permission was not.
        fail('Administrator access required', 403);
    }
    return $id;
}

/** Issue a token for a user who has just proved who they are. */
function issueTokenFor(int $userId, string $email): array {
    $token = jwt_issue(['sub' => $userId, 'email' => $email]);
    return [
        'token' => $token,
        'tokenType' => 'Bearer',
        'expiresIn' => JWT_LIFETIME_SECONDS,
    ];
}

/** Restore a saved cart at login, keeping a guest cart if there is no saved one. */
function restoreCartFor(int $userId): array {
    global $conn;
    $stmt = $conn->prepare('SELECT cart_data FROM user_carts WHERE user_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $saved = $row ? (json_decode($row['cart_data'], true) ?? []) : [];
    $_SESSION['cart'] = $saved ?: ($_SESSION['cart'] ?? []);
    return $_SESSION['cart'];
}

// ── Store location ───────────────────────────────────────────────────────
// Where deliveries start from. Defaults are used when config.php predates
// this feature, so nothing breaks on an older copy of the project.
function store_config(): array {
    global $store_config;

    $defaults = [
        'name' => 'Craveh Kitchen',
        'address' => 'Cebu City, Philippines',
        'lat' => 10.3157,
        'lng' => 123.8854,
        // Assumed door-to-door time once an order is dispatched. Real
        // telemetry would replace this; the API contract would not change.
        'delivery_minutes' => 15,
    ];

    return array_replace($defaults, is_array($store_config ?? null) ? $store_config : []);
}
