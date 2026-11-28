<?php
// Logging out of a stateless API.
//
// There is no session to destroy on the server — the token is what proves
// identity, and the client discards it. What this endpoint still does is
// save the cart, so it comes back at the next login.
//
// The honest limitation, worth saying out loud rather than hiding: a token
// already issued stays valid until it expires. Revoking one before then needs
// a denylist of token ids, which is state — and state is the thing stateless
// auth is trading away. Short lifetimes (2 hours here) are the usual
// compromise.

require_once __DIR__ . '/bootstrap.php';

$userId = currentUserId();

if ($userId && !empty($_SESSION['cart'])) {
    $cartJson = json_encode($_SESSION['cart']);
    $stmt = $conn->prepare(
        'INSERT INTO user_carts (user_id, cart_data) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE cart_data = VALUES(cart_data)'
    );
    $stmt->bind_param('is', $userId, $cartJson);
    $stmt->execute();
    $stmt->close();
}

// Clear the guest-cart scratch space so the next person on this browser does
// not inherit the last one's basket.
$_SESSION['cart'] = [];

respond(['success' => true]);
