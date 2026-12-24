<?php
/**
 * Source-notes cleanup tests (migration 0008).
 *
 * Part 1 (no database): data.js holds 328 cleaned seed notes with no
 * internal wording or listing-portal names, and they match the
 * before-and-after list in db/source_notes_cleanup_0008.md.
 *
 * Part 2 spins up a throwaway local Postgres cluster and PHP's built-in
 * web server in a temp folder (same approach as estate_pages_test.php; no
 * live database or setting is touched). It applies 0008 to the 328 seed
 * rows, checks the rollback restores the originals and the schema, and
 * checks source_note_internal never reaches the API, the estate pages or
 * the sitemap. Part 2 skips itself if no local Postgres binaries are found.
 *
 *   php tests/source_notes_test.php
 */
require __DIR__ . '/_harness.php';

$repo = realpath(__DIR__ . '/..');
$m0008 = "$repo/db/migrations/0008_clean_estate_source_notes.sql";
$rb0008 = "$repo/db/rollback/0008_clean_estate_source_notes_rollback.sql";

/** Words that must never appear in a public source note. */
const INTERNAL_WORDING = '/verify before publishing|verify directly|lower-confidence|weakest|low confidence|cross-verified|treat as|'
    . '\bNPC\b|nigeria ?property ?centre|propertypro|privateproperty|propsult|propertyaccess|jiji|naijahouses|nigerianestates|'
    . 'propertytrade|aggregator|locatelord|naijalandlord|edoproperty|mccapitalproperties|nigeria-property\.com/i';

/** id => cleaned note, read from data.js. */
function data_js_notes(string $repo): array {
    $notes = [];
    $id = null;
    foreach (file("$repo/data.js") as $line) {
        if (preg_match('/^    id: "([^"]+)",$/', $line, $m)) $id = $m[1];
        if (preg_match('/^    sourceNote: (".*")$/', rtrim($line), $m)) $notes[$id] = json_decode($m[1]);
    }
    return $notes;
}

/** id => [before, after], read from the before-and-after list. */
function before_after(string $repo): array {
    $rows = [];
    foreach (file("$repo/db/source_notes_cleanup_0008.md", FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^\| \d+ \| `([^`]+)` \| (.*) \| (.*) \|$/', $line, $m)) {
            $rows[$m[1]] = [str_replace('\\|', '|', $m[2]), str_replace('\\|', '|', $m[3])];
        }
    }
    return $rows;
}

$notes = data_js_notes($repo);
$pairs = before_after($repo);

// ---------------------------------------------------------------------
// Part 1: data.js and the before-and-after list (no database)
// ---------------------------------------------------------------------

test('data.js: all 328 seed estates have a cleaned note naming a source', function () use ($notes) {
    assert_same(328, count($notes), 'seed notes in data.js');
    foreach ($notes as $id => $note) {
        assert_true(is_string($note) && $note !== '', "$id has a note");
        assert_true(!preg_match(INTERNAL_WORDING, $note, $m), "$id still has internal wording: " . ($m[0] ?? ''));
        assert_true(preg_match('/(^|\. )Source: [^ ]/', $note) === 1, "$id has a Source: label");
    }
});

test('data.js: portal-only notes say "public property listings", unsourced notes say "not stated"', function () use ($notes) {
    assert_same('Source: public property listings.', $notes['lagos-millennium-i']);
    assert_same('Source: not stated.', $notes['pv-newtown-wudil']);
    assert_same('Unit figure from a single report. Source: People\'s Voice, Jan 2026.', $notes['og-prince-court-kobape']);
    assert_same('Partnership signed 2025; 80-hectare site. Source: Guardian Nigeria.', $notes['rv-ph-airportcity'], 'non-portal source kept');
});

test('before-and-after list: covers all 328 estates and matches data.js', function () use ($notes, $pairs) {
    assert_same(328, count($pairs));
    foreach ($notes as $id => $note) {
        assert_true(isset($pairs[$id]), "$id missing from the list");
        assert_same($note, $pairs[$id][1], "$id after-text");
    }
    $internal = count(array_filter($pairs, fn ($p) => stripos($p[0], 'verify before publishing') !== false));
    assert_same(324, $internal, 'originals ending "verify before publishing"');
});

test('migration 0008: sets exactly the data.js notes, seed rows only', function () use ($m0008, $notes) {
    $sql = file_get_contents($m0008);
    foreach ($notes as $id => $note) {
        $needle = "('" . str_replace("'", "''", $id) . "', '" . str_replace("'", "''", $note) . "')";
        assert_true(strpos($sql, $needle) !== false, "migration value for $id");
    }
    assert_true(strpos($sql, "e.source = 'seed'") !== false, 'limited to seed rows');
});

// ---------------------------------------------------------------------
// Part 2: local database, migration + rollback, public output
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
    test('migration 0008 against a local database', function () { throw new SkipTest('no local Postgres (initdb/pg_ctl) found'); });
    test_summary();
}

$tmp = sys_get_temp_dir() . '/hd-notes-' . bin2hex(random_bytes(4));
mkdir($tmp, 0777, true);
$asPg = '';
if (function_exists('posix_getuid') && posix_getuid() === 0) {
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
$conn = '-h ' . escapeshellarg($pgSock) . " -p $pgPort -U hd";
$psql = escapeshellarg("$pgBin/psql") . " -X -q -v ON_ERROR_STOP=1 $conn";
$pgDump = escapeshellarg("$pgBin/pg_dump") . " --schema-only --no-owner $conn";

run("$psql -d postgres -c " . escapeshellarg('CREATE DATABASE hd'));
foreach (glob("$repo/db/migrations/*.sql") as $f) {
    if (basename($f) < '0008') run("$psql -d hd -f " . escapeshellarg($f));
}

$pdo = new PDO("pgsql:host=$pgSock;port=$pgPort;dbname=hd", 'hd', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

/** Schema dump minus pg_dump's per-run random \restrict / \unrestrict token lines. */
function schema_lines(string $pgDump, string $db): array {
    return array_values(array_filter(explode("\n", run("$pgDump -d $db")), fn ($l) => !preg_match('/^\\\\(un)?restrict /', $l)));
}

function notes_in_db(PDO $pdo): array {
    return $pdo->query('SELECT id, source_note FROM estates ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

// The 328 seed estates with their ORIGINAL notes, as before 0008. One seed
// id is stored as a developer submission to prove 0008 leaves non-seed rows
// alone, plus an admin row and a developer row that carry internal wording.
$devId = 'pv-pinnock-beach';
$ins = $pdo->prepare("INSERT INTO estates (id, name, state, lga, area, type, status, lat, lng, source_note, source)
                      VALUES (:id, :name, 'Lagos', 'Ikeja', 'Ikeja', 'Private', 'Completed', 6.5, 3.4, :note, :source)");
foreach ($pairs as $id => [$before, $after]) {
    $ins->execute([':id' => $id, ':name' => "Estate $id", ':note' => $before, ':source' => $id === $devId ? 'developer_submission' : 'seed']);
}
$ins->execute([':id' => 'admin-added-estate', ':name' => 'Admin Estate', ':note' => 'Admin note — verify before publishing.', ':source' => 'admin']);
$ins->execute([':id' => 'dev-submitted-estate', ':name' => 'Dev Estate', ':note' => 'Source: NPC — verify before publishing.', ':source' => 'developer_submission']);

$schemaBefore = schema_lines($pgDump, 'hd');
$notesBefore = notes_in_db($pdo);

test('migration 0008: 327 seed rows cleaned, originals kept in source_note_internal', function () use ($pdo, $psql, $m0008, $pairs, $devId) {
    run("$psql -d hd -f " . escapeshellarg($m0008));
    $rows = $pdo->query('SELECT id, source, source_note, source_note_internal FROM estates')->fetchAll(PDO::FETCH_UNIQUE);
    $cleaned = 0;
    foreach ($pairs as $id => [$before, $after]) {
        if ($id === $devId) continue;
        assert_same($after, $rows[$id]['source_note'], "$id public note");
        assert_same($before, $rows[$id]['source_note_internal'], "$id original kept");
        $cleaned++;
    }
    assert_same(327, $cleaned);
    $public = $pdo->query("SELECT count(*) FROM estates WHERE source = 'seed' AND source_note ~* 'verify|lower-confidence|weakest|NigeriaPropertyCentre|Propsult'")->fetchColumn();
    assert_same(0, (int) $public, 'seed rows with internal wording left');
});

test('migration 0008: developer submissions and admin rows are untouched', function () use ($pdo, $pairs, $devId) {
    $rows = $pdo->query("SELECT id, source_note, source_note_internal FROM estates WHERE source <> 'seed'")->fetchAll(PDO::FETCH_UNIQUE);
    assert_same(3, count($rows));
    assert_same($pairs[$devId][0], $rows[$devId]['source_note'], 'seed id stored as a developer submission');
    assert_same('Admin note — verify before publishing.', $rows['admin-added-estate']['source_note']);
    assert_same('Source: NPC — verify before publishing.', $rows['dev-submitted-estate']['source_note']);
    foreach ($rows as $id => $r) assert_same(null, $r['source_note_internal'], "$id internal note");
});

test('rollback 0008: original notes back, column gone, schema as before', function () use ($pdo, $psql, $pgDump, $rb0008, $m0008, $schemaBefore, $notesBefore) {
    $schemaAfterMigration = schema_lines($pgDump, 'hd');
    assert_true($schemaAfterMigration !== $schemaBefore, '0008 should change the schema');
    run("$psql -d hd -f " . escapeshellarg($rb0008));
    assert_same($notesBefore, notes_in_db($pdo), 'every source_note after rollback');
    $col = $pdo->query("SELECT count(*) FROM information_schema.columns WHERE table_name = 'estates' AND column_name = 'source_note_internal'")->fetchColumn();
    assert_same(0, (int) $col, 'source_note_internal dropped');
    $after = schema_lines($pgDump, 'hd');
    assert_same([], array_values(array_slice(array_merge(array_diff($schemaBefore, $after), array_diff($after, $schemaBefore)), 0, 10)), 'schema lines that differ');
    // And it can be applied again afterwards.
    run("$psql -d hd -f " . escapeshellarg($m0008));
    assert_same(327, (int) $pdo->query('SELECT count(*) FROM estates WHERE source_note_internal IS NOT NULL')->fetchColumn());
});

// --- public output through a real web server, with 0008 applied --------

$site = "$tmp/site";
mkdir("$site/api", 0777, true);
mkdir("$site/scripts", 0777, true);
foreach (glob("$repo/api/*.php") as $file) copy($file, "$site/api/" . basename($file));
foreach (['estate.php', 'sitemap.php', 'index.html', '404.html', 'sitemap.xml', 'app.js', 'styles.css'] as $file) copy("$repo/$file", "$site/$file");
copy("$repo/scripts/dev-router.php", "$site/scripts/dev-router.php");
file_put_contents("$site/api/config.php", '<?php
define("DB_HOST", ' . var_export($pgSock, true) . ');
define("DB_PORT", "' . $pgPort . '");
define("DB_NAME", "hd");
define("DB_USER", "hd");
define("DB_PASS", "");
define("RATE_LIMIT_SALT", "notes-test-salt");
define("SESSION_COOKIE_SECURE", false);
define("TURNSTILE_SITE_KEY", "");
define("TURNSTILE_SECRET_KEY", "");
');

$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$webPort", '-t', $site, "$site/scripts/dev-router.php"],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/web.log", 'a'], 2 => ['file', "$tmp/web.log", 'a']], $pipes);
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $webPort)) break;
    usleep(100000);
}

function get(string $path): array {
    global $webPort;
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 20]]);
    $body = @file_get_contents("http://127.0.0.1:$webPort$path", false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $m)) $status = (int) $m[1];
    }
    return ['status' => $status, 'body' => (string) $body];
}

/** Text of the Source row on an estate page. */
function source_row(string $html): ?string {
    $doc = new DOMDocument();
    @$doc->loadHTML($html);
    $xp = new DOMXPath($doc);
    $n = $xp->query("//div[contains(@class,'estate-page-row')][span[@class='k' and text()='Source']]/span[2]")->item(0);
    return $n ? $n->textContent : null;
}

test('api/estates.php: no source_note_internal and no internal wording for seed estates', function () use ($pdo) {
    $r = get('/api/estates.php');
    assert_same(200, $r['status']);
    $list = json_decode($r['body'], true);
    assert_same(330, count($list), 'active estates');
    assert_true(stripos($r['body'], 'source_note_internal') === false && stripos($r['body'], 'sourceNoteInternal') === false, 'internal column name in output');
    $originals = $pdo->query('SELECT source_note_internal FROM estates WHERE source_note_internal IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
    $json = json_decode($r['body'], true);
    // Seed rows only: the untouched developer/admin rows keep their own text.
    $seedIds = $pdo->query("SELECT id FROM estates WHERE source = 'seed'")->fetchAll(PDO::FETCH_COLUMN);
    $publicNotes = array_intersect_key(array_column($json, 'sourceNote', 'id'), array_flip($seedIds));
    assert_same(327, count($publicNotes), 'seed estates in the API');
    foreach ($json as $e) {
        assert_true(!array_key_exists('sourceNoteInternal', $e) && !array_key_exists('source_note_internal', $e), "$e[id] exposes internal note");
    }
    foreach ($originals as $o) assert_true(!in_array($o, $publicNotes, true), 'an original note is served by the API');
    $single = get('/api/estates.php?id=adamawa-malkohi-estate');
    assert_same(200, $single['status']);
    assert_true(stripos($single['body'], 'verify') === false && stripos($single['body'], 'internal') === false, 'single-estate output');
});

test('estate pages: Source row reads cleanly (Malkohi, portal-only, no-"Source:" note)', function () use ($notes) {
    foreach (['adamawa-malkohi-estate', 'lagos-millennium-i', 'og-prince-court-kobape', 'ed-golf-mews'] as $id) {
        $r = get("/estate/$id");
        assert_same(200, $r['status'], $id);
        assert_same($notes[$id], source_row($r['body']), "$id Source row");
        assert_true(!preg_match(INTERNAL_WORDING, $r['body'], $m), "$id page has internal wording: " . ($m[0] ?? ''));
        assert_true(stripos($r['body'], 'source_note_internal') === false, $id);
    }
});

test('sitemap: no internal notes', function () {
    $r = get('/sitemap.xml');
    assert_same(200, $r['status']);
    assert_true(!preg_match(INTERNAL_WORDING, $r['body']) && stripos($r['body'], 'internal') === false);
});

test_summary();
