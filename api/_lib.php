<?php
/**
 * Sends a JSON response with the given status code and exits. Defaults to
 * Cache-Control: no-store, since most endpoints return session-specific or
 * otherwise dynamic data — callers that want the public estates listing's
 * 5-minute cache set their own Cache-Control header before calling this.
 */
function json_response($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    $hasCacheControl = false;
    foreach (headers_list() as $header) {
        if (stripos($header, 'Cache-Control:') === 0) { $hasCacheControl = true; break; }
    }
    if (!$hasCacheControl) {
        header('Cache-Control: no-store');
    }
    echo json_encode($data);
    exit;
}

/** Truncates and coerces to string so a payload can't blow up a query or log. */
function clean_string($value, int $maxLen = 120): ?string {
    if (!is_string($value) && !is_numeric($value)) return null;
    return mb_substr((string) $value, 0, $maxLen);
}

/**
 * Returns {id, email, is_admin} for the current hd_session cookie, or null
 * if there isn't one / it's expired / revoked. Callers must require_once
 * _db.php themselves first (same convention as every other endpoint).
 */
function require_user(): ?array {
    if (empty($_COOKIE['hd_session'])) return null;

    $tokenHash = hash('sha256', $_COOKIE['hd_session']);
    $stmt = db()->prepare(
        'SELECT u.id, u.email, u.is_admin FROM sessions s
         JOIN users u ON u.id = s.user_id
         WHERE s.session_token_hash = :hash AND s.revoked_at IS NULL AND s.expires_at > now()'
    );
    $stmt->execute([':hash' => $tokenHash]);
    $user = $stmt->fetch();
    if (!$user) return null;

    // Touch last_seen_at at most once an hour rather than on every request.
    db()->prepare(
        "UPDATE sessions SET last_seen_at = now()
         WHERE session_token_hash = :hash AND last_seen_at < now() - interval '1 hour'"
    )->execute([':hash' => $tokenHash]);

    $user['is_admin'] = (bool) $user['is_admin'];
    return $user;
}

/** Same as require_user(), but 403s (and exits) if there's no admin session. */
function require_admin(): array {
    $user = require_user();
    if (!$user || !$user['is_admin']) {
        json_response(['error' => 'forbidden'], 403);
    }
    return $user;
}

/** Double-submit CSRF check: the header must match the readable hd_csrf cookie. 403s and exits on mismatch. */
function check_csrf(): void {
    $cookie = $_COOKIE['hd_csrf'] ?? '';
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($cookie === '' || $header === '' || !hash_equals($cookie, $header)) {
        json_response(['error' => 'csrf check failed'], 403);
    }
}

/** SHA-256 of the client IP, salted so raw IPs are never stored (matches the analytics privacy stance). */
function hash_ip(string $ip): string {
    return hash('sha256', RATE_LIMIT_SALT . '|' . $ip);
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/**
 * Fixed-window rate limiter backed by the rate_limits table. Returns true
 * if this request is still within the allowed count for the current
 * window, false if the caller should be rejected/ignored. $identifier is
 * hashed internally, so pass the raw IP/email — never a pre-hashed value.
 */
function rate_limit_check(string $bucket, string $identifier, int $maxPerWindow, int $windowSeconds): bool {
    $identifierHash = hash('sha256', RATE_LIMIT_SALT . '|' . strtolower($identifier));
    $windowStartTs = intdiv(time(), $windowSeconds) * $windowSeconds;
    $windowStart = gmdate('Y-m-d H:i:s', $windowStartTs);

    $stmt = db()->prepare(
        'INSERT INTO rate_limits (bucket, identifier_hash, window_start, count)
         VALUES (:bucket, :idh, :ws, 1)
         ON CONFLICT (bucket, identifier_hash, window_start)
         DO UPDATE SET count = rate_limits.count + 1
         RETURNING count'
    );
    $stmt->execute([':bucket' => $bucket, ':idh' => $identifierHash, ':ws' => $windowStart]);
    $row = $stmt->fetch();
    return ((int) $row['count']) <= $maxPerWindow;
}

// ---------------------------------------------------------------------
// Public-form abuse protection (sign-in link + finance lead forms).
//
// Every public form that emails a stranger-typed address goes through:
//   1. turnstile_verify()        — Cloudflare Turnstile, server-side
//   2. email_address_check()     — syntax / disposable / MX (_email_check.php)
//   3. email_is_suppressed()     — unsubscribe / bounce / do-not-contact list
//   4. form_send_reserve()       — one email per address per 24h, plus a
//                                  site-wide rolling hourly cap per form
// Any failure means: store nothing, send nothing, and give the visitor the
// same neutral answer a real visitor gets.
//
// Tests can replace the network calls through $GLOBALS['hd_form_guard_hooks']
// ('turnstile_http', 'dns'); production never sets it.
// ---------------------------------------------------------------------

/** Default site-wide sends per form per rolling hour. Override with FORM_HOURLY_CAP in config.php. */
const FORM_HOURLY_CAP_DEFAULT = 30;

/** How long one address is left alone after a form emails it. */
const FORM_REPEAT_WINDOW_SECONDS = 86400;

/** Logs one line; never pass an email address, token or key in here. */
function form_guard_log(string $message): void {
    error_log('[form-guard] ' . $message);
}

/** Reads a setting from config.php (define) first, then the process environment. Empty string if unset. */
function form_guard_setting(string $name): string {
    if (defined($name)) return trim((string) constant($name));
    $env = getenv($name);
    return $env === false ? '' : trim($env);
}

/** Public Turnstile site key for the page, or '' when not configured (widget then isn't shown). */
function turnstile_site_key(): string {
    return form_guard_setting('TURNSTILE_SITE_KEY');
}

/** Site-wide hourly cap for a form (same cap for every form unless FORM_HOURLY_CAP is set). */
function form_hourly_cap(): int {
    $value = form_guard_setting('FORM_HOURLY_CAP');
    $cap = ctype_digit($value) ? (int) $value : FORM_HOURLY_CAP_DEFAULT;
    return $cap > 0 ? $cap : FORM_HOURLY_CAP_DEFAULT;
}

/**
 * Verifies a Turnstile token with Cloudflare. Returns true only if
 * Cloudflare says success. If TURNSTILE_SECRET_KEY isn't configured yet,
 * the check is skipped (returns true) with one warning logged per PHP
 * process, so this code can deploy before the keys are added.
 */
function turnstile_verify($token, string $remoteIp): bool {
    static $warned = false;
    $secret = form_guard_setting('TURNSTILE_SECRET_KEY');
    if ($secret === '') {
        if (!$warned) {
            form_guard_log('TURNSTILE_SECRET_KEY not configured; Turnstile check skipped');
            $warned = true;
        }
        return true;
    }
    if (!is_string($token) || $token === '' || strlen($token) > 2048) {
        return false;
    }

    $fields = ['secret' => $secret, 'response' => $token, 'remoteip' => $remoteIp];
    $hook = $GLOBALS['hd_form_guard_hooks']['turnstile_http'] ?? null;
    $raw = is_callable($hook) ? $hook($fields) : turnstile_http_post($fields);
    if (!is_string($raw)) return false;

    $data = json_decode($raw, true);
    return is_array($data) && ($data['success'] ?? false) === true;
}

/** POSTs to Cloudflare's siteverify endpoint. Returns the body, or null on any network error. */
function turnstile_http_post(array $fields): ?string {
    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    $payload = http_build_query($fields);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ($body !== false && $status === 200) ? $body : null;
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $payload,
        'timeout' => 5,
    ]]);
    $body = @file_get_contents($url, false, $context);
    return $body === false ? null : $body;
}

/** True if the address unsubscribed, bounced, complained or is marked do-not-contact. */
function email_is_suppressed(PDO $pdo, string $email): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM email_suppressions WHERE email_lower = :e');
    $stmt->execute([':e' => strtolower(trim($email))]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Claims the right to send one email from $form to $address. Returns:
 *   'ok'     — slot recorded; the caller may send now
 *   'repeat' — this form already emailed this address in the last 24h
 *   'cap'    — this form hit its site-wide hourly cap
 *
 * Uses the existing rate_limits table: each send is one row in bucket
 * "<form>_sent" keyed by the salted hash of the lowercased address, with
 * window_start holding the send time. The slot is claimed before sending,
 * so a failed SMTP attempt still counts — a repeat submit never resends.
 */
function form_send_reserve(PDO $pdo, string $form, string $address, int $hourlyCap, ?int $now = null): string {
    $now = $now ?? time();
    $bucket = $form . '_sent';
    $addressHash = hash('sha256', RATE_LIMIT_SALT . '|' . strtolower(trim($address)));
    $fmt = 'Y-m-d H:i:sP';

    $ownTxn = !$pdo->inTransaction();
    if ($ownTxn) $pdo->beginTransaction();
    try {
        // Serialise sends per form so concurrent bot requests can't all
        // slip under the hourly cap at once.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:k))')->execute([':k' => 'form_send:' . $form]);
        }

        $repeat = $pdo->prepare(
            'SELECT 1 FROM rate_limits WHERE bucket = :b AND identifier_hash = :h AND window_start > :since'
        );
        $repeat->execute([':b' => $bucket, ':h' => $addressHash, ':since' => gmdate($fmt, $now - FORM_REPEAT_WINDOW_SECONDS)]);
        if ($repeat->fetchColumn()) {
            if ($ownTxn) $pdo->commit();
            return 'repeat';
        }

        $count = $pdo->prepare('SELECT count(*) FROM rate_limits WHERE bucket = :b AND window_start > :since');
        $count->execute([':b' => $bucket, ':since' => gmdate($fmt, $now - 3600)]);
        if ((int) $count->fetchColumn() >= $hourlyCap) {
            if ($ownTxn) $pdo->commit();
            form_guard_log($form . ' hourly cap of ' . $hourlyCap . ' reached; send skipped');
            return 'cap';
        }

        $pdo->prepare(
            'INSERT INTO rate_limits (bucket, identifier_hash, window_start, count) VALUES (:b, :h, :ws, 1)'
        )->execute([':b' => $bucket, ':h' => $addressHash, ':ws' => gmdate($fmt, $now)]);
        if ($ownTxn) $pdo->commit();
        return 'ok';
    } catch (Throwable $e) {
        if ($ownTxn && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
