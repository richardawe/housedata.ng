<?php
/**
 * Admin API for auctions entered by hand (rebuild Phase 2). Used by
 * dashboard/auctions.php. Same pattern as the other api/admin/ endpoints:
 *
 *   - require_admin(): a signed-out visitor or a non-admin gets 403 and
 *     nothing is read or changed.
 *   - check_csrf() on every POST (double-submit hd_csrf cookie + header).
 *   - rate_limit_check() on every POST, so a stolen or runaway session
 *     cannot flood the tables.
 *
 * GET                      → {events: [...]} every event with its lots (admin view,
 *                            including contacts, review flags and private terms)
 * GET ?id=N                → {event: {...}}
 * POST {action: ...}       → JSON body, one of:
 *   create_event  {event, lots: [...]}   event + lots in one transaction
 *   update_event  {eventId, event}
 *   add_lot       {eventId, lot}
 *   update_lot    {lotId, lot}
 *   remove_lot    {lotId}
 *
 * Every event needs a source link (refused with 400 otherwise). Bid
 * deadlines are entered and shown in Lagos time. Amounts are entered in
 * naira and stored as integer kobo.
 */
require_once __DIR__ . '/../_db.php';
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/../_auctions.php';

$admin = require_admin();
$pdo = db();

/** Admin writes allowed per admin per hour. */
const ADMIN_AUCTION_WRITES_PER_HOUR = 600;

function unique_slug(PDO $pdo, string $table, string $base): string {
    $base = auction_slugify($base, 110) ?: 'auction';
    $slug = $base;
    for ($n = 2; ; $n++) {
        $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE slug = :s");
        $stmt->execute([':s' => $slug]);
        if (!$stmt->fetch()) return $slug;
        $slug = $base . '-' . $n;
    }
}

function event_slug_base(array $e): string {
    $who = in_array($e['seller_body_kind'], ['amcon', 'ndic'], true) ? $e['seller_body_kind'] : $e['seller_body'];
    $d = parse_timestamp($e['bid_deadline']);
    return $who . '-auction-' . ($d ? $d->setTimezone(lagos_tz())->format('Y-m-d') : 'date-not-stated');
}

function lot_slug_base(string $eventSlug, array $property, array $lot): string {
    return $eventSlug . '-lot-' . $lot['lot_number'] . '-' . ($property['area'] ?? '') . '-' . $property['state'];
}

/** Keeps price_history in step: every guide or sold price an admin records is kept as a price seen. */
function record_prices(PDO $pdo, int $lotId): void {
    $stmt = $pdo->prepare(
        "INSERT INTO price_history (property_id, amount_kobo, currency, kind, observed_on, auction_lot_id, source_id, source_document_id, source_url)
         SELECT l.property_id, x.amount, l.currency, x.kind, (now() AT TIME ZONE 'Africa/Lagos')::date, l.id, e.source_id, e.source_document_id,
                CASE WHEN x.kind = 'sold' THEN coalesce(l.result_source_url, e.source_url) ELSE e.source_url END
         FROM auction_lots l
         JOIN auction_events e ON e.id = l.event_id
         CROSS JOIN LATERAL (VALUES ('guide', l.guide_price_kobo), ('sold', l.sold_price_kobo)) AS x(kind, amount)
         WHERE l.id = :id AND l.property_id IS NOT NULL AND x.amount IS NOT NULL
           AND NOT EXISTS (SELECT 1 FROM price_history ph WHERE ph.auction_lot_id = l.id AND ph.kind = x.kind AND ph.amount_kobo = x.amount)"
    );
    $stmt->execute([':id' => $lotId]);
}

function insert_lot(PDO $pdo, int $eventId, string $eventSlug, array $in): int {
    [$property, $lot] = auction_validate_lot($in);
    $p = $pdo->prepare('INSERT INTO properties (property_type, state, lga, area, address_text) VALUES (:t, :s, :l, :a, :ad) RETURNING id');
    $p->execute([':t' => $property['property_type'], ':s' => $property['state'], ':l' => $property['lga'], ':a' => $property['area'], ':ad' => $property['address_text']]);
    $propertyId = (int) $p->fetchColumn();
    $stmt = $pdo->prepare(
        'INSERT INTO auction_lots (slug, event_id, property_id, lot_number, description, guide_price_kobo, sold_price_kobo, status, result_source_url, result_recorded_at)
         VALUES (:slug, :e, :p, :n, :d, :g, :sp, :st, :rs, CASE WHEN :st2 IN (\'sold\', \'unsold\') THEN now() END) RETURNING id'
    );
    $stmt->execute([
        ':slug' => unique_slug($pdo, 'auction_lots', lot_slug_base($eventSlug, $property, $lot)),
        ':e' => $eventId, ':p' => $propertyId, ':n' => $lot['lot_number'], ':d' => $lot['description'],
        ':g' => $lot['guide_price_kobo'], ':sp' => $lot['sold_price_kobo'], ':st' => $lot['status'], ':st2' => $lot['status'],
        ':rs' => $lot['result_source_url'],
    ]);
    $lotId = (int) $stmt->fetchColumn();
    record_prices($pdo, $lotId);
    return $lotId;
}

function event_params(array $e): array {
    return [
        ':title' => $e['title'], ':sb' => $e['seller_body'], ':sbk' => $e['seller_body_kind'], ':auc' => $e['auctioneer'],
        ':dl' => $e['bid_deadline'], ':dp' => $e['deposit_percent'], ':da' => $e['deposit_amount_kobo'],
        ':bm' => $e['bid_method'], ':htb' => $e['how_to_bid'], ':src' => $e['source_url'],
        ':os' => $e['original_status'], ':notes' => $e['admin_notes'],
        ':contacts' => json_encode($e['contacts'], JSON_UNESCAPED_UNICODE),
        ':flags' => json_encode($e['review_flags'], JSON_UNESCAPED_UNICODE),
        ':terms' => json_encode($e['private_terms'], JSON_UNESCAPED_UNICODE),
    ];
}

function admin_event(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM auction_events WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $e = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$e) return null;
    $lots = $pdo->prepare(
        'SELECT l.*, p.property_type, p.state, p.lga, p.area, p.address_text FROM auction_lots l
         LEFT JOIN properties p ON p.id = l.property_id WHERE l.event_id = :id ORDER BY l.id'
    );
    $lots->execute([':id' => $id]);
    $now = new DateTimeImmutable('now');
    $e['lots'] = array_map(function ($l) use ($e, $now) {
        $l['effective_status'] = auction_lot_effective_status($l['status'], $e['bid_deadline'], $now);
        $l['guide_price_naira'] = $l['guide_price_kobo'] !== null ? number_format($l['guide_price_kobo'] / 100, 2, '.', '') : '';
        $l['sold_price_naira'] = $l['sold_price_kobo'] !== null ? number_format($l['sold_price_kobo'] / 100, 2, '.', '') : '';
        return $l;
    }, $lots->fetchAll(PDO::FETCH_ASSOC));
    usort($e['lots'], fn ($a, $b) => strnatcmp($a['lot_number'], $b['lot_number']));
    foreach (['contacts', 'review_flags', 'private_terms'] as $k) $e[$k] = json_array($e[$k]);
    $e['contacts_text'] = contacts_to_text($e['contacts']);
    $e['bid_deadline_lagos'] = instant_to_lagos_local($e['bid_deadline']);
    $e['bid_deadline_text'] = format_deadline_lagos($e['bid_deadline']);
    $e['deposit_amount_naira'] = $e['deposit_amount_kobo'] !== null ? number_format($e['deposit_amount_kobo'] / 100, 2, '.', '') : '';
    return $e;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    if (isset($_GET['id'])) {
        $id = filter_var($_GET['id'], FILTER_VALIDATE_INT);
        $event = $id ? admin_event($pdo, $id) : null;
        if (!$event) json_response(['error' => 'no auction event with that id'], 404);
        json_response(['event' => $event]);
    }
    $ids = $pdo->query('SELECT id FROM auction_events ORDER BY bid_deadline DESC NULLS FIRST, id DESC LIMIT 200')->fetchAll(PDO::FETCH_COLUMN);
    json_response(['events' => array_map(fn ($id) => admin_event($pdo, (int) $id), $ids)]);
}

if ($method !== 'POST') json_response(['error' => 'method not allowed'], 405);

check_csrf();
if (!rate_limit_check('admin_auctions', 'user:' . $admin['id'], ADMIN_AUCTION_WRITES_PER_HOUR, 3600)) {
    json_response(['error' => 'too many changes in the last hour; try again later'], 429);
}

$body = json_decode(file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$action = clean_string($body['action'] ?? null, 30);
// Same hidden "company" field as the public forms: a person never fills it.
if (trim((string) ($body['company'] ?? '')) !== '') json_response(['error' => 'request refused'], 400);

try {
    switch ($action) {
        case 'create_event': {
            $e = auction_validate_event(is_array($body['event'] ?? null) ? $body['event'] : []);
            $lots = is_array($body['lots'] ?? null) ? array_values($body['lots']) : [];
            if (count($lots) > 200) throw new InvalidArgumentException('at most 200 lots per event');
            $pdo->beginTransaction();
            $slug = unique_slug($pdo, 'auction_events', event_slug_base($e));
            $stmt = $pdo->prepare(
                'INSERT INTO auction_events (slug, title, seller_body, seller_body_kind, auctioneer, bid_deadline, deposit_percent, deposit_amount_kobo,
                     bid_method, how_to_bid, source_url, original_status, admin_notes, contacts, review_flags, private_terms, created_by)
                 VALUES (:slug, :title, :sb, :sbk, :auc, :dl, :dp, :da, :bm, :htb, :src, :os, :notes, :contacts, :flags, :terms, :by) RETURNING id'
            );
            $stmt->execute(event_params($e) + [':slug' => $slug, ':by' => $admin['id']]);
            $eventId = (int) $stmt->fetchColumn();
            foreach ($lots as $i => $lot) {
                if (!is_array($lot)) throw new InvalidArgumentException('lot ' . ($i + 1) . ' is not valid');
                try {
                    insert_lot($pdo, $eventId, $slug, $lot);
                } catch (InvalidArgumentException $ex) {
                    throw new InvalidArgumentException('lot ' . ($i + 1) . ': ' . $ex->getMessage());
                }
            }
            $pdo->commit();
            json_response(['ok' => true, 'event' => admin_event($pdo, $eventId)], 201);
        }

        case 'update_event': {
            $eventId = filter_var($body['eventId'] ?? null, FILTER_VALIDATE_INT);
            if (!$eventId || !admin_event($pdo, $eventId)) json_response(['error' => 'no auction event with that id'], 404);
            $e = auction_validate_event(is_array($body['event'] ?? null) ? $body['event'] : []);
            $pdo->prepare(
                'UPDATE auction_events SET title = :title, seller_body = :sb, seller_body_kind = :sbk, auctioneer = :auc, bid_deadline = :dl,
                     deposit_percent = :dp, deposit_amount_kobo = :da, bid_method = :bm, how_to_bid = :htb, source_url = :src,
                     original_status = :os, admin_notes = :notes, contacts = :contacts, review_flags = :flags, private_terms = :terms
                 WHERE id = :id'
            )->execute(event_params($e) + [':id' => $eventId]);
            json_response(['ok' => true, 'event' => admin_event($pdo, $eventId)]);
        }

        case 'add_lot': {
            $eventId = filter_var($body['eventId'] ?? null, FILTER_VALIDATE_INT);
            $event = $eventId ? admin_event($pdo, $eventId) : null;
            if (!$event) json_response(['error' => 'no auction event with that id'], 404);
            $pdo->beginTransaction();
            insert_lot($pdo, $eventId, $event['slug'], is_array($body['lot'] ?? null) ? $body['lot'] : []);
            $pdo->commit();
            json_response(['ok' => true, 'event' => admin_event($pdo, $eventId)], 201);
        }

        case 'update_lot': {
            $lotId = filter_var($body['lotId'] ?? null, FILTER_VALIDATE_INT);
            $stmt = $pdo->prepare('SELECT * FROM auction_lots WHERE id = :id');
            $stmt->execute([':id' => $lotId ?: 0]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) json_response(['error' => 'no auction lot with that id'], 404);
            [$property, $lot] = auction_validate_lot(is_array($body['lot'] ?? null) ? $body['lot'] : []);
            $pdo->beginTransaction();
            if ($existing['property_id']) {
                $pdo->prepare('UPDATE properties SET property_type = :t, state = :s, lga = :l, area = :a, address_text = :ad WHERE id = :id')
                    ->execute([':t' => $property['property_type'], ':s' => $property['state'], ':l' => $property['lga'], ':a' => $property['area'], ':ad' => $property['address_text'], ':id' => $existing['property_id']]);
            }
            // The slug stays as it was, so links to the lot page never break.
            $pdo->prepare(
                'UPDATE auction_lots SET lot_number = :n, description = :d, guide_price_kobo = :g, sold_price_kobo = :sp, status = :st,
                     result_source_url = :rs,
                     result_recorded_at = CASE WHEN :st2 IN (\'sold\', \'unsold\') THEN coalesce(result_recorded_at, now()) END
                 WHERE id = :id'
            )->execute([
                ':n' => $lot['lot_number'], ':d' => $lot['description'], ':g' => $lot['guide_price_kobo'], ':sp' => $lot['sold_price_kobo'],
                ':st' => $lot['status'], ':st2' => $lot['status'], ':rs' => $lot['result_source_url'], ':id' => $lotId,
            ]);
            record_prices($pdo, $lotId);
            $pdo->commit();
            json_response(['ok' => true, 'event' => admin_event($pdo, (int) $existing['event_id'])]);
        }

        case 'remove_lot': {
            // For lots entered by mistake. A lot that really was withdrawn from
            // a sale should be kept with status "withdrawn" instead.
            $lotId = filter_var($body['lotId'] ?? null, FILTER_VALIDATE_INT);
            $stmt = $pdo->prepare('SELECT * FROM auction_lots WHERE id = :id');
            $stmt->execute([':id' => $lotId ?: 0]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$existing) json_response(['error' => 'no auction lot with that id'], 404);
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM price_history WHERE auction_lot_id = :id')->execute([':id' => $lotId]);
            $pdo->prepare('DELETE FROM auction_lots WHERE id = :id')->execute([':id' => $lotId]);
            if ($existing['property_id']) {
                $pdo->prepare(
                    'DELETE FROM properties p WHERE p.id = :id
                       AND NOT EXISTS (SELECT 1 FROM auction_lots WHERE property_id = p.id)
                       AND NOT EXISTS (SELECT 1 FROM listings WHERE property_id = p.id)
                       AND NOT EXISTS (SELECT 1 FROM price_history WHERE property_id = p.id)'
                )->execute([':id' => $existing['property_id']]);
            }
            $pdo->commit();
            json_response(['ok' => true, 'event' => admin_event($pdo, (int) $existing['event_id'])]);
        }

        default:
            json_response(['error' => 'action must be one of create_event, update_event, add_lot, update_lot, remove_lot'], 400);
    }
} catch (InvalidArgumentException $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['error' => $ex->getMessage()], 400);
} catch (PDOException $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($ex->getCode() === '23505') json_response(['error' => 'that lot number is already used in this event'], 409);
    error_log('[admin/auctions] database error: ' . $ex->getCode());
    json_response(['error' => 'could not save; nothing was changed'], 500);
}
