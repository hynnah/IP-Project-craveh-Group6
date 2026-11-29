<?php
// Live delivery tracking for one order.
//
// The courier's position is DERIVED, not measured: we know when the order
// left the kitchen and roughly how long a delivery takes, so we interpolate
// between the two endpoints. If a real courier app started posting GPS
// positions tomorrow, only the middle of this file would change — the
// response contract the map consumes stays identical. That is the point of
// putting a contract in front of the data source.

require_once __DIR__ . '/bootstrap.php';

$userId = requireLogin();
$orderId = filter_var($_GET['orderId'] ?? null, FILTER_VALIDATE_INT);
if (!$orderId) {
    fail('A valid orderId is required', 400);
}

$stmt = $conn->prepare(
    'SELECT id, user_id, status, delivery_address, delivery_lat, delivery_lng,
            dispatched_at, delivered_at, created_at
     FROM orders WHERE id = ?'
);
$stmt->bind_param('i', $orderId);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$order) {
    fail('Order not found', 404);
}
// The customer sees their own orders; staff see every order, because that is
// what running the deliveries requires.
if ((int) $order['user_id'] !== $userId && !isAdmin()) {
    fail('Order not found', 404);
}

$store = store_config();
$status = $order['status'];
$hasPin = $order['delivery_lat'] !== null && $order['delivery_lng'] !== null;

// Orders placed before the map existed have no destination to draw.
if (!$hasPin) {
    respond([
        'success' => true,
        'trackable' => false,
        'reason' => 'This order has no saved delivery location',
        'order' => ['id' => (int) $order['id'], 'status' => $status],
    ]);
}

$destination = [
    'lat' => (float) $order['delivery_lat'],
    'lng' => (float) $order['delivery_lng'],
    'address' => $order['delivery_address'],
];

// ── Where is the courier? ──
// Before dispatch the food is still in the kitchen; after delivery it is at
// the door. In between, progress is elapsed time over expected duration,
// clamped so a late delivery parks the marker at the destination rather than
// sailing past it.
$deliveryMinutes = max(1, (int) $store['delivery_minutes']);
$progress = 0.0;
$etaMinutes = null;

if ($status === 'delivered') {
    $progress = 1.0;
} elseif ($status === 'out_for_delivery' && $order['dispatched_at']) {
    $elapsed = time() - strtotime($order['dispatched_at']);
    $progress = max(0.0, min(1.0, $elapsed / ($deliveryMinutes * 60)));
    $etaMinutes = max(0, (int) ceil($deliveryMinutes - $elapsed / 60));
}

$courier = $status === 'cancelled' ? null : [
    // Straight-line interpolation. The map refines this by placing the
    // marker at the same fraction along the real road route.
    'lat' => $store['lat'] + ($destination['lat'] - $store['lat']) * $progress,
    'lng' => $store['lng'] + ($destination['lng'] - $store['lng']) * $progress,
    'progress' => round($progress, 4),
    'moving' => $status === 'out_for_delivery',
];

respond([
    'success' => true,
    'trackable' => true,
    'order' => [
        'id' => (int) $order['id'],
        'status' => $status,
        'dispatchedAt' => $order['dispatched_at'],
        'deliveredAt' => $order['delivered_at'],
        'createdAt' => $order['created_at'],
    ],
    'store' => [
        'name' => $store['name'],
        'address' => $store['address'],
        'lat' => (float) $store['lat'],
        'lng' => (float) $store['lng'],
    ],
    'destination' => $destination,
    'courier' => $courier,
    'etaMinutes' => $etaMinutes,
]);
