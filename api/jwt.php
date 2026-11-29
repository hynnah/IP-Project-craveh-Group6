<?php
// JSON Web Tokens, HS256, written out rather than pulled from a library.
//
// A JWT is three base64url parts joined by dots: header.payload.signature.
// The first two are NOT encrypted — anyone can read the payload. What the
// signature guarantees is that nobody has CHANGED it. So a token may carry a
// user id and a role, but never a secret.
//
// The point of tokens here is that the server keeps no session state: every
// request carries its own proof of identity, which is what lets the same API
// serve the browser, Postman and any other client identically.

const JWT_ALGORITHM = 'HS256';
const JWT_ISSUER = 'craveh-api';
const JWT_LIFETIME_SECONDS = 7200; // 2 hours

// base64url: standard base64 with URL-unsafe characters swapped and the
// padding dropped, so a token can travel in a header or a query string.
function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64url_decode(string $data): string|false {
    return base64_decode(strtr($data, '-_', '+/'));
}

/**
 * The signing key.
 *
 * Read from config.php if present. Otherwise a random key is generated once
 * and kept in api/.jwt_secret (gitignored), so every install has a key of its
 * own. A shared default committed to the repository would mean anyone with
 * the source could mint valid tokens for anyone's install.
 */
function jwt_secret(): string {
    global $jwt_config;

    $configured = $jwt_config['secret'] ?? '';
    if (is_string($configured) && strlen($configured) >= 32 && !str_starts_with($configured, 'CHANGE_ME')) {
        return $configured;
    }

    $path = __DIR__ . '/.jwt_secret';
    if (is_readable($path)) {
        $secret = trim((string) file_get_contents($path));
        if (strlen($secret) >= 32) {
            return $secret;
        }
    }

    $secret = bin2hex(random_bytes(32));
    file_put_contents($path, $secret, LOCK_EX);
    @chmod($path, 0600);
    return $secret;
}

/** Sign a payload and return the token string. */
function jwt_issue(array $claims): string {
    $now = time();
    $payload = array_merge($claims, [
        'iss' => JWT_ISSUER,
        'iat' => $now,
        'exp' => $now + JWT_LIFETIME_SECONDS,
    ]);

    $header = base64url_encode(json_encode(['alg' => JWT_ALGORITHM, 'typ' => 'JWT']));
    $body = base64url_encode(json_encode($payload));
    $signature = base64url_encode(hash_hmac('sha256', "$header.$body", jwt_secret(), true));

    return "$header.$body.$signature";
}

/**
 * Verify a token and return its claims, or null if it is not acceptable.
 * Every failure returns null — the caller is never told which check failed,
 * because that is free information for anyone probing the endpoint.
 */
function jwt_verify(?string $token): ?array {
    if (!$token || substr_count($token, '.') !== 2) {
        return null;
    }
    [$header64, $body64, $signature64] = explode('.', $token);

    $header = json_decode((string) base64url_decode($header64), true);
    $payload = json_decode((string) base64url_decode($body64), true);
    if (!is_array($header) || !is_array($payload)) {
        return null;
    }

    // Check the algorithm the header ASKS for against the one we accept.
    // Skipping this is the classic JWT vulnerability: a token whose header
    // says {"alg":"none"} gets trusted with no signature at all.
    if (($header['alg'] ?? '') !== JWT_ALGORITHM) {
        return null;
    }

    $expected = base64url_encode(hash_hmac('sha256', "$header64.$body64", jwt_secret(), true));
    // Constant-time comparison: a byte-by-byte one leaks, through its timing,
    // how much of a forged signature was correct.
    if (!hash_equals($expected, $signature64)) {
        return null;
    }

    if (($payload['iss'] ?? '') !== JWT_ISSUER) {
        return null;
    }
    if (!isset($payload['exp']) || time() >= (int) $payload['exp']) {
        return null;
    }

    return $payload;
}

/** Pull the token out of the Authorization header, if there is one. */
function jwt_from_request(): ?string {
    $header = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? '';

    // Some Apache configurations strip Authorization before PHP sees it.
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() ?: [] as $key => $value) {
            if (strcasecmp($key, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }

    if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
        return $matches[1];
    }
    return null;
}
