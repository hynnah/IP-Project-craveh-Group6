<?php
// Who is this request, according to its token?
//
// Used by every page on load. With no token, or an expired one, this is not
// an error — it is simply a guest, who still has a cart.

require_once __DIR__ . '/bootstrap.php';

$userId = currentUserId();

if (!$userId) {
    respond([
        'success' => true,
        'user' => null,
        'cart' => $_SESSION['cart'] ?? [],
    ]);
}

// The token proves identity; the profile still comes from the database, so a
// name changed since the token was issued is current rather than stale.
$stmt = $conn->prepare(
    'SELECT id, email, name, phone, delivery_address, role, created_at FROM users WHERE id = ?'
);
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

// A valid token for a deleted account.
if (!$user) {
    respond(['success' => true, 'user' => null, 'cart' => $_SESSION['cart'] ?? []]);
}

respond([
    'success' => true,
    'user' => decodeUserAddress($user),
    'cart' => $_SESSION['cart'] ?? [],
]);
