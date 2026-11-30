<?php
// Sending mail over SMTP, written out rather than pulled from a library.
//
// SMTP is a line protocol: you open a socket, the server greets you, and the
// two of you exchange plain-text commands and three-digit reply codes until
// the message is handed over. Every step below is one of those exchanges, and
// the whole conversation can be read top to bottom.
//
// The reason to write it by hand here is the same as for the JWT verifier:
// a library would work, but this is a course about how systems talk to each
// other, and this file is that conversation with nothing hiding it.
//
// Reply codes that matter:
//   220  the server is ready (greeting, and again after STARTTLS)
//   250  the last command succeeded
//   334  the server wants the next piece of the login
//   235  authentication accepted
//   354  go ahead and send the message body
//   5xx  refused

require_once __DIR__ . '/config.php';

const SMTP_TIMEOUT_SECONDS = 20;
const SMTP_CRLF = "\r\n";

function smtp_config(): array {
    global $smtp_config;

    $defaults = [
        'enabled' => false,
        'host' => 'smtp.gmail.com',
        'port' => 587,
        'username' => '',
        'password' => '',
        'from_email' => '',
        'from_name' => 'Craveh',
    ];

    $config = array_replace($defaults, is_array($smtp_config ?? null) ? $smtp_config : []);

    // Half-configured is the same as off: better a notification written to the
    // log than a worker that stalls on a socket to nowhere.
    if ($config['username'] === '' || $config['password'] === '') {
        $config['enabled'] = false;
    }
    if ($config['from_email'] === '') {
        $config['from_email'] = $config['username'];
    }
    return $config;
}

function smtp_enabled(): bool {
    return smtp_config()['enabled'] === true;
}

/**
 * Read one reply. SMTP allows a multi-line reply, where every line but the
 * last has a hyphen after the code ("250-STARTTLS", then "250 HELP"), so
 * keep reading until a line has a space in that position.
 */
function smtp_read($socket): array {
    $lines = [];
    while (($line = fgets($socket, 515)) !== false) {
        $lines[] = rtrim($line, "\r\n");
        // A reply line is "NNN<space>text" when it is the last one.
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    $last = end($lines) ?: '';
    return [
        'code' => (int) substr($last, 0, 3),
        'text' => implode(' | ', $lines),
    ];
}

/** Send one command and require a particular reply code. */
function smtp_command($socket, ?string $command, int $expected, string $step): array {
    if ($command !== null) {
        fwrite($socket, $command . SMTP_CRLF);
    }
    $reply = smtp_read($socket);
    if ($reply['code'] !== $expected) {
        return ['ok' => false, 'error' => "$step failed: {$reply['text']}"];
    }
    return ['ok' => true, 'reply' => $reply];
}

/**
 * Send one plain-text message.
 * Returns ['ok' => bool, 'error' => ?string] and never throws — the worker
 * records a failure, it does not crash on one.
 */
function smtp_send(string $toEmail, string $toName, string $subject, string $body): array {
    $config = smtp_config();
    if (!$config['enabled']) {
        return ['ok' => false, 'error' => 'SMTP is not configured'];
    }

    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client(
        'tcp://' . $config['host'] . ':' . $config['port'],
        $errno,
        $errstr,
        SMTP_TIMEOUT_SECONDS
    );
    if (!$socket) {
        return ['ok' => false, 'error' => "Could not reach {$config['host']}:{$config['port']} ($errstr)"];
    }
    stream_set_timeout($socket, SMTP_TIMEOUT_SECONDS);

    try {
        // The client's name in EHLO is a formality on a submission port, but
        // it must be syntactically valid.
        $helo = 'EHLO craveh.local';

        $steps = [
            [null, 220, 'Greeting'],
            [$helo, 250, 'EHLO'],
            // Port 587 starts in the clear and is upgraded. Without this the
            // password would cross the network readable.
            ['STARTTLS', 220, 'STARTTLS'],
        ];
        foreach ($steps as [$command, $expected, $step]) {
            $result = smtp_command($socket, $command, $expected, $step);
            if (!$result['ok']) {
                fclose($socket);
                return $result;
            }
        }

        if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($socket);
            return ['ok' => false, 'error' => 'TLS negotiation failed (is the openssl extension enabled?)'];
        }

        // Everything agreed before the upgrade is discarded, so greet again.
        $afterTls = [
            [$helo, 250, 'EHLO after STARTTLS'],
            ['AUTH LOGIN', 334, 'AUTH LOGIN'],
            [base64_encode($config['username']), 334, 'Username'],
            [base64_encode($config['password']), 235, 'Password'],
            ['MAIL FROM:<' . $config['from_email'] . '>', 250, 'MAIL FROM'],
            ['RCPT TO:<' . $toEmail . '>', 250, 'RCPT TO'],
            ['DATA', 354, 'DATA'],
        ];
        foreach ($afterTls as [$command, $expected, $step]) {
            $result = smtp_command($socket, $command, $expected, $step);
            if (!$result['ok']) {
                fclose($socket);
                return $result;
            }
        }

        $message = smtp_build_message($config, $toEmail, $toName, $subject, $body);
        fwrite($socket, $message . SMTP_CRLF . '.' . SMTP_CRLF);

        $result = smtp_command($socket, null, 250, 'Message body');
        if (!$result['ok']) {
            fclose($socket);
            return $result;
        }

        fwrite($socket, 'QUIT' . SMTP_CRLF);
        fclose($socket);

        return ['ok' => true, 'error' => null];
    } catch (Throwable $e) {
        if (is_resource($socket)) {
            fclose($socket);
        }
        return ['ok' => false, 'error' => 'SMTP error: ' . $e->getMessage()];
    }
}

function smtp_build_message(array $config, string $toEmail, string $toName, string $subject, string $body): string {
    $headers = [
        'From: ' . smtp_address($config['from_name'], $config['from_email']),
        'To: ' . smtp_address($toName, $toEmail),
        'Subject: ' . smtp_encode_header($subject),
        'Date: ' . date('r'),
        // A Message-ID makes a mail traceable, and its absence is one of the
        // things spam filters count against a sender.
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@craveh.local>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ];

    // Every line break on the wire is CRLF, and a line that begins with a dot
    // has to be doubled: a lone "." on its own line is how the body ends, so
    // an unescaped one would truncate the message there.
    $lines = preg_split('/\r\n|\r|\n/', $body);
    $escaped = array_map(static fn($line) => str_starts_with($line, '.') ? '.' . $line : $line, $lines);

    return implode(SMTP_CRLF, $headers) . SMTP_CRLF . SMTP_CRLF . implode(SMTP_CRLF, $escaped);
}

function smtp_address(string $name, string $email): string {
    $name = trim(str_replace(['"', "\r", "\n"], '', $name));
    return $name === '' ? "<$email>" : '"' . $name . '" <' . $email . '>';
}

/** Headers are ASCII; anything else travels base64-encoded (RFC 2047). */
function smtp_encode_header(string $value): string {
    $value = str_replace(["\r", "\n"], '', $value);
    return preg_match('/[\x80-\xFF]/', $value)
        ? '=?UTF-8?B?' . base64_encode($value) . '?='
        : $value;
}
