<?php
require_once __DIR__ . '/bootstrap.php';

$input = readJsonBody();
$email = trim($input['email'] ?? '');
$password = $input['password'] ?? '';

if ($email === '' || $password === '') {
    fail('Email and password are required', 400);
}

$stmt = $conn->prepare('SELECT id, email, name, phone, delivery_address, password_hash, created_at FROM users WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

// An account created through Google has no local password. Say so plainly
// instead of "invalid email or password", which would send the customer off
// trying to remember a password that never existed.
if ($user && $user['password_hash'] === null) {
    fail('This account signs in with Google. Use the Sign in with Google button.', 409);
}

if (!$user || !password_verify($password, $user['password_hash'])) {
    fail('Invalid email or password', 401);
}
unset($user['password_hash']);
$user = decodeUserAddress($user);

$cart = restoreCartFor((int) $user['id']);

// The password was only ever needed to get here. From now on the client
// identifies itself with the token, and the server stores nothing about it.
respond(array_merge(
    ['success' => true, 'user' => $user, 'cart' => $cart],
    issueTokenFor((int) $user['id'], $user['email'])
));
