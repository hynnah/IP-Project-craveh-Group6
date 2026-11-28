<?php
// RabbitMQ, reached over its HTTP management API.
//
// A broker is normally spoken to with AMQP, which in PHP means an extension
// or a Composer package. RabbitMQ also exposes the same operations over HTTP,
// which needs nothing but curl — so this project talks to a real RabbitMQ
// (CloudAMQP) without adding a build step to a XAMPP install.
//
// The honest trade-off, which is worth stating rather than hiding: the HTTP
// API acknowledges a message at the moment it hands it over, so delivery is
// at-most-once for the processing step. A long-lived AMQP consumer would hold
// the message unacknowledged until the work succeeded. We compensate with the
// outbox table on the way in and the unique key on notifications on the way
// out — if a message is lost after delivery, the outbox row shows the event
// happened, and reprocessing cannot duplicate its effect.

require_once __DIR__ . '/config.php';

const BROKER_TIMEOUT_SECONDS = 15;
const BROKER_DEFAULT_QUEUE = 'craveh.orders';

function broker_config(): array {
    global $broker_config;

    $defaults = [
        'enabled' => false,
        'api_url' => '',
        'user' => '',
        'password' => '',
        'vhost' => '',
        'queue' => BROKER_DEFAULT_QUEUE,
    ];

    $config = array_replace($defaults, is_array($broker_config ?? null) ? $broker_config : []);

    // Half-configured is the same as off: better a visible backlog in the
    // outbox than requests hanging on a broker that was never set up.
    if ($config['api_url'] === '' || $config['user'] === '') {
        $config['enabled'] = false;
    }
    return $config;
}

function broker_enabled(): bool {
    return broker_config()['enabled'] === true;
}

/** The management API encodes the vhost into the path, and "/" is a real vhost name. */
function broker_vhost_path(array $config): string {
    return rawurlencode($config['vhost'] !== '' ? $config['vhost'] : '/');
}

function broker_request(string $method, string $path, ?array $body = null): array {
    $config = broker_config();
    $url = rtrim($config['api_url'], '/') . $path;

    $ch = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_TIMEOUT => BROKER_TIMEOUT_SECONDS,
        CURLOPT_USERPWD => $config['user'] . ':' . $config['password'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $options);

    $raw = curl_exec($ch);
    $error = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        throw new RuntimeException('Broker unreachable: ' . $error);
    }
    if ($status >= 400) {
        throw new RuntimeException("Broker returned HTTP $status: " . substr((string) $raw, 0, 300));
    }

    $decoded = json_decode((string) $raw, true);
    return is_array($decoded) ? $decoded : [];
}

/** Create the queue if it is not there yet. Declaring is idempotent. */
function broker_declare_queue(): void {
    $config = broker_config();
    broker_request(
        'PUT',
        '/queues/' . broker_vhost_path($config) . '/' . rawurlencode($config['queue']),
        ['durable' => true, 'auto_delete' => false, 'arguments' => new stdClass()]
    );
}

/**
 * Publish one event. Throws if the broker cannot be reached — the caller
 * decides what that means, because for an order it must NOT mean failure.
 */
function broker_publish(string $eventType, array $payload): bool {
    $config = broker_config();
    if (!$config['enabled']) {
        throw new RuntimeException('Broker is not configured');
    }

    $message = json_encode(['event' => $eventType, 'publishedAt' => gmdate('c'), 'data' => $payload]);

    // amq.default is the nameless default exchange: a message published to it
    // goes to the queue whose name matches the routing key.
    $response = broker_request(
        'POST',
        '/exchanges/' . broker_vhost_path($config) . '/amq.default/publish',
        [
            'properties' => ['delivery_mode' => 2, 'content_type' => 'application/json'],
            'routing_key' => $config['queue'],
            'payload' => $message,
            'payload_encoding' => 'string',
        ]
    );

    // routed:false means the broker accepted the call but no queue matched —
    // the message is gone. Treat it as a failure, not a success.
    if (empty($response['routed'])) {
        throw new RuntimeException('Broker accepted the publish but no queue matched the routing key');
    }
    return true;
}

/** Fetch up to $count messages, acknowledging them as they are handed over. */
function broker_consume(int $count = 10): array {
    $config = broker_config();
    if (!$config['enabled']) {
        return [];
    }

    $response = broker_request(
        'POST',
        '/queues/' . broker_vhost_path($config) . '/' . rawurlencode($config['queue']) . '/get',
        ['count' => max(1, $count), 'ackmode' => 'ack_requeue_false', 'encoding' => 'auto']
    );

    $messages = [];
    foreach ($response as $item) {
        $decoded = json_decode($item['payload'] ?? '', true);
        if (is_array($decoded)) {
            $messages[] = $decoded;
        }
    }
    return $messages;
}

/**
 * Try to publish one outbox row and stamp the result.
 *
 * Never throws: both the checkout request and the worker call this, and
 * neither should fail because a broker is briefly unavailable. A failure
 * leaves published_at NULL, which is exactly the state the worker looks for.
 */
function outbox_try_publish(mysqli $conn, int $outboxId, string $eventType, array $payload): bool {
    try {
        broker_publish($eventType, $payload);

        $stmt = $conn->prepare(
            'UPDATE outbox SET published_at = CURRENT_TIMESTAMP, attempts = attempts + 1, last_error = NULL WHERE id = ?'
        );
        $stmt->bind_param('i', $outboxId);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (Throwable $e) {
        $message = substr($e->getMessage(), 0, 500);
        $stmt = $conn->prepare(
            'UPDATE outbox SET attempts = attempts + 1, last_error = ? WHERE id = ?'
        );
        $stmt->bind_param('si', $message, $outboxId);
        $stmt->execute();
        $stmt->close();

        error_log("outbox $outboxId ($eventType) not published: " . $e->getMessage());
        return false;
    }
}

/** How many messages are waiting. Used by the worker's status line. */
function broker_queue_depth(): ?int {
    $config = broker_config();
    if (!$config['enabled']) {
        return null;
    }
    try {
        $queue = broker_request(
            'GET',
            '/queues/' . broker_vhost_path($config) . '/' . rawurlencode($config['queue'])
        );
        return isset($queue['messages']) ? (int) $queue['messages'] : null;
    } catch (Throwable $e) {
        return null;
    }
}
