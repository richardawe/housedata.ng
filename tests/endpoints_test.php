<?php
/**
 * End-to-end tests for api/auth.php (sign-in link) and api/leads.php
 * (finance lead form). Spins up a throwaway local Postgres cluster and
 * PHP's built-in web server in a temp folder, applies db/migrations, and
 * swaps the mailer for a stub that writes to a log file — so nothing is
 * ever really emailed, and no live database or setting is touched.
 *
 * Skips itself if no local Postgres binaries (initdb/pg_ctl) are found.
 *
 *   php tests/endpoints_test.php
 */
require __DIR__ . '/_harness.php';

$repo = realpath(__DIR__ . '/..');

// ---------------------------------------------------------------------
// Setup
// ---------------------------------------------------------------------

function find_pg_bin(): ?string {
    $candidates = [];
    $out = @shell_exec('pg_config --bindir 2>/dev/null');
    if ($out) $candidates[] = trim($out);
    foreach (glob('/usr/lib/postgresql/*/bin') ?: [] as $dir) $candidates[] = $dir;
    foreach ($candidates as $dir) {
        if (is_executable("$dir/initdb") && is_executable("$dir/pg_ctl")) return $dir;
    }
    return null;
}

function free_port(): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function run(string $cmd): string {
    exec($cmd . ' 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException("command failed ($code): $cmd\n" . implode("\n", $out));
    return implode("\n", $out);
}

$pgBin = find_pg_bin();
if (!$pgBin) {
    test('end-to-end endpoint tests', function () { throw new SkipTest('no local Postgres (initdb/pg_ctl) found'); });
    test_summary();
}

$tmp = sys_get_temp_dir() . '/hd-e2e-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$asPg = '';
if (function_exists('posix_getuid') && posix_getuid() === 0) {
    // initdb refuses to run as root; use the postgres system account.
    run('chown -R postgres ' . escapeshellarg($tmp));
    $asPg = 'runuser -u postgres -- ';
}
$pgData = "$tmp/pgdata";
$pgSock = $tmp;
$pgPort = free_port();
$webPort = free_port();
$server = null;

register_shutdown_function(function () use (&$server, $asPg, $pgBin, $pgData, $tmp) {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    @exec($asPg . escapeshellarg("$pgBin/pg_ctl") . ' -D ' . escapeshellarg($pgData) . ' -m immediate stop 2>&1');
    @exec('rm -rf ' . escapeshellarg($tmp));
});

run($asPg . escapeshellarg("$pgBin/initdb") . ' -A trust -U hd -D ' . escapeshellarg($pgData));
run($asPg . escapeshellarg("$pgBin/pg_ctl") . ' -D ' . escapeshellarg($pgData) . ' -w -l ' . escapeshellarg("$tmp/pg.log")
    . ' -o ' . escapeshellarg("-p $pgPort -k $pgSock -c listen_addresses=''") . ' start');
$psql = escapeshellarg("$pgBin/psql") . " -X -q -v ON_ERROR_STOP=1 -h " . escapeshellarg($pgSock) . " -p $pgPort -U hd";
run("$psql -d postgres -c 'CREATE DATABASE hd'");
foreach (glob("$repo/db/migrations/*.sql") as $migration) {
    run("$psql -d hd -f " . escapeshellarg($migration));
}

$pdo = new PDO("pgsql:host=$pgSock;port=$pgPort;dbname=hd", 'hd', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

// Site copy: the real api/ files, plus a test-only config.php and a stub mailer.
$site = "$tmp/site";
mkdir("$site/api", 0777, true);
foreach (glob("$repo/api/*.php") as $file) copy($file, "$site/api/" . basename($file));
$mailLog = "$tmp/mail.log";
file_put_contents("$site/api/mailer.php", '<?php
require_once __DIR__ . "/config.php";
function send_mail(string $to, string $subject, string $bodyHtml): bool {
    file_put_contents(' . var_export($mailLog, true) . ', json_encode(["to" => $to, "subject" => $subject, "body" => $bodyHtml]) . "\n", FILE_APPEND);
    return true;
}
');
file_put_contents("$site/api/config.php", '<?php
define("DB_HOST", ' . var_export($pgSock, true) . ');
define("DB_PORT", "' . $pgPort . '");
define("DB_NAME", "hd");
define("DB_USER", "hd");
define("DB_PASS", "");
define("RATE_LIMIT_SALT", "e2e-salt");
define("SESSION_COOKIE_SECURE", false);
define("TURNSTILE_SITE_KEY", "site-key-for-tests");
define("TURNSTILE_SECRET_KEY", "secret-for-tests");
// Lets a test pretend to come from many IPs (a rotating bot network).
if (!empty($_SERVER["HTTP_X_TEST_IP"])) $_SERVER["REMOTE_ADDR"] = $_SERVER["HTTP_X_TEST_IP"];
$GLOBALS["hd_form_guard_hooks"] = [
    // Stub Cloudflare: only the token "good" passes.
    "turnstile_http" => fn (array $f) => json_encode(["success" => $f["response"] === "good"]),
    // Stub DNS: *.invalid has no mail DNS, dnserror.test errors, anything else has MX.
    "dns" => fn (string $d) => str_ends_with($d, ".invalid") ? false : ($d === "dnserror.test" ? null : true),
];
');

$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$webPort", '-t', $site],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/web.log", 'a'], 2 => ['file', "$tmp/web.log", 'a']], $pipes);
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $webPort)) break;
    usleep(100000);
}

// ---------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------

$cookieJar = "$tmp/cookies.txt";

function http(string $method, string $path, ?array $json = null, string $ip = '198.51.100.1'): array {
    global $webPort, $cookieJar;
    $ch = curl_init("http://127.0.0.1:$webPort$path");
    $headers = ['X-Test-IP: ' . $ip];
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    $csrf = csrf_cookie();
    if ($csrf) $headers[] = 'X-CSRF-Token: ' . $csrf;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEFILE => $cookieJar,
        CURLOPT_COOKIEJAR => $cookieJar,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $body];
}

function csrf_cookie(): string {
    global $cookieJar;
    if (!is_file($cookieJar)) return '';
    foreach (file($cookieJar) as $line) {
        $parts = explode("\t", trim($line));
        if (count($parts) === 7 && $parts[5] === 'hd_csrf') return $parts[6];
    }
    return '';
}

function mails(): array {
    global $mailLog;
    if (!is_file($mailLog)) return [];
    return array_map(fn ($l) => json_decode($l, true), file($mailLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
}

function count_rows(string $sql): int {
    global $pdo;
    return (int) $pdo->query($sql)->fetchColumn();
}

function reset_state(): void {
    global $pdo, $mailLog;
    $pdo->exec('TRUNCATE rate_limits, magic_link_tokens, sessions, users, leads, email_suppressions RESTART IDENTITY CASCADE');
    @unlink($mailLog);
}

function signin(string $email, ?string $token = 'good', string $ip = '198.51.100.1'): array {
    $payload = ['email' => $email, 'redirectTo' => '/'];
    if ($token !== null) $payload['turnstileToken'] = $token;
    return http('POST', '/api/auth.php?action=request', $payload, $ip);
}

$financierId = (int) $pdo->query("INSERT INTO financiers (name, contact_email) VALUES ('Test Lender', 'loans@lender.example') RETURNING id")->fetchColumn();

function lead(string $email, ?string $token = 'good', string $ip = '198.51.100.1'): array {
    global $financierId;
    $payload = [
        'financierId' => $financierId, 'applicantName' => 'Ada Applicant', 'applicantEmail' => $email,
        'applicantPhone' => '+2348000000000', 'estateName' => 'Test Estate', 'company' => '',
    ];
    if ($token !== null) $payload['turnstileToken'] = $token;
    return http('POST', '/api/leads.php', $payload, $ip);
}

const NEUTRAL = '{"ok":true}';

http('GET', '/api/session.php'); // sets the hd_csrf cookie, as the real page does
if (csrf_cookie() === '') {
    test('end-to-end setup', function () { throw new Exception('local web server did not start or set hd_csrf'); });
    test_summary();
}

// ---------------------------------------------------------------------
// Sign-in link (api/auth.php)
// ---------------------------------------------------------------------

test('signin: form-config returns the public site key only', function () {
    $r = http('GET', '/api/auth.php?action=form-config');
    assert_same('{"turnstileSiteKey":"site-key-for-tests"}', $r['body']);
});

test('signin: POST with no Turnstile token sends nothing, stores nothing, neutral answer', function () {
    reset_state();
    $r = signin('nobody@example.com', null);
    assert_same(200, $r['status']);
    assert_same(NEUTRAL, $r['body']);
    assert_same(0, count(mails()));
    assert_same(0, count_rows('SELECT count(*) FROM magic_link_tokens'));
    assert_same(0, count_rows('SELECT count(*) FROM users'));
});

test('signin: POST with a bad Turnstile token sends nothing', function () {
    reset_state();
    assert_same(NEUTRAL, signin('nobody@example.com', 'forged')['body']);
    assert_same(0, count(mails()));
});

test('signin: normal request sends one email and creates NO account yet', function () {
    reset_state();
    $r = signin('New.Person@example.com');
    assert_same(NEUTRAL, $r['body']);
    $sent = mails();
    assert_same(1, count($sent));
    assert_same('New.Person@example.com', $sent[0]['to']);
    assert_same('Sign in to housedata.ng', $sent[0]['subject']);
    assert_same(0, count_rows('SELECT count(*) FROM users'), 'no users row until the link is completed');
    assert_same(1, count_rows('SELECT count(*) FROM magic_link_tokens WHERE user_id IS NULL AND email IS NOT NULL'));
});

test('signin: completing the link creates the account and signs in', function () {
    $sent = mails();
    preg_match('/token=([0-9a-f]{64})/', $sent[0]['body'] ?? '', $m);
    assert_true(isset($m[1]), 'link in email');
    $verify = http('GET', '/api/auth.php?action=verify&token=' . $m[1]);
    assert_same(200, $verify['status']);
    $complete = http('POST', '/api/auth.php?action=complete', ['token' => $m[1]]);
    assert_same(200, $complete['status']);
    assert_same(1, count_rows("SELECT count(*) FROM users WHERE email = 'New.Person@example.com'"));
    $session = json_decode(http('GET', '/api/session.php')['body'], true);
    assert_same(true, $session['loggedIn']);
    assert_same('New.Person@example.com', $session['email']);
    http('POST', '/api/auth.php?action=logout');
});

test('signin (R5): a used, unknown or missing link token redirects to /estates?login=error, not the homepage', function () {
    global $webPort;
    $location = function (string $path) use ($webPort): array {
        $ch = curl_init("http://127.0.0.1:$webPort$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
                                CURLOPT_HTTPHEADER => ['X-Test-IP: 198.51.100.1'], CURLOPT_TIMEOUT => 20]);
        $raw = (string) curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, preg_match('/^Location:\s*(\S+)/mi', $raw, $m) ? $m[1] : null];
    };
    preg_match('/token=([0-9a-f]{64})/', mails()[0]['body'] ?? '', $m);
    assert_true(isset($m[1]), 'the link completed above');
    assert_same([302, '/estates?login=error'], $location('/api/auth.php?action=verify&token=' . $m[1]), 'already used');
    assert_same([302, '/estates?login=error'], $location('/api/auth.php?action=verify&token=' . str_repeat('0', 64)), 'unknown');
    assert_same([302, '/estates?login=error'], $location('/api/auth.php?action=verify'), 'missing');
});

test('signin: second POST for the same address (new IP, any case) sends nothing', function () {
    assert_same(NEUTRAL, signin('new.person@EXAMPLE.com', 'good', '203.0.113.77')['body']);
    assert_same(1, count(mails()), 'still only the first email');
});

test('signin: existing account is reused on its next completed link (no duplicate user)', function () {
    global $pdo;
    $pdo->exec("DELETE FROM rate_limits"); // pretend a day has passed
    signin('new.person@example.com');
    $sent = mails();
    assert_same(2, count($sent));
    preg_match('/token=([0-9a-f]{64})/', $sent[1]['body'], $m);
    http('GET', '/api/auth.php?action=verify&token=' . $m[1]);
    assert_same(200, http('POST', '/api/auth.php?action=complete', ['token' => $m[1]])['status']);
    assert_same(1, count_rows('SELECT count(*) FROM users'));
    http('POST', '/api/auth.php?action=logout');
});

test('signin: invalid, disposable or DNS-error address sends nothing', function () {
    reset_state();
    foreach (['someone@nowhere.invalid', 'someone@mailinator.com', 'someone@dnserror.test'] as $addr) {
        assert_same(NEUTRAL, signin($addr)['body'], $addr);
    }
    assert_same(0, count(mails()));
    assert_same(0, count_rows('SELECT count(*) FROM magic_link_tokens'));
});

test('signin: unsubscribed / bounced address sends nothing', function () {
    global $pdo;
    reset_state();
    $pdo->exec("INSERT INTO email_suppressions (email_lower, reason) VALUES ('gone@example.com', 'unsubscribe')");
    assert_same(NEUTRAL, signin('Gone@example.com')['body']);
    assert_same(0, count(mails()));
});

test('signin: 31st POST in an hour from rotating IPs sends nothing', function () {
    reset_state();
    for ($i = 1; $i <= 31; $i++) {
        $r = signin("bot$i@example.com", 'good', "192.0.2.$i");
        assert_same(NEUTRAL, $r['body'], "request $i");
    }
    assert_same(30, count(mails()), '30 sent, the 31st was not');
    assert_same(30, count_rows('SELECT count(*) FROM magic_link_tokens'), 'nothing stored for the 31st');
    assert_same(0, count_rows('SELECT count(*) FROM users'), 'no accounts from unclicked links');
});

// ---------------------------------------------------------------------
// Finance lead form (api/leads.php)
// ---------------------------------------------------------------------

test('lead: POST with no Turnstile token sends nothing and stores no lead', function () {
    reset_state();
    assert_same(NEUTRAL, lead('ada@example.com', null)['body']);
    assert_same(0, count(mails()));
    assert_same(0, count_rows('SELECT count(*) FROM leads'));
});

test('lead: bad Turnstile token sends nothing', function () {
    reset_state();
    assert_same(NEUTRAL, lead('ada@example.com', 'forged')['body']);
    assert_same(0, count(mails()));
});

test('lead: normal submission stores one lead and emails the lender once', function () {
    reset_state();
    assert_same(NEUTRAL, lead('ada@example.com')['body']);
    $sent = mails();
    assert_same(1, count($sent));
    assert_same('loans@lender.example', $sent[0]['to']);
    assert_same(1, count_rows("SELECT count(*) FROM leads WHERE status = 'sent'"));
});

test('lead: repeat from the same applicant within a day sends nothing', function () {
    assert_same(NEUTRAL, lead('ADA@example.com', 'good', '203.0.113.9')['body']);
    assert_same(1, count(mails()));
    assert_same(1, count_rows('SELECT count(*) FROM leads'));
});

test('lead: invalid or disposable applicant address sends nothing', function () {
    reset_state();
    assert_same(NEUTRAL, lead('x@nowhere.invalid')['body']);
    assert_same(NEUTRAL, lead('x@yopmail.com')['body']);
    assert_same(0, count(mails()));
    assert_same(0, count_rows('SELECT count(*) FROM leads'));
});

test('lead: suppressed applicant or suppressed lender address sends nothing', function () {
    global $pdo;
    reset_state();
    $pdo->exec("INSERT INTO email_suppressions (email_lower, reason) VALUES ('gone@example.com', 'bounce')");
    assert_same(NEUTRAL, lead('gone@example.com')['body']);
    $pdo->exec("INSERT INTO email_suppressions (email_lower, reason) VALUES ('loans@lender.example', 'do_not_contact')");
    assert_same(NEUTRAL, lead('fresh@example.com')['body']);
    assert_same(0, count(mails()));
    assert_same(0, count_rows('SELECT count(*) FROM leads'));
});

test('lead: 31st lead in an hour from rotating IPs sends nothing', function () {
    reset_state();
    for ($i = 1; $i <= 31; $i++) {
        assert_same(NEUTRAL, lead("applicant$i@example.com", 'good', "192.0.2.$i")['body'], "request $i");
    }
    assert_same(30, count(mails()));
    assert_same(30, count_rows('SELECT count(*) FROM leads'));
});

test('lead: honeypot and missing fields behave as before', function () {
    reset_state();
    global $financierId;
    $r = http('POST', '/api/leads.php', ['financierId' => $financierId, 'applicantName' => 'x', 'applicantEmail' => 'a@example.com',
        'applicantPhone' => '1', 'company' => 'bot inc', 'turnstileToken' => 'good']);
    assert_same(NEUTRAL, $r['body']);
    $r = http('POST', '/api/leads.php', ['financierId' => $financierId, 'turnstileToken' => 'good']);
    assert_same(400, $r['status']);
    assert_same(0, count(mails()));
});

test_summary();
