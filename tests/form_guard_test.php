<?php
/**
 * Unit tests for the public-form protections in api/_lib.php and
 * api/_email_check.php. Uses an in-memory SQLite copy of the two tables
 * involved and stubs every network call — no database server, no DNS, no
 * Cloudflare.
 *
 *   php tests/form_guard_test.php
 */
require __DIR__ . '/_harness.php';

define('RATE_LIMIT_SALT', 'test-salt');
require __DIR__ . '/../api/_lib.php';
require __DIR__ . '/../api/_email_check.php';

function fresh_db(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('CREATE TABLE rate_limits (id INTEGER PRIMARY KEY, bucket TEXT NOT NULL, identifier_hash TEXT NOT NULL,
                window_start TEXT NOT NULL, count INTEGER NOT NULL DEFAULT 1, UNIQUE (bucket, identifier_hash, window_start))');
    $pdo->exec('CREATE TABLE email_suppressions (id INTEGER PRIMARY KEY, email_lower TEXT NOT NULL UNIQUE, reason TEXT NOT NULL,
                source TEXT, created_at TEXT)');
    return $pdo;
}

/** Stub Turnstile: the token "good" passes, anything else fails. Records each call. */
$GLOBALS['turnstile_calls'] = 0;
$GLOBALS['hd_form_guard_hooks'] = [
    'turnstile_http' => function (array $fields) {
        $GLOBALS['turnstile_calls']++;
        return json_encode(['success' => $fields['response'] === 'good']);
    },
];

$mailOnly = fn (string $domain) => true;

// --- 1. Turnstile ---------------------------------------------------------

test('turnstile: skipped with no secret configured (code can deploy before keys)', function () {
    putenv('TURNSTILE_SECRET_KEY');
    assert_true(turnstile_verify(null, '203.0.113.1'));
});

test('turnstile: missing token is rejected once a secret is set', function () {
    putenv('TURNSTILE_SECRET_KEY=test-secret');
    $before = $GLOBALS['turnstile_calls'];
    assert_same(false, turnstile_verify(null, '203.0.113.1'));
    assert_same(false, turnstile_verify('', '203.0.113.1'));
    assert_same($before, $GLOBALS['turnstile_calls'], 'no call to Cloudflare for an empty token');
});

test('turnstile: bad token is rejected', function () {
    putenv('TURNSTILE_SECRET_KEY=test-secret');
    assert_same(false, turnstile_verify('forged', '203.0.113.1'));
});

test('turnstile: network failure counts as a failed check', function () {
    putenv('TURNSTILE_SECRET_KEY=test-secret');
    $saved = $GLOBALS['hd_form_guard_hooks']['turnstile_http'];
    $GLOBALS['hd_form_guard_hooks']['turnstile_http'] = fn () => null;
    assert_same(false, turnstile_verify('good', '203.0.113.1'));
    $GLOBALS['hd_form_guard_hooks']['turnstile_http'] = $saved;
});

test('turnstile: good token passes', function () {
    putenv('TURNSTILE_SECRET_KEY=test-secret');
    assert_true(turnstile_verify('good', '203.0.113.1'));
    putenv('TURNSTILE_SECRET_KEY');
});

// --- 2. One email per address per day ------------------------------------

test('repeat: second send to the same address within 24h is refused', function () {
    $pdo = fresh_db();
    $t = 1_800_000_000;
    assert_same('ok', form_send_reserve($pdo, 'signin', 'ada@example.com', 30, $t));
    assert_same('repeat', form_send_reserve($pdo, 'signin', 'ada@example.com', 30, $t + 60));
    assert_same('repeat', form_send_reserve($pdo, 'signin', 'ADA@Example.com ', 30, $t + 86000), 'case/space-insensitive');
});

test('repeat: same address may be emailed again after 24h', function () {
    $pdo = fresh_db();
    $t = 1_800_000_000;
    assert_same('ok', form_send_reserve($pdo, 'signin', 'ada@example.com', 30, $t));
    assert_same('ok', form_send_reserve($pdo, 'signin', 'ada@example.com', 30, $t + 86401));
});

test('repeat: forms are tracked separately', function () {
    $pdo = fresh_db();
    $t = 1_800_000_000;
    assert_same('ok', form_send_reserve($pdo, 'signin', 'ada@example.com', 30, $t));
    assert_same('ok', form_send_reserve($pdo, 'lead', 'ada@example.com', 30, $t));
});

test('repeat: no address is stored in clear text', function () {
    $pdo = fresh_db();
    form_send_reserve($pdo, 'lead', 'ada@example.com', 30, 1_800_000_000);
    $row = $pdo->query('SELECT * FROM rate_limits')->fetch();
    assert_same(false, stripos(json_encode($row), 'ada'), 'address must be hashed');
});

// --- 3. Site-wide hourly cap ---------------------------------------------

test('cap: the 31st different address in an hour is refused', function () {
    $pdo = fresh_db();
    $t = 1_800_000_000;
    for ($i = 1; $i <= 30; $i++) {
        assert_same('ok', form_send_reserve($pdo, 'signin', "user$i@example.com", 30, $t + $i), "send $i");
    }
    assert_same('cap', form_send_reserve($pdo, 'signin', 'user31@example.com', 30, $t + 31));
    assert_same(30, (int) $pdo->query('SELECT count(*) FROM rate_limits')->fetchColumn(), 'nothing stored when over cap');
});

test('cap: rolling hour frees up once older sends age out', function () {
    $pdo = fresh_db();
    $t = 1_800_000_000;
    for ($i = 1; $i <= 30; $i++) form_send_reserve($pdo, 'lead', "user$i@example.com", 30, $t);
    assert_same('cap', form_send_reserve($pdo, 'lead', 'late@example.com', 30, $t + 3599));
    assert_same('ok', form_send_reserve($pdo, 'lead', 'late@example.com', 30, $t + 3601));
});

test('cap: default is 30 and FORM_HOURLY_CAP overrides it', function () {
    putenv('FORM_HOURLY_CAP');
    assert_same(30, form_hourly_cap());
    putenv('FORM_HOURLY_CAP=5');
    assert_same(5, form_hourly_cap());
    putenv('FORM_HOURLY_CAP=nonsense');
    assert_same(30, form_hourly_cap());
    putenv('FORM_HOURLY_CAP');
});

// --- 4. Address check ----------------------------------------------------

test('address: bad syntax is refused', function () use ($mailOnly) {
    foreach (['', 'not-an-email', 'a@b', 'a@[127.0.0.1]', 'a@@example.com', str_repeat('a', 250) . '@example.com'] as $bad) {
        assert_same('syntax', email_address_check($bad, $mailOnly), "for '$bad'");
    }
});

test('address: disposable domains (and their subdomains) are refused', function () use ($mailOnly) {
    assert_same('disposable', email_address_check('x@mailinator.com', $mailOnly));
    assert_same('disposable', email_address_check('x@eu.Mailinator.com', $mailOnly));
});

test('address: domain with no mail DNS is refused', function () {
    assert_same('dns', email_address_check('x@no-mail.example', fn () => false));
});

test('address: DNS error means do not send', function () {
    assert_same('dns', email_address_check('x@flaky.example', fn () => null));
});

test('address: normal address passes', function () use ($mailOnly) {
    assert_same('ok', email_address_check('ada.lovelace+homes@example.com', $mailOnly));
});

// --- 5. Unsubscribes / bounces -------------------------------------------

test('suppression: unsubscribed or bounced address is refused, case-insensitively', function () {
    $pdo = fresh_db();
    $pdo->exec("INSERT INTO email_suppressions (email_lower, reason) VALUES ('gone@example.com', 'unsubscribe'), ('dead@example.com', 'bounce')");
    assert_true(email_is_suppressed($pdo, 'Gone@Example.com'));
    assert_true(email_is_suppressed($pdo, ' dead@example.com'));
    assert_same(false, email_is_suppressed($pdo, 'fine@example.com'));
});

test_summary();
