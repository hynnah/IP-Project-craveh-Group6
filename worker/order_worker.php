<?php
// The consumer side of the broker — a long-running process, not a web page.
//
//   php worker/order_worker.php           run until stopped (Ctrl+C)
//   php worker/order_worker.php --once    one pass, then exit
//
// Each pass does two jobs:
//   1. publish any outbox rows that never reached the broker
//   2. consume whatever is waiting on the queue and act on it
//
// Why this exists at all: sending a customer their confirmation must happen,
// but nobody should stare at a spinner on the checkout page while it does.
// The order commits, an event goes on the queue, and this process does the
// slow part on its own time.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This worker runs from the command line, not over HTTP.\n");
}

date_default_timezone_set('Asia/Manila');

define('CRAVEH_NO_SESSION', true);

// config.php chooses its database credentials from $_SERVER['SERVER_NAME'],
// which only a web request sets. From the command line it is absent, so
// without this the worker falls through to the 'online' branch and tries to
// connect with placeholder credentials. Set as a fallback, never an override.
$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';

require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/broker.php';
require_once __DIR__ . '/../api/mailer.php';

const POLL_SECONDS = 5;
const BATCH_SIZE = 10;
const DUPLICATE_KEY = 1062;
const LOG_FILE = __DIR__ . '/notifications.log';

$runOnce = in_array('--once', $argv ?? [], true);

function out(string $message): void {
    echo '[' . date('H:i:s') . '] ' . $message . PHP_EOL;
}

// ── Delivery ─────────────────────────────────────────────────────────────

/**
 * Hand a notification to whatever channel is configured.
 *
 * No email provider is wired up yet, so messages are written to a log file.
 * That is a real delivery channel for a demo and an honest one — the row
 * records provider 'log', not a claim that an email was sent. Adding
 * Postmark later means replacing this function and nothing else.
 */
function deliver(string $recipient, string $name, string $subject, string $body): array {
    // Always keep a local copy. When mail works this is a record of what was
    // sent; when it does not, it is the delivery.
    $entry = sprintf(
        "===== %s =====\nTo: %s\nSubject: %s\n\n%s\n\n",
        date('c'), $recipient, $subject, $body
    );
    @file_put_contents(LOG_FILE, $entry, FILE_APPEND | LOCK_EX);

    if (!smtp_enabled()) {
        return ['ok' => true, 'provider' => 'log', 'error' => null];
    }

    $sent = smtp_send($recipient, $name, $subject, $body);

    // A refused mail is not a crash. The notification is recorded as failed,
    // the message is in the log, and the next order still gets processed.
    return $sent['ok']
        ? ['ok' => true, 'provider' => 'smtp', 'error' => null]
        : ['ok' => false, 'provider' => 'smtp', 'error' => $sent['error']];
}

// ── Handlers ─────────────────────────────────────────────────────────────

/**
 * Record a notification and try to deliver it.
 *
 * The unique key on (order_id, recipient, channel) is the idempotency guard.
 * The broker's HTTP API acknowledges a message as it hands it over, and a
 * worker can be restarted mid-batch, so this has to be safe to run twice:
 * the second attempt hits the key instead of sending a second email.
 *
 * Returns null when this person has already been notified about this order.
 */
function notify(mysqli $conn, int $orderId, ?int $userId, string $audience, string $email, string $name, string $subject, string $body): ?array {
    try {
        $stmt = $conn->prepare(
            "INSERT INTO notifications (order_id, user_id, audience, channel, recipient, subject, body, status)
             VALUES (?, ?, ?, 'email', ?, ?, ?, 'queued')"
        );
        $stmt->bind_param('iissss', $orderId, $userId, $audience, $email, $subject, $body);
        $stmt->execute();
        $notificationId = (int) $stmt->insert_id;
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === DUPLICATE_KEY) {
            return null;
        }
        throw $e;
    }

    $result = deliver($email, $name, $subject, $body);

    $status = $result['ok'] ? 'sent' : 'failed';
    $stmt = $conn->prepare(
        'UPDATE notifications
         SET status = ?, provider = ?, error = ?, sent_at = IF(? = \'sent\', CURRENT_TIMESTAMP, NULL)
         WHERE id = ?'
    );
    $stmt->bind_param('ssssi', $status, $result['provider'], $result['error'], $status, $notificationId);
    $stmt->execute();
    $stmt->close();

    return $result;
}

function handleOrderCreated(mysqli $conn, array $data): string {
    $orderId = (int) ($data['orderId'] ?? 0);
    if (!$orderId) {
        return 'ignored (no orderId)';
    }

    $stmt = $conn->prepare(
        'SELECT o.id, o.total_amount, o.status, o.payment_method, o.payment_status,
                o.delivery_address, o.phone, u.id AS user_id, u.name, u.email
         FROM orders o JOIN users u ON u.id = o.user_id
         WHERE o.id = ?'
    );
    $stmt->bind_param('i', $orderId);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$order) {
        return "ignored (order #$orderId no longer exists)";
    }

    $items = $conn->query(
        'SELECT menu_item_name, quantity FROM order_items WHERE order_id = ' . $orderId . ' ORDER BY id'
    )->fetch_all(MYSQLI_ASSOC);
    $itemLines = implode("\n", array_map(
        static fn($i) => '  ' . $i['quantity'] . ' x ' . $i['menu_item_name'],
        $items
    ));

    $outcomes = [];

    // ── The customer: their order was received ──
    $customerSubject = "Craveh order #$orderId confirmed";
    $customerBody = sprintf(
        "Hi %s,\n\nWe have your order #%d.\n\n%s\n\nTotal: PHP %.2f\nPayment: %s (%s)\nDeliver to: %s\n\nYou can follow it on your order history page.\n\n— Craveh",
        $order['name'],
        $orderId,
        $itemLines,
        (float) $order['total_amount'],
        strtoupper($order['payment_method']),
        $order['payment_status'],
        $order['delivery_address']
    );

    $result = notify($conn, $orderId, (int) $order['user_id'], 'customer', $order['email'], $order['name'], $customerSubject, $customerBody);
    if ($result === null) {
        $outcomes[] = 'customer already notified';
    } elseif (!$result['ok']) {
        $outcomes[] = "customer FAILED ({$result['error']})";
    } else {
        $outcomes[] = $result['provider'] === 'log'
            ? 'customer written to notifications.log'
            : "emailed customer {$order['email']}";
    }

    // ── The kitchen: an order has arrived ──
    // One event, two audiences. Fanning out here rather than at checkout is
    // the point of the broker: the customer's page returned long ago.
    $staff = $conn->query("SELECT id, name, email FROM users WHERE role = 'admin'")->fetch_all(MYSQLI_ASSOC);

    $staffSubject = "New order #$orderId — PHP " . number_format((float) $order['total_amount'], 2);
    $staffBody = sprintf(
        "A new order has come in.\n\nOrder:    #%d\nCustomer: %s (%s)\nPhone:    %s\n\n%s\n\nTotal:    PHP %.2f\nPayment:  %s (%s)\nDeliver to: %s\n\nOpen the admin panel to confirm it.\n\n— Craveh",
        $orderId,
        $order['name'],
        $order['email'],
        $order['phone'],
        $itemLines,
        (float) $order['total_amount'],
        strtoupper($order['payment_method']),
        $order['payment_status'],
        $order['delivery_address']
    );

    $notified = 0;
    foreach ($staff as $member) {
        $result = notify($conn, $orderId, (int) $member['id'], 'staff', $member['email'], $member['name'], $staffSubject, $staffBody);
        if ($result !== null && $result['ok']) {
            $notified++;
        }
    }
    if ($staff) {
        $outcomes[] = "notified $notified of " . count($staff) . ' staff';
    }

    return "order #$orderId: " . implode(', ', $outcomes);
}

function processMessage(mysqli $conn, array $message): string {
    $event = (string) ($message['event'] ?? '');
    $data = is_array($message['data'] ?? null) ? $message['data'] : [];

    return match ($event) {
        'order.created' => handleOrderCreated($conn, $data),
        // Unknown events are not errors. A publisher may be newer than this
        // worker, and refusing to start on an unfamiliar message type would
        // make every deployment a coordinated one.
        default => "ignored (unknown event '$event')",
    };
}

// ── Passes ───────────────────────────────────────────────────────────────

function publishBacklog(mysqli $conn): int {
    $rows = $conn->query(
        'SELECT id, event_type, payload FROM outbox
         WHERE published_at IS NULL
         ORDER BY id LIMIT ' . BATCH_SIZE
    )->fetch_all(MYSQLI_ASSOC);

    $sent = 0;
    foreach ($rows as $row) {
        $payload = json_decode((string) $row['payload'], true) ?: [];
        if (outbox_try_publish($conn, (int) $row['id'], $row['event_type'], $payload)) {
            $sent++;
            out("  published outbox #{$row['id']} ({$row['event_type']})");
        } else {
            out("  outbox #{$row['id']} still failing — will retry");
        }
    }
    return $sent;
}

function consumeBatch(mysqli $conn): int {
    $messages = broker_consume(BATCH_SIZE);
    foreach ($messages as $message) {
        try {
            out('  ' . processMessage($conn, $message));
        } catch (Throwable $e) {
            out('  ERROR processing message: ' . $e->getMessage());
        }
    }
    return count($messages);
}

// ── Main ─────────────────────────────────────────────────────────────────

if (!broker_enabled()) {
    out('Broker is not configured. Add $broker_config to api/config.php.');
    out('Nothing is lost meanwhile — events are piling up in the outbox table.');
    exit(1);
}

try {
    broker_declare_queue();
} catch (Throwable $e) {
    out('Could not reach the broker: ' . $e->getMessage());
    exit(1);
}

$config = broker_config();
out("Worker started. Queue: {$config['queue']}" . ($runOnce ? ' (single pass)' : ', Ctrl+C to stop'));

do {
    try {
        $published = publishBacklog($conn);
        $consumed = consumeBatch($conn);

        if ($published || $consumed) {
            $depth = broker_queue_depth();
            out("pass: published $published, consumed $consumed" . ($depth !== null ? ", $depth waiting" : ''));
        }
    } catch (Throwable $e) {
        // A worker that dies on the first blip is worse than one that waits.
        out('pass failed: ' . $e->getMessage());
    }

    if (!$runOnce) {
        sleep(POLL_SECONDS);
    }
} while (!$runOnce);

out('Done.');
