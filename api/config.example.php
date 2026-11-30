<?php
// Copy this file to config.php and fill in your credentials.
// config.php is gitignored; never commit real passwords.
$db_config = [
    'local' => [
        'host' => 'localhost',
        'user' => 'root',
        'pass' => '',
        'name' => 'craveh_group6'
    ],
    'online' => [
        'host' => 'localhost',
        'user' => 'YOUR_DB_USER',
        'pass' => 'YOUR_DB_PASSWORD',
        'name' => 'YOUR_DB_NAME'
    ]
];

// ── Payment gateway ──────────────────────────────────────────────────────
// provider:
//   'mock'   — the built-in GCash simulator. Needs no account and works
//              offline; the whole flow (redirect, signed webhook, idempotent
//              handler) is real, only the bank is not.
//   'xendit' — Xendit Test Mode. Fill in the two values below, set the
//              webhook URL in the Xendit dashboard, and nothing else in the
//              application changes.
//
// base_url is only needed if auto-detection guesses wrong (for example when
// running behind ngrok). Leave it null otherwise.
$payment_config = [
    'provider' => 'mock',
    'base_url' => null,

    'mock' => [
        // Signs the simulator's webhooks. Any non-empty string; change it
        // and the handler will reject webhooks signed with the old one.
        'webhook_secret' => 'craveh-mock-dev-secret',
    ],

    'xendit' => [
        'secret_key' => 'xnd_development_YOUR_TEST_SECRET_KEY',
        'webhook_token' => 'YOUR_WEBHOOK_VERIFICATION_TOKEN',
    ],
];

// ── Email (SMTP) ────────────────────────────────────────────────
// The worker sends order confirmations through this. Leave enabled => false
// and it writes them to worker/notifications.log instead — nothing breaks.
//
// For Gmail the password is NOT your account password. Turn on 2-Step
// Verification, then create an App Password at
// https://myaccount.google.com/apppasswords and paste the 16 characters here
// (spaces may be included or removed, either works).
$smtp_config = [
    'enabled' => false,
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'username' => 'you@gmail.com',
    'password' => 'YOUR_16_CHARACTER_APP_PASSWORD',
    'from_email' => 'you@gmail.com',
    'from_name' => 'Craveh',
];

// ── Message broker (CloudAMQP / RabbitMQ) ────────────────────────────
// Asynchronous work: an order is published here and the worker does the slow
// part (customer notification) outside the checkout request.
//
// From the CloudAMQP console, open your instance and read the AMQP URL:
//   amqp://USER:PASSWORD@HOST/VHOST
// On the free Little Lemur plan the user and the vhost are the same string.
// api_url is the HTTPS management endpoint for that host.
//
// Leave enabled => false and nothing breaks: events queue up in the outbox
// table and the worker publishes them once this is filled in.
$broker_config = [
    'enabled' => false,
    'api_url' => 'https://YOUR_HOST.rmq.cloudamqp.com/api',
    'user' => 'YOUR_USER',
    'password' => 'YOUR_PASSWORD',
    'vhost' => 'YOUR_VHOST',
    'queue' => 'craveh.orders',
];

// ── API tokens ──────────────────────────────────────────────────
// Signs the JWTs the API issues at login. Optional: leave it as-is and a
// random key is generated once into api/.jwt_secret (gitignored), so every
// install gets its own. Set it explicitly only if several machines must
// accept each other's tokens.
$jwt_config = [
    'secret' => 'CHANGE_ME_OR_LEAVE_IT_AND_ONE_WILL_BE_GENERATED',
];

// ── Store location ───────────────────────────────────────────────────────
// Where deliveries start from, and roughly how long one takes. The delivery
// tracker interpolates the courier's position between this point and the
// customer's pin using delivery_minutes as the expected duration.
$store_config = [
    'name' => 'Craveh Kitchen',
    'address' => 'Cebu City, Philippines',
    'lat' => 10.3157,
    'lng' => 123.8854,
    'delivery_minutes' => 15,
];

// ── Google OAuth ─────────────────────────────────────────────────────────
// Client ID from Google Cloud Console > APIs & Services > Credentials.
// The client ID is public (it ships in the page); the secret is not needed
// for the browser sign-in flow used here.
$google_config = [
    'client_id' => 'YOUR_CLIENT_ID.apps.googleusercontent.com',
];

$serverName = $_SERVER['SERVER_NAME'] ?? '';
// PHP_SAPI === 'cli' covers the worker and any other command-line script,
// where SERVER_NAME is never set.
$environment = (PHP_SAPI === 'cli' || in_array($serverName, ['localhost', '127.0.0.1'], true)) ? 'local' : 'online';
$config = $db_config[$environment];

// PHP 8.1+ throws on connection errors; catch it so the client still gets JSON.
try {
    $conn = mysqli_connect($config['host'], $config['user'], $config['pass'], $config['name']);
} catch (mysqli_sql_exception $e) {
    $conn = false;
}

if (!$conn) {
    error_log('Database connection failed: ' . mysqli_connect_error());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

mysqli_set_charset($conn, 'utf8mb4');

function getDbConnection() {
    global $conn;
    return $conn;
}
