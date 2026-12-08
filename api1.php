<?php
// api.php — backend for KC Carpool.
// One endpoint, ?action=... switch. Talks JSON in, JSON out.
//
// Public actions (no login needed): schedule, roster, login, logout,
// admin_status, user_signup, my_login, my_logout, my_status,
// vapid_public_key. Also public, but gated by a shared secret instead of a
// session (see cron_config.php): send_departure_reminders,
// send_payment_reminders — these exist to be called by an external
// scheduler (Windows Task Scheduler, a host's cron), not a browser.
// Actions requiring a passenger's own account (see $USER_ACTIONS below):
// my_requests, my_update, my_request_create, push_subscribe,
// push_unsubscribe, chat_history, chat_send, chat_unread_count,
// recurring_get, recurring_set. Requesting a seat is one of these — a
// passenger has to be logged in (or sign up) before they can request, so
// every request is always tied to a real account. The chat actions are a
// passenger's private thread with the admin — see chat_messages in
// schema.sql. recurring_get/recurring_set manage a passenger's own
// standing "book me every Mon/Wed K->C" rules — see recurring_requests in
// schema.sql and applyRecurringRequests() below.
// Everything else requires an admin session (see auth.php / admin.html).

// Never show raw PHP errors/warnings/notices in the response — a stack
// trace or file path leaking out is both an information leak to whoever
// triggered it and, worse, invalid JSON that breaks every fetch() on the
// other end. Log everything instead (check your host's PHP error log if
// a response ever comes back empty or malformed and it's not obvious why).
ini_set('display_errors', '0');
error_reporting(E_ALL);

require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/push_helper.php';
require __DIR__ . '/webauthn_helper.php';
require __DIR__ . '/faceapi_helper.php';
header('Content-Type: application/json');

$action = $_GET['action'] ?? '';
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}
function fail($msg, $code = 400) {
    respond(['error' => $msg], $code);
}
// Returns the normalized gender string, or null for "not set". Throws a
// 400 via fail() if a non-empty value isn't one of the three allowed ones
// — the client only ever offers a fixed dropdown, so this only fires if
// something bypasses the UI.
function normalizeGender($v) {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (in_array($v, ['Male', 'Female', 'Other'], true)) return $v;
    fail('Invalid gender value.');
}

// The admin-settable app name, shown everywhere the app used to hardcode
// "KC Carpool" — page titles, headers, the chat widget, WhatsApp message
// templates, push notifications, and the PWA install name (manifest.php).
// Cached per-request with a static var since several response builders in
// a single request (e.g. admin_schedule's getSchedule() plus its own
// admin_profile fetch) can each want it — no need to hit the database
// twice for one page load. admin_profile.app_name is NOT NULL with a
// default, so the empty-result fallback below is only a safety net for a
// pre-migration database where the column doesn't exist yet.
function getAppName($pdo) {
    static $cached = null;
    if ($cached !== null) return $cached;
    try {
        $name = $pdo->query('SELECT app_name FROM admin_profile WHERE id = 1')->fetchColumn();
    } catch (PDOException $e) {
        $name = false;
    }
    $cached = ($name !== false && trim((string)$name) !== '') ? $name : 'KC Carpool';
    return $cached;
}

// The admin's single editable announcement (round 103) — shown, read-only,
// on the public board, every passenger's dashboard, and the admin's own
// dashboard, until the admin edits or clears it. Lives on the same
// singleton admin_profile row as app_name above rather than its own table,
// since there's only ever one of these at a time (see the round's own
// design notes — a running history/feed was considered and deliberately
// not built). Returns null both when nothing has ever been posted and when
// migrate_v35.php hasn't been run yet on this install — same "just show
// nothing" fail-safe already used for movies_cache/engagement_log above.
function getAnnouncement($pdo) {
    try {
        $row = $pdo->query('SELECT announcement_text, announcement_updated_at FROM admin_profile WHERE id = 1')->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$row || trim((string)$row['announcement_text']) === '') return null;
    return ['text' => $row['announcement_text'], 'updated_at' => $row['announcement_updated_at']];
}

// Round 115 — labels for the automatic "🎁 New in More for you" nudge (see
// buildMoreForYouUpdateMessage()/admin_profile_update below). Kept as one
// map so a future new card only needs one line added here.
function moreForYouFeatureLabels() {
    return [
        'news_published' => '📰 Daily News',
        'entertainment_published' => '🎬 Entertainment',
        'puzzle_published' => '🧩 Daily Puzzle',
        'aqi_published' => '🌬️ Air Quality',
        'sunmoon_published' => '🌅 Sun & Moon',
        'stats_published' => '📊 My Commute Stats',
        'essentials_published' => '🧰 Essentials',
    ];
}

function buildMoreForYouUpdateMessage($newlyPublishedLabels) {
    $names = array_values($newlyPublishedLabels);
    if (count($names) === 1) {
        return '🎁 New in More for you: ' . $names[0] . ' is here — check it out!';
    }
    $last = array_pop($names);
    return '🎁 New in More for you: ' . implode(', ', $names) . ' and ' . $last . ' are here — check them out!';
}

// The admin's most recent "just published something new" nudge (see
// admin_profile_update below) — the full record, no age limit. Used for
// the per-passenger "first visit after this" dashboard nudge, which
// resolves itself once seen rather than needing a time limit. Compare
// against getMoreForYouUpdateForPublic() below, which is the public
// board's own 24-hour-windowed version of the same underlying row.
function getMoreForYouUpdate($pdo) {
    try {
        $row = $pdo->query('SELECT more_for_you_update_text, more_for_you_update_at FROM admin_profile WHERE id = 1')->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$row || trim((string)$row['more_for_you_update_text']) === '' || !$row['more_for_you_update_at']) return null;
    return ['text' => $row['more_for_you_update_text'], 'updated_at' => $row['more_for_you_update_at']];
}

// The public board (index.html, no login) has no per-visitor "seen"
// state to track, so instead this simply stops returning anything once
// the update is more than 24 hours old — the banner disappears from
// every visitor's next load on its own, no dismiss button needed.
function getMoreForYouUpdateForPublic($pdo) {
    try {
        $row = $pdo->query(
            "SELECT more_for_you_update_text, more_for_you_update_at FROM admin_profile
             WHERE id = 1 AND more_for_you_update_at IS NOT NULL
             AND more_for_you_update_at > (NOW() - INTERVAL 24 HOUR)"
        )->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$row || trim((string)$row['more_for_you_update_text']) === '') return null;
    return ['text' => $row['more_for_you_update_text'], 'updated_at' => $row['more_for_you_update_at']];
}

// WhatsApp numbers are matched against each other (admin adds someone with
// one, they later sign up typing it again; or they log in with it) — so the
// same number typed with different spacing/punctuation ("+91 98765 43210"
// vs "919876543210") must be treated as the same number everywhere it's
// stored or looked up. Strip everything but digits before it ever touches
// the database.
//
// Beyond punctuation, a passenger can also type the same real number in
// two different lengths — a bare 10-digit local number, or the same
// number with the "91" country code in front (12 digits total, no "+" or
// spaces since those were already stripped above). Both shapes are
// canonicalized to one stored form (91 + the 10-digit number) so a
// self-signup always converges on the same row as an admin-added roster
// entry or an earlier signup, however that one was originally typed.
// Anything that isn't cleanly one of those two shapes — a different
// country's number, a landline, a typo — is left exactly as typed
// (digits-only) rather than guessed at; this app is India-only, so those
// two shapes cover every real case it needs to handle.
function normalizeWhatsapp($v) {
    $v = preg_replace('/\D+/', '', (string)$v);
    if ($v === '') return '';
    if (strlen($v) === 10) return '91' . $v;
    return $v;
}

// Legacy rows (added before this canonicalization existed) may still be
// stored as a bare 10-digit number while a new signup arrives already
// canonicalized to 91+10-digit, or vice versa if a number was typed in
// two different shapes on two different occasions before this shipped.
// Every lookup that needs to recognize "is this real person already in
// the system" — not just an exact stored-string match — compares the
// last 10 digits instead. Kept as one shared SQL fragment so every call
// site matches identically; always pair with `ORDER BY id ASC LIMIT 1`
// so a legacy pair of differently-formatted duplicate rows (which the
// UNIQUE constraint on the exact string can't have caught) resolves to
// the older — i.e. the real, already-existing — one.
const WHATSAPP_MATCH_SQL = 'RIGHT(whatsapp_number, 10) = RIGHT(?, 10)';

// Called after a successful login/reset-request match found a row via
// WHATSAPP_MATCH_SQL (last-10-digits) whose *exact* stored string doesn't
// match what was just typed — converges that row onto the form actually
// typed this time, so future exact-string lookups (and the UNIQUE index
// itself) stay tidy going forward. Normally harmless, but a genuine
// duplicate-format pair for the same real person (one row "<10-digit number>",
// another already "91<10-digit number>" — both match the same person via
// WHATSAPP_MATCH_SQL, but this app has no merge tool for that yet) means
// the literal string being converged onto can already belong to that
// *other* row, tripping the UNIQUE constraint. Real production incident,
// 2026-09-04: this crashed my_login with an uncaught PDOException instead
// of just... logging in, which is what should still happen either way —
// WHATSAPP_MATCH_SQL will keep finding this same row again next time
// regardless of whether this particular convergence succeeds. So: try it,
// and if it collides, log it and move on rather than fail the request
// that triggered it.
function convergeWhatsappNumber($pdo, $userId, $canonicalForm) {
    try {
        $pdo->prepare('UPDATE users SET whatsapp_number = ? WHERE id = ?')->execute([$canonicalForm, $userId]);
    } catch (PDOException $e) {
        error_log("convergeWhatsappNumber: skipped for user $userId (likely a duplicate-account pair sharing $canonicalForm) — " . $e->getMessage());
    }
}

// Called right before a passengers row is deleted — whether the admin
// removed one person from a day, deleted the whole day (which cascades to
// every passenger on it), or cancelled a whole leg via cancel_trip below
// (one call per affected passenger). Without this, a cancelled booking
// just vanished with zero trace: the passenger's dashboard kept showing it
// as confirmed forever (if it came from an approved request) or lost it
// entirely (if it was an admin-direct add with no requests row at all).
// $passenger needs: user_id, leg, date, and request_id (may be null).
// $reason (round 95, cancel_trip) appends a plain-text "why" to the push,
// when the admin gave one — every other call site leaves it null, same
// wording as before this existed. $sendPush lets cancel_trip suppress the
// individual per-passenger push when it's about to send one broadcast
// push to everyone instead (see notify_all in cancel_trip) — every other
// call site leaves it true, i.e. unchanged from before this existed.
function cancelPassengerRecord($pdo, $passenger, $reason = null, $sendPush = true) {
    if (empty($passenger['user_id'])) return; // no account to log against or notify
    if (!empty($passenger['request_id'])) {
        $pdo->prepare("UPDATE requests SET status = 'cancelled' WHERE id = ?")->execute([$passenger['request_id']]);
    } else {
        // Shouldn't normally happen after migrate_v13 backfills and
        // add_passenger always links one — kept as a safety net so a
        // cancellation is never silently lost even on data that somehow
        // still slipped through without a linked request.
        $pdo->prepare(
            "INSERT INTO requests (user_id, date, leg, status, type, created_by, note)
             VALUES (?, ?, ?, 'cancelled', 'new', 'admin', 'Cancelled — no original booking record was linked')"
        )->execute([$passenger['user_id'], $passenger['date'], $passenger['leg']]);
    }
    // Any still-pending modify/cancel ticket about this exact trip is now
    // moot — the admin's direct removal is itself the resolution.
    $pdo->prepare(
        "UPDATE requests SET status = 'handled' WHERE user_id = ? AND date = ? AND leg = ? AND type != 'new' AND status = 'pending'"
    )->execute([$passenger['user_id'], $passenger['date'], $passenger['leg']]);

    $legLabel = $passenger['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
    $msg = "Your $legLabel ride on {$passenger['date']} was cancelled by the travel partner.";
    if ($reason !== null && $reason !== '') $msg .= " Reason: $reason";
    // Always recorded to the notifications feed (round 113) even when
    // $sendPush is false — that flag only ever means "a broadcast push is
    // about to cover this instead," not "this passenger doesn't need to
    // know" — see notifyUser()'s own comment.
    notifyUser($pdo, (int)$passenger['user_id'], 'Booking cancelled', $msg, $sendPush);
}

// The passengers on one day/leg, with each one's boarding/drop point (text
// + one-time GPS pin, see migrate_v18.php) — used by the admin's trip
// banner to show a live per-passenger distance/ETA to their drop point
// while a trip is being tracked. Admin-only data (a passenger only ever
// gets their own point back, via trip_progress) — this is the "everyone on
// this trip" view, not exposed to any single passenger.
function tripPassengerList($pdo, $dayId, $leg) {
    $stmt = $pdo->prepare(
        "SELECT p.id, p.name, u.boarding_point, u.drop_point, u.boarding_lat, u.boarding_lng, u.drop_lat, u.drop_lng
         FROM passengers p LEFT JOIN users u ON u.id = p.user_id
         WHERE p.day_id = ? AND p.leg = ? ORDER BY p.sort_order ASC, p.id ASC"
    );
    $stmt->execute([$dayId, $leg]);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        foreach (['boarding_lat', 'boarding_lng', 'drop_lat', 'drop_lng'] as $f) {
            $r[$f] = $r[$f] !== null ? (float)$r[$f] : null;
        }
        // A passenger's saved boarding/drop point (and GPS pin) describes
        // one physical route, end to end — see users.boarding_point/
        // drop_point. On the return leg (Candor -> Kalyani) that same
        // route runs in reverse: the passenger actually boards at their
        // saved DROP point and is dropped at their saved BOARDING point.
        // Swap here, once, so every caller of this function (the admin's
        // live trip banner, its per-passenger ETA, and the suggested
        // pickup order) can keep treating "boarding"/"drop" as simply
        // "where this specific leg starts/ends" without its own
        // leg-direction logic.
        if ($leg === 'ck') {
            [$r['boarding_point'], $r['drop_point']] = [$r['drop_point'], $r['boarding_point']];
            [$r['boarding_lat'], $r['drop_lat']] = [$r['drop_lat'], $r['boarding_lat']];
            [$r['boarding_lng'], $r['drop_lng']] = [$r['drop_lng'], $r['boarding_lng']];
        }
    }
    unset($r);
    return $rows;
}

// A short audit-trail entry for an admin action that changes real
// booking/passenger state — see admin_action_log in schema.sql. Never
// throws on its own (a logging failure shouldn't break the action being
// logged), and reads the acting admin's name from the session — 'Admin'
// for any install that hasn't set up a second named login (see the login
// action below), or whichever of the (up to two) configured names
// actually signed in, once one has.
function logAdminAction($pdo, $action, $details = null) {
    try {
        $name = $_SESSION['admin_name'] ?? 'Admin';
        $pdo->prepare('INSERT INTO admin_action_log (admin_name, action, details) VALUES (?, ?, ?)')
            ->execute([$name, $action, $details]);
    } catch (\Throwable $e) {
        error_log('logAdminAction failed: ' . $e->getMessage());
    }
}

// ---------------- round 113: notifications, seat capacity, login log ----------------

// How many seats the car actually has — admin-editable (see
// admin_profile_update's max_seats handling and admin.html's Profile tab),
// read by getSchedule() and handed to every frontend as a top-level
// `max_seats` field so index.html/dashboard.html/admin.html can all size
// their own MAX_SEATS from one place instead of each hardcoding 4. Wrapped
// in try/catch the same way every other new-column read in this file is
// (see admin_app_analytics/App Analytics for the established pattern) so
// an install that hasn't run migrate_v38.php yet just gets the old
// hardcoded default rather than a fatal error.
function currentMaxSeats($pdo) {
    try {
        $v = $pdo->query('SELECT max_seats FROM admin_profile WHERE id = 1')->fetchColumn();
        return $v !== false && $v !== null ? (int)$v : 4;
    } catch (\Throwable $e) {
        return 4;
    }
}

// The in-app notifications feed's one write path — every admin action that
// changes something about ONE specific passenger's own booking or payment
// status calls this instead of sendPushToUser() directly, so the event is
// always recorded here (read by the passenger's own bell icon) whether or
// not a push actually went out. $sendPush lets a caller that's about to
// send its own broadcast push instead (see cancel_trip's notify_all) skip
// the individual push here without also skipping the durable record —
// mirrors cancelPassengerRecord's own existing $sendPush parameter.
// Deliberately NOT used for games/chat/reminder pushes — those already
// have their own affordance (the match itself, the chat thread, a
// scheduled reminder) and aren't "an admin acted on your booking," which
// is what this feed is for.
function notifyUser($pdo, $userId, $title, $body, $sendPush = true) {
    if (empty($userId) || $userId <= 0) return; // no account, or one of the admin's own shadow rows
    try {
        $pdo->prepare('INSERT INTO notifications (user_id, title, body) VALUES (?, ?, ?)')
            ->execute([$userId, $title, $body]);
    } catch (\Throwable $e) {
        // Same "table might not exist yet on an unmigrated install" shrug
        // as everywhere else new-table writes happen in this file — never
        // let a missing migrate_v38.php break the actual admin action
        // (payment confirmed, booking updated, etc.) that triggered this.
        error_log('notifyUser insert failed: ' . $e->getMessage());
    }
    if ($sendPush) sendPushToUser($pdo, $userId, $title, $body);
}

// One row per passenger login — password, a fresh signup (which logs the
// new account straight in), or face lock/WebAuthn — for the admin's new
// "Login activity" tab. Admin logins aren't tracked here (see
// login_history's own schema comment for why); called right after each of
// the four places in this file that establish a passenger session
// (stampUserSessionToken's own call sites are the authoritative list).
function recordLoginHistory($pdo, $userId, $method) {
    try {
        $pdo->prepare('INSERT INTO login_history (user_id, method, ip_address, user_agent) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $method, $_SERVER['REMOTE_ADDR'] ?? null, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255)]);
    } catch (\Throwable $e) {
        error_log('recordLoginHistory failed: ' . $e->getMessage());
    }
}

// ---------------- admin credentials (round 82) ----------------
// Admin login(s) used to live only as plain constants in admin_config.php
// — a PHP file, not a database row, which meant there was no safe way for
// a web action to ever change one (unlike a passenger's password_hash
// column). migrate_v28.php introduces a real `admins` table (id 1/2,
// matching the same admin_slot every WebAuthn/face-lock credential is
// already scoped by, password_hash instead of plaintext) so a real
// in-app "Change password" tool becomes possible.
//
// Both helpers below degrade gracefully on an install that hasn't run
// migrate_v28.php yet — same standing pattern this app already uses for
// payment_submissions/password_reset_requests: the table simply doesn't
// exist (or exists but is still empty, on a brand-new schema.sql import
// nobody has seeded yet), so every caller falls back to admin_config.php's
// original constants exactly as before. Once seeded, admin_config.php's
// password constants are no longer read for login at all.

function adminDbRows($pdo) {
    try {
        return $pdo->query('SELECT id, name, password_hash FROM admins ORDER BY id ASC')->fetchAll();
    } catch (\PDOException $e) {
        return [];
    }
}

// Given a slot (1 or 2) already proven to be this session's admin by some
// other means (a WebAuthn/face credential, not a password), just needs
// the current display name for it — used by both biometric login
// branches below, which never touch a password at all.
function adminDisplayName($pdo, $slot) {
    foreach (adminDbRows($pdo) as $a) {
        if ((int)$a['id'] === $slot) return $a['name'];
    }
    require __DIR__ . '/admin_config.php';
    if ($slot === 2) {
        return (isset($ADMIN_NAME_2) && trim((string)$ADMIN_NAME_2) !== '') ? $ADMIN_NAME_2 : 'Admin 2';
    }
    return (isset($ADMIN_NAME) && trim((string)$ADMIN_NAME) !== '') ? $ADMIN_NAME : 'Admin';
}

// ---------------- weather (Open-Meteo, free, no API key) ----------------
// A passenger's own dashboard shows weather for their drop point — see
// my_weather below. Open-Meteo was picked specifically because it needs
// no signup, no API key, and no per-request cost, matching this app's
// standing "no paid API" rule everywhere else (UPI pay links, wa.me
// messages, and so on). The base URL is its own constant purely so it's
// easy to find/change in one place if that endpoint ever moves.
define('OPEN_METEO_BASE_URL', 'https://api.open-meteo.com/v1/forecast');
// Round 114 — same provider, its separate Air Quality endpoint (also
// keyless, also free, also matching the "no paid API" rule) for the new
// Air Quality "More for you" card. Kept as its own constant for the same
// reason as OPEN_METEO_BASE_URL above.
define('OPEN_METEO_AQI_BASE_URL', 'https://air-quality-api.open-meteo.com/v1/air-quality');
// Fallback coordinates (Kalyani, Nadia) for the Air Quality and Sun & Moon
// cards whenever there's no real per-passenger GPS pin to use yet — either
// a genuine passenger who hasn't pinned a point (see users.drop_lat/lng),
// or the admin's own "More for you" preview, whose shadow account
// (migrate_v36.php) never has one. Weather (my_weather below) simply
// hides itself with no pin; these two default to showing something real
// for this app's own route instead, clearly labelled as the fallback town
// rather than the passenger's own point — see buildAqiPayload()/my_aqi
// and my_sunmoon for where this is actually used.
define('DEFAULT_ROUTE_LAT', 23.1287);
define('DEFAULT_ROUTE_LNG', 88.4392);
define('DEFAULT_ROUTE_LABEL', 'Kalyani');

// A small, dependency-free HTTP GET that returns the decoded JSON body,
// or null on ANY failure (network down, non-200 response, invalid JSON,
// curl not compiled in). Weather is a nice-to-have, never something that
// should be able to break a passenger's dashboard load — every caller
// treats null as "just don't show the card," never as an error to
// surface. Prefers curl (typically more reliable for outbound HTTPS on
// shared hosting); falls back to file_get_contents() if curl isn't
// available. Note for local XAMPP testing specifically: a stock XAMPP
// install sometimes fails outbound HTTPS entirely until php.ini's
// curl.cainfo points at a real CA bundle — a well-known XAMPP quirk
// unrelated to this code, not something to debug here if it comes up.
// $userAgent is optional and null by default (unchanged behavior for every
// existing caller). Round 119's reverse-geocoding lookup (see
// resolveNewsRegion() below) is the one caller that passes a real one —
// Nominatim's own usage policy requires a genuine identifying User-Agent,
// so this stays a separate, honest opt-in rather than a new default.
function httpGetJson($url, $timeoutSec = 6, $userAgent = null) {
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_CONNECTTIMEOUT => $timeoutSec,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => false,
            ];
            if ($userAgent !== null) $opts[CURLOPT_USERAGENT] = $userAgent;
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $ok = $body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
            curl_close($ch);
            if (!$ok) return null;
        } else {
            $header = $userAgent !== null ? "User-Agent: $userAgent\r\n" : '';
            $context = stream_context_create(['http' => ['timeout' => $timeoutSec, 'header' => $header]]);
            $body = @file_get_contents($url, false, $context);
            if ($body === false) return null;
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : null;
    } catch (\Throwable $e) {
        return null;
    }
}

// ---------- Round 119/120: daily regional e-paper (no headline feed) ----------
// The user's own words, across two follow-up rounds: "daily news should be
// updated geolocation wise" → "you can put daily regional news paper only,
// no need highlighted news" → "link all papers to their front page." This
// replaced round 89's original design entirely — there is no more Google
// News headline fetching, no news_cache, no external scheduler for this
// feature at all (that whole "not updating daily" problem is moot now that
// nothing here is cached or scheduled). What's left is simple: resolve the
// passenger's live location to a state (so the right regional paper can be
// shown first), and hand back a short, static list of real newspapers'
// front pages to link out to.
//
// Every URL below is each paper's own plain homepage — verified by
// searching for each paper by name rather than guessing a URL pattern,
// specifically because several guessed "/epaper" sub-paths from the first
// version of this feature came back "page not found." A homepage is far
// less likely to ever 404 than a guessed sub-path, and a paper's homepage
// *is* its front page in every meaningful sense for a reader tapping in
// from outside. A couple of papers (Lokmat, Daily Thanthi, Vijaya
// Karnataka, Malayala Manorama, Gujarat Samachar) do have their own
// confirmed, dedicated e-paper reader site, used here instead since it's
// literally "today's front page" rather than just the general news
// homepage — everyone else uses the plain homepage.
const NOMINATIM_USER_AGENT = 'KC-Carpool/1.0 (small carpool coordination app; https://smartyonline.in/carpool/)';

// Reverse-geocodes a live lat/lng into a state + country via OpenStreetMap's
// free, keyless Nominatim service, with a long-lived DB cache
// (geo_region_cache, added by migrate_v41.php) keyed on the position
// rounded to 1 decimal degree (~11km — plenty precise for "which state,"
// and coarse enough that this app's whole passenger base likely shares
// just a handful of cache rows) — both to avoid re-asking Nominatim on
// every dashboard load and to respect its usage policy (a real
// identifying User-Agent, no hammering it with repeat requests for the
// same place: https://operations.osmfoundation.org/policies/nominatim/).
// Returns null on any failure (network down, unparseable response,
// migration not run yet) — the caller treats that exactly like "no live
// location was given at all," falling back to West Bengal.
function resolveNewsRegion($pdo, $lat, $lng) {
    $latR = round($lat, 1);
    $lngR = round($lng, 1);
    try {
        $stmt = $pdo->prepare('SELECT state, country, country_code FROM geo_region_cache WHERE lat_rounded = ? AND lng_rounded = ?');
        $stmt->execute([$latR, $lngR]);
        $row = $stmt->fetch();
        if ($row) return $row;
    } catch (PDOException $e) {
        return null; // migrate_v41.php not run yet — treat exactly like "couldn't resolve"
    }

    $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=' . urlencode($lat) . '&lon=' . urlencode($lng) . '&zoom=8&addressdetails=1';
    $data = httpGetJson($url, 6, NOMINATIM_USER_AGENT);
    $addr = $data['address'] ?? null;
    if (!is_array($addr)) return null;

    $state = $addr['state'] ?? null;
    $country = $addr['country'] ?? null;
    $countryCode = isset($addr['country_code']) ? strtoupper($addr['country_code']) : null;
    if (!$state || !$countryCode) return null;

    $result = ['state' => $state, 'country' => $country, 'country_code' => $countryCode];
    try {
        $ins = $pdo->prepare(
            'INSERT INTO geo_region_cache (lat_rounded, lng_rounded, state, country, country_code, resolved_at) VALUES (?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE state = VALUES(state), country = VALUES(country), country_code = VALUES(country_code), resolved_at = VALUES(resolved_at)'
        );
        $ins->execute([$latR, $lngR, $state, $country, $countryCode]);
    } catch (PDOException $e) {
        // Cache write failing (migration not run) doesn't stop this lookup
        // from still being useful for the request that's using it right now.
    }
    return $result;
}

// Round 121 — "in weather tab also show your current location." The
// Weather card already knew *whether* a reading was the passenger's live
// position vs. their saved drop point (is_current_location, round 118),
// but only ever labelled the live case with the generic "Your current
// location" text — never an actual place name, because a raw GPS fix by
// itself is just numbers. This reverse-geocodes that fix into a short,
// human-readable locality name (e.g. "Kalyani" or "Salt Lake, Kolkata")
// via the same free, keyless Nominatim service resolveNewsRegion() above
// already uses — but at a finer cache resolution (~1.1km vs. that
// function's ~11km state-level rounding, since a locality name needs to
// be far more specific than "which state") and reading a
// neighbourhood/city/town level of detail instead of just state/country.
// Cached in its own geo_locality_cache table (migrate_v42.php) so repeat
// lookups from roughly the same spot never re-ask Nominatim. Returns null
// on any failure — same as resolveNewsRegion(), the caller falls back to
// the older generic "Your current location" label rather than showing
// nothing.
function resolveLocalityLabel($pdo, $lat, $lng) {
    $latR = round($lat, 2);
    $lngR = round($lng, 2);
    try {
        $stmt = $pdo->prepare('SELECT label FROM geo_locality_cache WHERE lat_rounded = ? AND lng_rounded = ?');
        $stmt->execute([$latR, $lngR]);
        $row = $stmt->fetch();
        if ($row) return $row['label'];
    } catch (PDOException $e) {
        return null; // migrate_v42.php not run yet — treat exactly like "couldn't resolve"
    }

    $url = 'https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=' . urlencode($lat) . '&lon=' . urlencode($lng) . '&zoom=14&addressdetails=1';
    $data = httpGetJson($url, 6, NOMINATIM_USER_AGENT);
    $addr = $data['address'] ?? null;
    if (!is_array($addr)) return null;

    // Prefer a proper city/town/village name; a suburb name alone (with no
    // city/town in the response) is still specific enough to be useful.
    $locality = $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $addr['suburb'] ?? $addr['county'] ?? null;
    if (!$locality) return null;
    // A suburb that's meaningfully different from the locality itself adds
    // real detail ("Salt Lake, Kolkata"); skip it when it's redundant
    // (already the field that was just used, or missing).
    $suburb = $addr['suburb'] ?? null;
    $label = ($suburb && $suburb !== $locality) ? "{$suburb}, {$locality}" : $locality;

    try {
        $ins = $pdo->prepare(
            'INSERT INTO geo_locality_cache (lat_rounded, lng_rounded, label, resolved_at) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE label = VALUES(label), resolved_at = VALUES(resolved_at)'
        );
        $ins->execute([$latR, $lngR, $label]);
    } catch (PDOException $e) {
        // Cache write failing (migration not run) doesn't stop this lookup
        // from still being useful for the request that's using it right now.
    }
    return $label;
}

const NATIONAL_EPAPERS = [
    ['name' => 'Times of India', 'lang' => 'en', 'url' => 'https://timesofindia.indiatimes.com/'],
    ['name' => 'The Hindu', 'lang' => 'en', 'url' => 'https://www.thehindu.com/'],
    ['name' => 'Hindustan Times', 'lang' => 'en', 'url' => 'https://www.hindustantimes.com/'],
];
const STATE_EPAPERS = [
    'West Bengal' => [
        ['name' => 'Anandabazar Patrika', 'lang' => 'bn', 'url' => 'https://www.anandabazar.com/'],
        ['name' => 'Bartaman Patrika', 'lang' => 'bn', 'url' => 'https://bartamanpatrika.com/'],
        ['name' => 'Ei Samay', 'lang' => 'bn', 'url' => 'https://eisamay.com/'],
    ],
    'Maharashtra' => [
        ['name' => 'Loksatta', 'lang' => 'mr', 'url' => 'https://www.loksatta.com/'],
        ['name' => 'Lokmat', 'lang' => 'mr', 'url' => 'https://epaper.lokmat.com/'],
    ],
    'Tamil Nadu' => [
        ['name' => 'Dinamalar', 'lang' => 'ta', 'url' => 'https://www.dinamalar.com/'],
        ['name' => 'Daily Thanthi', 'lang' => 'ta', 'url' => 'https://epaper.dailythanthi.com/'],
    ],
    'Karnataka' => [
        ['name' => 'Vijaya Karnataka', 'lang' => 'kn', 'url' => 'https://www.vijaykarnatakaepaper.com/'],
        ['name' => 'Prajavani', 'lang' => 'kn', 'url' => 'https://www.prajavani.net/'],
    ],
    'Kerala' => [
        ['name' => 'Malayala Manorama', 'lang' => 'ml', 'url' => 'https://epaper.manoramaonline.com/'],
        ['name' => 'Mathrubhumi', 'lang' => 'ml', 'url' => 'https://www.mathrubhumi.com/'],
    ],
    'Andhra Pradesh' => [['name' => 'Eenadu', 'lang' => 'te', 'url' => 'https://www.eenadu.net/']],
    'Telangana' => [['name' => 'Eenadu', 'lang' => 'te', 'url' => 'https://www.eenadu.net/']],
    'Gujarat' => [['name' => 'Gujarat Samachar', 'lang' => 'gu', 'url' => 'https://epaper.gujaratsamachar.com/']],
    'Punjab' => [['name' => 'Punjab Kesari', 'lang' => 'pa', 'url' => 'https://www.punjabkesari.in/']],
    'Delhi' => [['name' => 'Dainik Jagran', 'lang' => 'hi', 'url' => 'https://www.jagran.com/']],
    'Uttar Pradesh' => [['name' => 'Dainik Jagran', 'lang' => 'hi', 'url' => 'https://www.jagran.com/']],
    'Bihar' => [['name' => 'Dainik Jagran', 'lang' => 'hi', 'url' => 'https://www.jagran.com/']],
];
function epapersForRegion($stateName) {
    $regional = ($stateName && isset(STATE_EPAPERS[$stateName])) ? STATE_EPAPERS[$stateName] : [];
    return array_merge($regional, NATIONAL_EPAPERS);
}

// Round 123 — "in more for you can you add daily need applications and
// essential application link as essentials(sub folder)." A short,
// curated, static list of well-known everyday-India app/service links
// (grouped by category) — same "just a plain outbound link, nothing
// hosted or embedded here" shape the e-paper list above already uses, not
// a live feed or anything user-editable per passenger. Every URL is each
// service's own official homepage, chosen the same way round 120
// re-picked e-paper links after that round's guessed sub-paths 404'd:
// prefer a stable, official homepage over a deep link that could move or
// break later. See case 'my_essentials' below, gated behind
// admin_profile.essentials_published like every other "More for you" card.
const ESSENTIAL_APPS = [
    ['name' => 'WhatsApp', 'category' => 'Communication', 'url' => 'https://www.whatsapp.com/'],
    ['name' => 'Google Maps', 'category' => 'Navigation', 'url' => 'https://maps.google.com/'],
    ['name' => 'PhonePe', 'category' => 'UPI payments', 'url' => 'https://www.phonepe.com/'],
    ['name' => 'Google Pay', 'category' => 'UPI payments', 'url' => 'https://pay.google.com/intl/en_in/about/'],
    ['name' => 'Paytm', 'category' => 'UPI payments', 'url' => 'https://paytm.com/'],
    ['name' => 'IRCTC (train tickets)', 'category' => 'Travel', 'url' => 'https://www.irctc.co.in/'],
    ['name' => 'Uber', 'category' => 'Travel', 'url' => 'https://www.uber.com/in/en/'],
    ['name' => 'Ola', 'category' => 'Travel', 'url' => 'https://www.olacabs.com/'],
    ['name' => 'DigiLocker', 'category' => 'Government & ID', 'url' => 'https://www.digilocker.gov.in/'],
    ['name' => 'Aadhaar / mAadhaar', 'category' => 'Government & ID', 'url' => 'https://uidai.gov.in/'],
];

// ---------- Entertainment: Web series / Movies this week (round 102) ----------
// Pulled from The Movie Database (TMDB)'s free API — this app's own
// "no paid API" rule stays intact (TMDB costs nothing), but unlike
// Open-Meteo/Google News above, TMDB does need a self-obtained free API
// key — see movies_config.php.example for the sign-up steps — so this
// whole feature simply does nothing (my_movies returns empty scopes,
// refresh_movies replies "not configured") until that one-time setup is
// done, same "safe by default, not silently broken" shape as
// cron_config.php's own placeholder secret.
const TMDB_BASE_URL = 'https://api.themoviedb.org/3';
const TMDB_IMAGE_BASE = 'https://image.tmdb.org/t/p/w342'; // TMDB's image CDN is public — no key needed just to load a poster
const ENTERTAINMENT_LANGUAGES = ['hi' => 'Hindi', 'bn' => 'Bengali', 'en' => 'English'];
// Kept small and PER LANGUAGE (not one shared pool sorted by popularity)
// so a language TMDB simply has more data for — usually English, often
// Hindi — can never crowd a thinner one like Bengali out of the list
// entirely.
const ENTERTAINMENT_PER_LANGUAGE = 6;

// A GET against TMDB's v3 API — same "return null on ANY failure, never
// throw" discipline as httpGetJson() above (which this just wraps), since
// this whole feature is a nice-to-have that must never be able to break a
// passenger's dashboard or take down the other scope in refresh_movies.
function tmdbGet($path, $params, $apiKey) {
    $params['api_key'] = $apiKey;
    return httpGetJson(TMDB_BASE_URL . $path . '?' . http_build_query($params), 8);
}

// Monday-Sunday of the current calendar week, server time. Deliberately a
// plain, independent definition of "this week" — not the same concept as
// this app's own carpool-schedule week (anchored to whichever day is
// soonest-published, used for the Seats/Collection tabs elsewhere), which
// has nothing to do with when a movie or show actually released.
function currentCalendarWeekRange() {
    $today = new DateTime('today');
    $dow = (int)$today->format('N'); // 1 (Mon) .. 7 (Sun)
    $monday = (clone $today)->modify('-' . ($dow - 1) . ' days');
    $sunday = (clone $monday)->modify('+6 days');
    return [$monday->format('Y-m-d'), $sunday->format('Y-m-d')];
}

// Trims a synopsis to a scannable length for a small card, breaking on a
// word boundary rather than mid-word. Never touches text that already
// fits.
function briefText($text, $maxLen = 200) {
    $text = trim((string)$text);
    if ($text === '') return '';
    if (mb_strlen($text) <= $maxLen) return $text;
    $cut = mb_substr($text, 0, $maxLen);
    $lastSpace = mb_strrpos($cut, ' ');
    if ($lastSpace !== false) $cut = mb_substr($cut, 0, $lastSpace);
    return rtrim($cut, " .,;:-") . '…';
}

// Where a title can actually be watched in India right now — TMDB's
// watch/providers endpoint (sourced from JustWatch), region 'IN'. Prefers
// a flatrate (subscription) provider, since that's what "which OTT"
// almost always means when deciding what to watch; falls back to
// ads/free/rent/buy only if there's no subscription option at all.
// Returns null — never a guess — if India has no provider data for this
// title (a real, known gap for small India-only regional platforms like
// Hoichoi; see movies_config.php.example).
function tmdbWatchProviderLabel($mediaType, $id, $apiKey) {
    $data = tmdbGet("/$mediaType/$id/watch/providers", [], $apiKey);
    $in = $data['results']['IN'] ?? null;
    if (!$in) return null;
    foreach (['flatrate', 'ads', 'free', 'rent', 'buy'] as $tier) {
        if (!empty($in[$tier][0]['provider_name'])) return $in[$tier][0]['provider_name'];
    }
    return null;
}

// Movies only (a web series is never "in a movie hall") — TMDB's
// per-country release-dates endpoint. Type 2/3 are both "Theatrical"
// (limited/wide release). If India has one of those on record within the
// last ~45 days (still plausibly showing) or up to a week ahead (about to
// open), this movie counts as genuinely in cinemas right now rather than
// only ever a streaming title. A deliberately loose window since this app
// has no way to know any specific film's actual theatrical run length.
function tmdbInMovieHall($id, $apiKey) {
    $data = tmdbGet("/movie/$id/release_dates", [], $apiKey);
    $in = null;
    foreach (($data['results'] ?? []) as $r) {
        if (($r['iso_3166_1'] ?? '') === 'IN') { $in = $r; break; }
    }
    if (!$in || empty($in['release_dates'])) return false;
    $today = new DateTime('today');
    foreach ($in['release_dates'] as $rd) {
        if (!in_array((int)($rd['type'] ?? 0), [2, 3], true)) continue;
        $dateStr = substr((string)($rd['release_date'] ?? ''), 0, 10);
        if ($dateStr === '') continue;
        try { $rDate = new DateTime($dateStr); } catch (\Throwable $e) { continue; }
        $diffDays = (int)$today->diff($rDate)->format('%r%a');
        if ($diffDays <= 7 && $diffDays >= -45) return true;
    }
    return false;
}

// One media type ('movie' or 'tv'), across all three languages — "this
// week" first (genuinely new releases, sorted by popularity), topped up
// with whatever's currently popular in that language if the week itself
// came up thin. Bengali especially can have few or zero brand-new titles
// some weeks; without this fallback that language's list would just look
// broken/empty rather than "quiet week," which is exactly the "rolling:
// new + trending" behavior chosen for this feature. Deduplicates by TMDB
// id across the two passes. Every per-title enrichment call
// (poster/overview come free with the discover response itself; the
// platform/cinema badge needs one extra call) is best-effort — a single
// title's enrichment failing just means that one title shows with no
// platform badge, never drops the whole list.
function fetchTmdbCategory($mediaType, $apiKey) {
    [$weekStart, $weekEnd] = currentCalendarWeekRange();
    $dateField = $mediaType === 'movie' ? 'primary_release_date' : 'first_air_date';
    $titleField = $mediaType === 'movie' ? 'title' : 'name';
    $items = [];
    foreach (ENTERTAINMENT_LANGUAGES as $langCode => $langLabel) {
        $seen = [];
        $picked = [];
        $thisWeek = tmdbGet("/discover/$mediaType", [
            'with_original_language' => $langCode,
            'region' => 'IN',
            "$dateField.gte" => $weekStart,
            "$dateField.lte" => $weekEnd,
            'sort_by' => 'popularity.desc',
            'page' => 1,
        ], $apiKey);
        foreach (($thisWeek['results'] ?? []) as $r) {
            if (count($picked) >= ENTERTAINMENT_PER_LANGUAGE) break;
            if (empty($r['id']) || isset($seen[$r['id']])) continue;
            $seen[$r['id']] = true;
            $picked[] = $r;
        }
        if (count($picked) < ENTERTAINMENT_PER_LANGUAGE) {
            $popular = tmdbGet("/discover/$mediaType", [
                'with_original_language' => $langCode,
                'region' => 'IN',
                'sort_by' => 'popularity.desc',
                'page' => 1,
            ], $apiKey);
            foreach (($popular['results'] ?? []) as $r) {
                if (count($picked) >= ENTERTAINMENT_PER_LANGUAGE) break;
                if (empty($r['id']) || isset($seen[$r['id']])) continue;
                $seen[$r['id']] = true;
                $picked[] = $r;
            }
        }
        foreach ($picked as $r) {
            $platformLabel = null;
            $platformType = null;
            if ($mediaType === 'movie' && tmdbInMovieHall((int)$r['id'], $apiKey)) {
                $platformType = 'theatrical';
                $platformLabel = 'In Movie Hall';
            } else {
                $ott = tmdbWatchProviderLabel($mediaType, (int)$r['id'], $apiKey);
                if ($ott) { $platformType = 'ott'; $platformLabel = $ott; }
            }
            $items[] = [
                'tmdb_id' => (int)$r['id'],
                'title' => (string)($r[$titleField] ?? ''),
                'language' => $langCode,
                'language_label' => $langLabel,
                'overview' => briefText($r['overview'] ?? ''),
                'poster_url' => !empty($r['poster_path']) ? TMDB_IMAGE_BASE . $r['poster_path'] : null,
                'release_date' => (string)($r[$dateField] ?? ''),
                'platform_label' => $platformLabel,
                'platform_type' => $platformType,
            ];
        }
    }
    return $items;
}

// ---------- Games / Daily Trivia (round 90) ----------
// See game_matches/trivia_questions/trivia_attempts/engagement_log in
// schema.sql for the full design rationale.

// Logs a passenger actually opening Weather/Daily news/Games (never the
// silent background prefetch loadWeather()/loadNews() already do on
// every dashboard load — only called from the frontend's 'log_engagement'
// action, fired when a passenger navigates into one of those screens, or
// from inside a Games action when something concrete happens) for the
// admin's own Engagement tab. Deliberately never lets a missing
// engagement_log table (pre-migration) or any other failure here break
// whatever real feature actually triggered the call — same "never let a
// nice-to-have break the main thing" spirit as sendPushToUser().
function logEngagement($pdo, $userId, $section, $detail = null) {
    try {
        $pdo->prepare('INSERT INTO engagement_log (user_id, section, detail) VALUES (?, ?, ?)')
            ->execute([$userId, $section, $detail]);
    } catch (\Throwable $e) {
        // Swallowed on purpose — see comment above.
    }
}

// Board positions, 0-8, left-to-right/top-to-bottom:
//   0 1 2
//   3 4 5
//   6 7 8
const TICTACTOE_WIN_LINES = [
    [0, 1, 2], [3, 4, 5], [6, 7, 8], // rows
    [0, 3, 6], [1, 4, 7], [2, 5, 8], // columns
    [0, 4, 8], [2, 4, 6],            // diagonals
];
// Returns 'X'/'O' if that symbol just won, 'draw' if the board is full
// with no winner, or null if the match should simply continue.
function tictactoeWinner($board) {
    foreach (TICTACTOE_WIN_LINES as [$a, $b, $c]) {
        if ($board[$a] !== '-' && $board[$a] === $board[$b] && $board[$b] === $board[$c]) {
            return $board[$a];
        }
    }
    return (strpos($board, '-') === false) ? 'draw' : null;
}

// Small shared helpers for the group games below (Trivia Room, Word
// Chain, Poll / "This or That") — every group-room action starts by
// loading the room and checking the caller is actually part of it, so
// this is factored out once rather than repeated in every case.
function loadGroupRoom($pdo, $roomId) {
    $stmt = $pdo->prepare('SELECT * FROM game_rooms WHERE id = ?');
    $stmt->execute([$roomId]);
    $room = $stmt->fetch();
    return $room ?: null;
}
// Any status (invited/joined/declined) — callers that need "joined
// specifically" check ->['status'] themselves; this just answers
// "is this passenger part of this room at all."
function groupRoomPlayerRow($pdo, $roomId, $uid) {
    $stmt = $pdo->prepare('SELECT * FROM game_room_players WHERE room_id = ? AND user_id = ?');
    $stmt->execute([$roomId, $uid]);
    $row = $stmt->fetch();
    return $row ?: null;
}
// Joined players only, in turn order (word_chain relies on this order;
// the other two types just use it as a stable player list).
function groupRoomJoinedPlayers($pdo, $roomId) {
    $stmt = $pdo->prepare(
        "SELECT p.*, u.name AS user_name FROM game_room_players p
         JOIN users u ON u.id = p.user_id
         WHERE p.room_id = ? AND p.status = 'joined'
         ORDER BY p.turn_order ASC, p.id ASC"
    );
    $stmt->execute([$roomId]);
    return $stmt->fetchAll();
}

// The 5 questions every passenger sees on a given calendar date — the
// same 5 for everyone, the way a real "daily quiz" should read. Picked
// deterministically by sorting each active question's id by
// md5(id-date) rather than PHP's shuffle()/array_rand(), since those
// have used a real CSPRNG (not affected by mt_srand()) since PHP 7.1 and
// can't be seeded to repeat the same "random" order for the same date.
function todaysTriviaQuestionIds($pdo) {
    $ids = $pdo->query('SELECT id FROM trivia_questions WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return [];
    $dateSeed = date('Y-m-d');
    usort($ids, function ($a, $b) use ($dateSeed) {
        return strcmp(md5($a . '-' . $dateSeed), md5($b . '-' . $dateSeed));
    });
    return array_slice($ids, 0, min(5, count($ids)));
}

// WMO weather codes — the standard Open-Meteo's current_weather.weathercode
// uses — mapped to [label, severity, precaution]. severity drives the
// dashboard card's colour ('ok' plain, 'caution' amber, 'warning' red);
// precaution is null for anything that doesn't need one. Codes with no
// real-world relevance for this route (heavy snow, etc.) are still
// mapped rather than omitted, since users.drop_lat/lng could in
// principle be pinned anywhere.
function weatherCodeInfo($code) {
    $map = [
        0 => ['Clear sky', 'ok', null],
        1 => ['Mainly clear', 'ok', null],
        2 => ['Partly cloudy', 'ok', null],
        3 => ['Overcast', 'ok', null],
        45 => ['Fog', 'caution', 'Visibility may be reduced — allow extra travel time.'],
        48 => ['Depositing rime fog', 'caution', 'Visibility may be reduced — allow extra travel time.'],
        51 => ['Light drizzle', 'caution', 'Carry an umbrella.'],
        53 => ['Moderate drizzle', 'caution', 'Carry an umbrella.'],
        55 => ['Dense drizzle', 'warning', 'Carry an umbrella — steady rain expected.'],
        56 => ['Light freezing drizzle', 'warning', 'Roads may be slippery — take care underfoot.'],
        57 => ['Dense freezing drizzle', 'warning', 'Roads may be slippery — take care underfoot.'],
        61 => ['Slight rain', 'caution', 'Carry an umbrella.'],
        63 => ['Moderate rain', 'warning', 'Carry an umbrella or raincoat — roads may be slippery.'],
        65 => ['Heavy rain', 'warning', 'Carry a raincoat and waterproof footwear — roads may be slippery and travel could be delayed.'],
        66 => ['Light freezing rain', 'warning', 'Roads may be icy — take extra care.'],
        67 => ['Heavy freezing rain', 'warning', 'Roads may be icy — take extra care.'],
        71 => ['Slight snow fall', 'warning', 'Dress warmly — travel may be delayed.'],
        73 => ['Moderate snow fall', 'warning', 'Dress warmly — travel may be delayed.'],
        75 => ['Heavy snow fall', 'warning', 'Dress warmly — travel may be significantly delayed.'],
        77 => ['Snow grains', 'caution', 'Dress warmly.'],
        80 => ['Slight rain showers', 'caution', 'Carry an umbrella.'],
        81 => ['Moderate rain showers', 'warning', 'Carry a raincoat — roads may be slippery.'],
        82 => ['Violent rain showers', 'warning', 'Carry a raincoat and waterproof footwear — roads may be slippery and travel could be delayed.'],
        85 => ['Slight snow showers', 'warning', 'Dress warmly — travel may be delayed.'],
        86 => ['Heavy snow showers', 'warning', 'Dress warmly — travel may be significantly delayed.'],
        95 => ['Thunderstorm', 'warning', 'Avoid open areas, carry rain gear, and expect possible delays.'],
        96 => ['Thunderstorm with slight hail', 'warning', 'Avoid open areas, carry rain gear, and expect possible delays — hail reported.'],
        99 => ['Thunderstorm with heavy hail', 'warning', 'Avoid open areas, carry rain gear, and expect possible delays — heavy hail reported.'],
    ];
    return $map[$code] ?? ['Unknown conditions', 'ok', null];
}

// Turns Open-Meteo's current_weather block into exactly what the
// dashboard card renders — a couple of extra checks (heat, wind) that
// the weather code alone doesn't capture are folded in here too, so the
// frontend never has to know anything about weather codes or thresholds,
// only how to display a temperature, a condition label, and a list of
// precaution strings.
function buildWeatherPayload($currentWeather) {
    $code = isset($currentWeather['weathercode']) ? (int)$currentWeather['weathercode'] : -1;
    $temp = isset($currentWeather['temperature']) ? (float)$currentWeather['temperature'] : null;
    $wind = isset($currentWeather['windspeed']) ? (float)$currentWeather['windspeed'] : null;

    [$label, $severity, $precaution] = weatherCodeInfo($code);
    $precautions = $precaution ? [$precaution] : [];

    $rank = ['ok' => 0, 'caution' => 1, 'warning' => 2];
    if ($temp !== null && $temp >= 38) {
        $precautions[] = 'Very hot — stay hydrated and avoid direct sun where possible.';
        if ($rank[$severity] < $rank['caution']) $severity = 'caution';
    }
    if ($wind !== null && $wind >= 40) {
        $precautions[] = 'Windy conditions — secure loose items.';
        if ($rank[$severity] < $rank['caution']) $severity = 'caution';
    }

    return [
        'available' => true,
        'temperature_c' => $temp,
        'windspeed_kmh' => $wind,
        'condition' => $label,
        'severity' => $severity,
        'precautions' => $precautions,
    ];
}

// Round 114 — US AQI breakpoints (the same scale Open-Meteo's
// current.us_aqi returns), mapped to a label/severity/precaution exactly
// like weatherCodeInfo() above, so the Air Quality card can reuse the same
// card styling (severity-ok/caution/warning) the Weather card already has.
function aqiInfo($aqi) {
    if ($aqi === null) return ['Unknown', 'ok', null];
    if ($aqi <= 50) return ['Good', 'ok', null];
    if ($aqi <= 100) return ['Moderate', 'ok', null];
    if ($aqi <= 150) return ['Unhealthy for sensitive groups', 'caution', 'If you have asthma or a heart/lung condition, consider limiting time with windows down.'];
    if ($aqi <= 200) return ['Unhealthy', 'warning', 'Consider keeping car windows up and AC on recirculate for the drive.'];
    if ($aqi <= 300) return ['Very unhealthy', 'warning', 'Keep car windows up; a mask is worth considering if you are outside the car for long.'];
    return ['Hazardous', 'warning', 'Avoid time outside the car where possible today.'];
}

// Turns Open-Meteo's air-quality `current` block into what the Air
// Quality card renders. Mirrors buildWeatherPayload()'s shape (available/
// severity/precautions) on purpose, so the frontend's card styling is
// identical between the two — only the numbers and labels differ.
function buildAqiPayload($current, $pointLabel, $isFallback) {
    $aqi = isset($current['us_aqi']) ? (int)$current['us_aqi'] : null;
    $pm25 = isset($current['pm2_5']) ? (float)$current['pm2_5'] : null;
    [$label, $severity, $precaution] = aqiInfo($aqi);
    return [
        'available' => true,
        'aqi' => $aqi,
        'pm2_5' => $pm25,
        'condition' => $label,
        'severity' => $severity,
        'precautions' => $precaution ? [$precaution] : [],
        'point_label' => $pointLabel,
        'is_fallback' => $isFallback,
    ];
}

// Moon phase from a plain calendar date — a well-known, dependency-free
// approximation (average synodic month of 29.53058867 days measured from
// a known new moon), not a full ephemeris — plenty accurate for "which of
// the 8 phases is tonight," which is all this card claims to show. No
// external API needed, matching this app's standing "no paid/external
// service unless it genuinely can't be computed locally" preference.
function moonPhaseInfo($date) {
    $known_new_moon = strtotime('2000-01-06 18:14:00 UTC');
    $synodic_month = 29.53058867;
    $days_since = (strtotime($date . ' 12:00:00 UTC') - $known_new_moon) / 86400;
    $phase = fmod($days_since, $synodic_month);
    if ($phase < 0) $phase += $synodic_month;
    $frac = $phase / $synodic_month; // 0 = new moon, 0.5 = full moon
    $phases = [
        [0.02165, 'New Moon', '🌑'],
        [0.2284, 'Waxing Crescent', '🌒'],
        [0.2716, 'First Quarter', '🌓'],
        [0.4784, 'Waxing Gibbous', '🌔'],
        [0.5216, 'Full Moon', '🌕'],
        [0.7284, 'Waning Gibbous', '🌖'],
        [0.7716, 'Last Quarter', '🌗'],
        [0.9784, 'Waning Crescent', '🌘'],
        [1.0, 'New Moon', '🌑'],
    ];
    foreach ($phases as [$upTo, $name, $emoji]) {
        if ($frac <= $upTo) return ['name' => $name, 'emoji' => $emoji, 'illumination_pct' => round((1 - cos($frac * 2 * M_PI)) / 2 * 100)];
    }
    return ['name' => 'New Moon', 'emoji' => '🌑', 'illumination_pct' => 0];
}

// ---------- Daily Sudoku puzzle (round 114) ----------
// Generated entirely by this app's own PHP — no external API, no key, no
// per-request cost — and seeded by the calendar date so every passenger
// who opens it on a given day gets the exact same puzzle, same spirit as
// todaysTriviaQuestionIds() above for Daily Trivia. A fresh solved grid is
// built with a randomized backtracking filler, then a fixed number of
// cells are blanked out to make the puzzle; both the puzzle and the
// solution are cached in daily_puzzles so every subsequent request for
// that date (and the eventual 'puzzle_submit' check) reads the same grid
// rather than regenerating a different one.
function sudokuValidPlacement($grid, $row, $col, $num) {
    for ($i = 0; $i < 9; $i++) {
        if ($grid[$row][$i] === $num || $grid[$i][$col] === $num) return false;
    }
    $boxRow = intdiv($row, 3) * 3;
    $boxCol = intdiv($col, 3) * 3;
    for ($r = 0; $r < 3; $r++) {
        for ($c = 0; $c < 3; $c++) {
            if ($grid[$boxRow + $r][$boxCol + $c] === $num) return false;
        }
    }
    return true;
}
function sudokuFill(&$grid, $pos = 0) {
    if ($pos === 81) return true;
    $row = intdiv($pos, 9);
    $col = $pos % 9;
    if ($grid[$row][$col] !== 0) return sudokuFill($grid, $pos + 1);
    $nums = range(1, 9);
    shuffle($nums);
    foreach ($nums as $num) {
        if (sudokuValidPlacement($grid, $row, $col, $num)) {
            $grid[$row][$col] = $num;
            if (sudokuFill($grid, $pos + 1)) return true;
            $grid[$row][$col] = 0;
        }
    }
    return false;
}
// Generates one puzzle deterministically for $date — seeds PHP's RNG from
// the date string itself so the same date always produces the same
// puzzle/solution pair even across different requests or servers, without
// needing to persist a seed anywhere (the cache table is still what
// actually makes repeat requests fast and consistent; this determinism is
// a belt-and-braces second guarantee).
function generateDailySudoku($date) {
    mt_srand(crc32($date));
    $solution = array_fill(0, 9, array_fill(0, 9, 0));
    sudokuFill($solution);
    // 40 blanked-out cells ≈ a moderate difficulty — enough of a puzzle to
    // be worth solving without needing a real solver-uniqueness check,
    // which is overkill for a casual daily time-pass rather than a
    // competitive puzzle product.
    $puzzle = $solution;
    $cellsToBlank = 40;
    $positions = range(0, 80);
    shuffle($positions);
    for ($i = 0; $i < $cellsToBlank; $i++) {
        $pos = $positions[$i];
        $puzzle[intdiv($pos, 9)][$pos % 9] = 0;
    }
    mt_srand(); // restore non-deterministic randomness for everything else
    return ['grid' => $puzzle, 'solution' => $solution];
}
// Reads today's cached puzzle, generating and caching it on first request
// for that date — exactly the "compute/fetch once, everyone reads the
// cache" shape news_cache/movies_cache already use, just computed locally
// instead of fetched from an outside source.
function getOrCreateDailyPuzzle($pdo, $date) {
    $stmt = $pdo->prepare('SELECT grid_json, solution_json FROM daily_puzzles WHERE puzzle_date = ?');
    $stmt->execute([$date]);
    $row = $stmt->fetch();
    if ($row) {
        return ['grid' => json_decode($row['grid_json'], true), 'solution' => json_decode($row['solution_json'], true)];
    }
    $puzzle = generateDailySudoku($date);
    try {
        $pdo->prepare('INSERT INTO daily_puzzles (puzzle_date, grid_json, solution_json) VALUES (?, ?, ?)')
            ->execute([$date, json_encode($puzzle['grid']), json_encode($puzzle['solution'])]);
    } catch (\Throwable $e) {
        // Two requests racing to generate the same date's first puzzle —
        // whichever lost the INSERT just uses the grid it already built in
        // memory; both are the same puzzle anyway since generateDailySudoku()
        // is seeded deterministically from the date.
    }
    return $puzzle;
}

// Applies every passenger's standing "book me every <weekday> <leg>" rule
// (recurring_requests) that matches a day that was just created — called
// right after add_day/generate_week insert a new row. This creates an
// ordinary pending 'new' request, exactly as if the passenger had opened
// the app and asked for that date/leg themselves the moment it appeared —
// it still goes through the normal admin-review flow (Assign/Tentative/
// Decline), this just saves the passenger from having to remember to ask
// every week. Skips anyone who already has ANY request (any status) or an
// actual confirmed seat for this exact date+leg, so re-running this (or a
// passenger who separately requested/was booked) never creates a
// duplicate — and, importantly, so a rule already declined once for a
// specific date doesn't get silently re-requested by this.
function applyRecurringRequests($pdo, $dayId, $date) {
    try {
        $weekday = $GLOBALS['WEEKDAY_KEYS'][(int)(new DateTime($date))->format('w')];
        $rules = $pdo->prepare('SELECT user_id, leg FROM recurring_requests WHERE weekday = ? AND active = 1');
        $rules->execute([$weekday]);
        foreach ($rules->fetchAll() as $rule) {
            $dup = $pdo->prepare('SELECT 1 FROM requests WHERE user_id = ? AND date = ? AND leg = ? LIMIT 1');
            $dup->execute([$rule['user_id'], $date, $rule['leg']]);
            if ($dup->fetch()) continue;
            $confirmedDup = $pdo->prepare('SELECT 1 FROM passengers WHERE day_id = ? AND leg = ? AND user_id = ? LIMIT 1');
            $confirmedDup->execute([$dayId, $rule['leg'], $rule['user_id']]);
            if ($confirmedDup->fetch()) continue;
            $pdo->prepare(
                "INSERT INTO requests (user_id, date, leg, type, note, created_by) VALUES (?, ?, ?, 'new', 'Auto-requested from a saved recurring booking.', 'passenger')"
            )->execute([$rule['user_id'], $date, $rule['leg']]);
        }
    } catch (\Throwable $e) {
        // A recurring-request hiccup should never stop the day itself from
        // being created — log and move on.
        error_log('applyRecurringRequests failed: ' . $e->getMessage());
    }
}

// Called right after a confirmed/tentative seat is actually removed
// (remove_passenger, or a passenger's own cancel ticket being acted on) —
// checks whether that leg now has room again, and if so auto-assigns the
// single oldest still-pending 'new' request for that exact day+leg, the
// same way a manual "Assign" would. This is the "auto-promote" half of the
// waitlist: a pending request for a full leg was never rejected or held
// in a separate status, it just sits as an ordinary pending request (the
// admin's Requests tab labels it "Waitlisted — leg full" client-side by
// comparing counts) until either the admin manually assigns it or a seat
// frees up here. Seat capacity is read from currentMaxSeats() (round 113 —
// the admin's own configurable "seats per car" setting) rather than a
// hardcoded number, same as everywhere else in this file that checks a leg
// against capacity.
function tryAutoPromoteWaitlist($pdo, $dayId, $leg) {
    try {
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM passengers WHERE day_id = ? AND leg = ?');
        $countStmt->execute([$dayId, $leg]);
        if ((int)$countStmt->fetchColumn() >= currentMaxSeats($pdo)) return;

        $dayStmt = $pdo->prepare('SELECT date FROM days WHERE id = ?');
        $dayStmt->execute([$dayId]);
        $date = $dayStmt->fetchColumn();
        if ($date === false) return;

        $oldest = $pdo->prepare(
            "SELECT r.*, u.name AS user_name, u.default_rate FROM requests r JOIN users u ON u.id = r.user_id
             WHERE r.date = ? AND r.leg = ? AND r.type = 'new' AND r.status = 'pending'
             ORDER BY r.created_at ASC LIMIT 1"
        );
        $oldest->execute([$date, $leg]);
        $request = $oldest->fetch();
        if (!$request) return;

        $ord = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) AS maxOrder FROM passengers WHERE day_id = ? AND leg = ?');
        $ord->execute([$dayId, $leg]);
        $nextOrder = (int)$ord->fetch()['maxOrder'] + 1;
        $rate = (float)$request['default_rate'];

        $pdo->prepare("INSERT INTO passengers (day_id, leg, name, sort_order, user_id, request_id, rate, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'confirmed')")
            ->execute([$dayId, $leg, $request['user_name'], $nextOrder, $request['user_id'], $request['id'], $rate]);
        $pdo->prepare("UPDATE requests SET status = 'assigned' WHERE id = ?")->execute([$request['id']]);

        $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        notifyUser($pdo, (int)$request['user_id'], '🎉 A seat opened up!', "A seat freed up on your waitlisted $legLabel ride on {$date} — you're now confirmed!");
        logAdminAction($pdo, 'Auto-promote (waitlist)', "{$request['user_name']} — $legLabel $date");
    } catch (\Throwable $e) {
        error_log('tryAutoPromoteWaitlist failed: ' . $e->getMessage());
    }
}

$WEEKDAY_KEYS = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
$PUBLIC_ACTIONS = [
    'schedule', 'roster', 'login', 'logout', 'admin_status',
    'user_signup', 'my_login', 'my_logout', 'my_status', 'vapid_public_key',
    // Self-service "Forgot password?" (round 80) — public for the same
    // reason my_login/user_signup are: this is how a locked-out passenger
    // gets back in at all, so it can't require a session.
    'password_reset',
    // Secret-gated, not session-gated — see cron_config.php. Each of these
    // checks its own ?secret= before doing anything, so being "public" at
    // this dispatch layer doesn't mean unauthenticated.
    'send_departure_reminders', 'send_payment_reminders', 'refresh_movies',
    'auto_finalize_days',
    // Face lock (WebAuthn) — login_options/login_verify are genuinely
    // public, the same way login/my_login are (that's how you get a
    // session at all). register_options/register_verify/credentials_list/
    // credential_delete need a session too, but unlike everything else
    // here they have to work for *either* an admin session or a
    // passenger's own session — neither $USER_ACTIONS (forces a passenger
    // session specifically) nor the requireAdmin() default (admin only)
    // fits, so these are public at this dispatch layer and do their own
    // currentWebAuthnOwner() check inside (see webauthn_helper.php).
    'webauthn_login_options', 'webauthn_login_verify',
    'webauthn_register_options', 'webauthn_register_verify',
    'webauthn_credentials_list', 'webauthn_credential_delete',
    // Face lock's second option — camera-based face match. Same reasoning
    // as the WebAuthn actions just above: face_register/credentials_list/
    // credential_delete need a session but must work for either an admin
    // or a passenger, and face_login_verify is how you get a session at
    // all, so all four are public at this dispatch layer.
    'face_register', 'face_credentials_list', 'face_credential_delete', 'face_login_verify',
    // App Analytics (round 110) — installing is possible straight from the
    // public board before any login, so this can't require a session
    // either; see log_install's own comment for how it still attributes
    // an install to a passenger when one happens to be logged in already.
    'log_install',
];
// A passenger's own account (not the admin session) — a different tier
// from $PUBLIC_ACTIONS above and the admin-only default below.
$USER_ACTIONS = ['my_requests', 'my_update', 'my_change_password', 'my_request_create', 'push_subscribe', 'push_unsubscribe', 'trip_progress', 'chat_history', 'chat_send', 'chat_unread_count', 'recurring_get', 'recurring_set', 'my_payment_submissions', 'payment_submit', 'log_engagement', 'log_session_heartbeat', 'notifications_list', 'notifications_unread_count', 'notifications_mark_read', 'my_ack_more_for_you_update'];
// "More for you" (round 107) — Weather, Daily news, Games/Trivia/group
// rooms, and Entertainment. A passenger's own account satisfies this
// exactly like $USER_ACTIONS above, but the admin can ALSO reach these
// (and only these — never a carpool-logistics action above) from their
// own preview tab. See requireMoreForYouUser()/currentMoreForYouUserId()
// in auth.php for why this needed its own gate rather than reusing
// requireUser()/$USER_ACTIONS as-is.
$MORE_FOR_YOU_ACTIONS = ['my_weather', 'my_news', 'my_movies', 'games_opponents', 'games_matches', 'games_challenge', 'games_respond', 'games_cancel', 'games_move', 'games_state', 'trivia_today', 'trivia_submit', 'grouproom_poll_prompts', 'grouproom_create', 'grouproom_list', 'grouproom_state', 'grouproom_respond', 'grouproom_start', 'grouproom_cancel', 'grouproom_finish', 'grouproom_trivia_submit', 'grouproom_word_submit', 'grouproom_poll_vote',
    // Round 114 — four new free "More for you" additions.
    'my_aqi', 'my_sunmoon', 'my_commute_stats', 'my_puzzle_today', 'puzzle_submit',
    // Round 123 — Essentials (curated daily-need app links).
    'my_essentials'];

if (in_array($action, $USER_ACTIONS, true)) {
    requireUser($pdo);
} elseif (in_array($action, $MORE_FOR_YOU_ACTIONS, true)) {
    requireMoreForYouUser($pdo);
} elseif (!in_array($action, $PUBLIC_ACTIONS, true)) {
    requireAdmin();
}

switch ($action) {

    // ---------------- public ----------------

    case 'schedule':
        // Published days only, and only seat COUNTS (never names/rates/ids)
        // for days the admin has finalized. Nothing else leaks here.
        respond(getSchedule($pdo, false));
        break;

    case 'roster':
        // Names only, for the "who are you" dropdown on a request — no
        // rates. id > 0 excludes the two admin "More for you" shadow rows
        // (ids -1/-2 — see migrate_v36.php/auth.php's currentMoreForYouUserId()) —
        // this dropdown is for a real passenger identifying themselves on
        // a real seat request, never the admin's own testing identity.
        $rows = $pdo->query('SELECT id, name FROM users WHERE active = 1 AND id > 0 ORDER BY name ASC')->fetchAll();
        respond(['users' => $rows]);
        break;

    // Seat requests now always go through 'my_request_create' below, which
    // requires a logged-in passenger session — see $USER_ACTIONS above.
    // (There used to be an anonymous 'request_create' here that took an
    // arbitrary user_id from the client; retired once accounts existed,
    // since every request is tied to a real login now.)

    // ---------------- public: passenger accounts ----------------
    // Separate from the admin login below — these set $_SESSION['user_id'],
    // never $_SESSION['is_admin'].

    case 'user_signup': {
        $name = trim($input['name'] ?? '');
        $whatsapp = normalizeWhatsapp($input['whatsapp_number'] ?? '');
        $password = (string)($input['password'] ?? '');
        $boarding = isset($input['boarding_point']) ? trim($input['boarding_point']) : '';
        $drop = isset($input['drop_point']) ? trim($input['drop_point']) : '';
        $gender = normalizeGender($input['gender'] ?? '');
        if ($name === '') fail('Name is required.');
        if ($whatsapp === '') fail('WhatsApp number is required.');
        // At least 10 digits (round 108, at the user's own request: "anyone
        // wants to register should have mobile number with minimum 10
        // digits"). normalizeWhatsapp() above only ever strips non-digit
        // characters and, for an exactly-10-digit number, prepends '91' —
        // it never shortens anything — so checking the normalized string's
        // length here is exactly equivalent to checking how many digits
        // were actually typed, whether or not a country code was included.
        if (strlen($whatsapp) < 10) fail('Enter a valid WhatsApp number — at least 10 digits.');
        if (strlen($password) < 8) fail('Password must be at least 8 characters.');

        // Per-IP throttle (round-104-audit gap, fixed this round) — this
        // endpoint had no rate limiting at all, so anyone could script an
        // unlimited number of account-creation attempts. Scoped by IP
        // rather than by the submitted WhatsApp number, since a single
        // caller can try many different numbers; recorded on every
        // genuine submission that reaches this point (not just failures),
        // the same "stop request after request from one place" reasoning
        // password_reset's own throttle above uses.
        $signupIdentifier = 'signup:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (tooManyFailedLogins($pdo, $signupIdentifier, 5, 15)) {
            fail('Too many signup attempts from this connection — wait 15 minutes and try again.', 429);
        }
        recordFailedLogin($pdo, $signupIdentifier);

        // Matched on last-10-digits (see WHATSAPP_MATCH_SQL above), not an
        // exact string, so this recognizes a pre-existing row regardless of
        // whether it was stored as a bare 10-digit number or a 91-prefixed
        // one — an admin-added roster entry, or an earlier signup, typed
        // either way. If more than one row matches (e.g. a leftover
        // deactivated duplicate alongside the real active one — see
        // my_login's own comment below for the real report this came
        // from), prefer an active row over an inactive one so a fresh
        // signup claims the account that's actually meant to be used.
        $existing = $pdo->prepare('SELECT id, password_hash, whatsapp_number FROM users WHERE ' . WHATSAPP_MATCH_SQL . ' ORDER BY active DESC, id ASC LIMIT 1');
        $existing->execute([$whatsapp]);
        $row = $existing->fetch();

        if ($row) {
            if (!empty($row['password_hash'])) {
                fail('An account already exists for this WhatsApp number — log in instead.', 409);
            }
            // The admin already added this person to the roster (name, rate,
            // etc.) but they've never set a password — claim that existing
            // entry rather than creating a duplicate person.
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $fields = ['password_hash = ?', 'name = ?'];
            $params = [$hash, $name];
            if ($boarding !== '') { $fields[] = 'boarding_point = ?'; $params[] = $boarding; }
            if ($drop !== '') { $fields[] = 'drop_point = ?'; $params[] = $drop; }
            if ($gender !== null) { $fields[] = 'gender = ?'; $params[] = $gender; }
            $params[] = $row['id'];
            $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
            // Converge this row onto the canonical form too, in case it was
            // only found via the last-10-digits match above (e.g. an
            // admin-added bare 10-digit entry) — so it's stored consistently
            // from here on and a future lookup no longer needs the fallback.
            // Kept as its own statement via convergeWhatsappNumber(), not
            // folded into the update above, so a collision here (a genuine
            // duplicate-format pair already using this exact string — see
            // that helper's own comment) can never block the actual signup
            // claim above from taking effect.
            if ($row['whatsapp_number'] !== $whatsapp) {
                convergeWhatsappNumber($pdo, (int)$row['id'], $whatsapp);
            }
            $userId = (int)$row['id'];
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $stmt = $pdo->prepare('INSERT INTO users (name, whatsapp_number, password_hash, boarding_point, drop_point, gender, default_rate, active) VALUES (?, ?, ?, ?, ?, ?, 0, 1)');
                $stmt->execute([$name, $whatsapp, $hash, $boarding === '' ? null : $boarding, $drop === '' ? null : $drop, $gender]);
            } catch (\PDOException $e) {
                // Someone else claimed/created this number in the moment
                // between our SELECT above and this INSERT — rare, but the
                // unique constraint is the real backstop.
                if ($e->getCode() === '23000') fail('An account already exists for this WhatsApp number — log in instead.', 409);
                throw $e;
            }
            $userId = (int)$pdo->lastInsertId();
        }

        // Did this account already have confirmed trips on it before this
        // signup — i.e. did the admin book this person onto the roster
        // directly (Board "add passenger", never through a request) before
        // they ever had an account? If so the dashboard gives its
        // confirmed-bookings card a one-time welcome treatment right after
        // this response, since that's the first moment this person can see
        // what's already locked in for them.
        $priorBookingsCheck = $pdo->prepare('SELECT COUNT(*) AS c FROM passengers WHERE user_id = ?');
        $priorBookingsCheck->execute([$userId]);
        $hadPriorBookings = (int)$priorBookingsCheck->fetch()['c'] > 0;

        $_SESSION['user_id'] = $userId;
        // Every other place that establishes a session (my_login,
        // password_reset, WebAuthn/face login) stamps the deploy-epoch
        // fingerprint (round 71) right after setting user_id — this one
        // never did. Without it, sessionEpochStillValid() sees a session
        // with user_id set but no stamp at all, treats that exactly like a
        // stale-post-deploy session (by design — see auth.php), and tears
        // it down on the very next request. In practice that meant every
        // brand-new self-signup was silently logged out immediately after
        // account creation, with no error shown (enterDashboard() just
        // sees loggedIn:false and quietly does nothing) — found while
        // testing round 80's password-reset feature, not reported by a
        // user, but real and live since round 71 shipped.
        stampDeployEpoch();
        stampSessionActivity();
        stampUserSessionToken($pdo, $userId);
        recordLoginHistory($pdo, $userId, 'signup');
        respond(['id' => $userId, 'name' => $name, 'hadPriorBookings' => $hadPriorBookings]);
        break;
    }

    case 'my_login': {
        $whatsapp = normalizeWhatsapp($input['whatsapp_number'] ?? '');
        $password = (string)($input['password'] ?? '');
        if ($whatsapp === '' || $password === '') fail('Enter your WhatsApp number and password.');
        // Throttled per WhatsApp number, not per IP — see auth.php. Checked
        // before touching the password at all, so a locked-out attacker
        // can't keep using this endpoint as a slow oracle either.
        if (tooManyFailedLogins($pdo, $whatsapp)) {
            fail('Too many attempts — wait 15 minutes and try again.', 429);
        }
        // Same last-10-digits match as user_signup above — a passenger who
        // originally got a bare 10-digit roster entry from the admin can
        // still log in typing the 91-prefixed form (or vice versa).
        //
        // Real report this `ORDER BY active DESC` came from: a passenger
        // (Tamalika Ghosh) had two rows for the same real number — an old
        // deactivated one stored as a bare 10 digits, and the real, active
        // one stored 91-prefixed. Both match on last-10-digits regardless
        // of which form she typed, but the old `ORDER BY id ASC` always
        // picked whichever row was created first — here, the deactivated
        // one — so she'd hit either "Incorrect WhatsApp number or
        // password" (if that old row had no password set) or "This
        // account has been deactivated" (if it did), never actually
        // reaching her real, active account no matter what she typed.
        // Preferring an active row over an inactive one when both match
        // fixes this generally, not just for her — an inactive duplicate
        // should never shadow a real active account at login.
        $stmt = $pdo->prepare('SELECT id, name, password_hash, active, whatsapp_number FROM users WHERE ' . WHATSAPP_MATCH_SQL . ' ORDER BY active DESC, id ASC LIMIT 1');
        $stmt->execute([$whatsapp]);
        $row = $stmt->fetch();
        if (!$row || empty($row['password_hash']) || !password_verify($password, $row['password_hash'])) {
            recordFailedLogin($pdo, $whatsapp);
            fail('Incorrect WhatsApp number or password.', 401);
        }
        if (!$row['active']) fail('This account has been deactivated — contact the admin.', 403);
        clearFailedLogins($pdo, $whatsapp);
        // Converge onto the canonical stored form here too, same reasoning
        // as the signup-claim path above.
        if ($row['whatsapp_number'] !== $whatsapp) {
            convergeWhatsappNumber($pdo, $row['id'], $whatsapp);
        }
        // Rotates the session id on every privilege change (a fresh visitor
        // session becoming a logged-in one) so a session id an attacker
        // may have handed a victim before login isn't still valid to
        // hijack after it's authenticated — classic session-fixation
        // defense. true = also destroy the old session's data on the
        // server, not just issue a new id.
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$row['id'];
        stampDeployEpoch();
        stampSessionActivity();
        stampUserSessionToken($pdo, (int)$row['id']);
        recordLoginHistory($pdo, (int)$row['id'], 'password');
        respond(['id' => (int)$row['id'], 'name' => $row['name']]);
        break;
    }

    case 'my_logout':
        // Security review (round 104): this used to only unset user_id,
        // leaving user_session_token (auth.php's one-active-device check)
        // sitting in $_SESSION. Harmless for auth itself — currentUserId()
        // returns null the instant user_id is gone, before that token is
        // ever consulted — but it's incomplete hygiene, and left a real
        // asymmetry against the admin's own 'logout' case just below
        // (`$_SESSION = []; session_destroy();`, a full teardown). Can't
        // just copy that here: a passenger and an admin session are
        // designed to coexist in one browser (see currentUserId()'s own
        // comment), so nuking the whole session on a passenger logout
        // would also silently log out an admin who happens to be logged
        // into their own passenger account in the same browser. Unsetting
        // every passenger-specific key individually gets the same full
        // cleanup without that side effect.
        unset($_SESSION['user_id'], $_SESSION['user_session_token']);
        respond(['ok' => true]);
        break;

    // "Forgot password?" — deliberately public (no session required to
    // *submit* one: that's the whole point, it's how a locked-out
    // passenger gets back in at all). Round 80 shipped this as fully
    // self-service (the submitted password took effect immediately), on
    // the reasoning that this app has no email or paid SMS/WhatsApp API
    // to verify identity through, so the only free option is the
    // WhatsApp number itself — the same trust level user_signup already
    // grants to *claim* an unclaimed admin-added roster row. The user
    // then asked for an admin-approval step specifically for passengers,
    // so as of this round a submission here no longer touches
    // users.password_hash or logs anyone in — it only creates a *pending*
    // row in password_reset_requests (new password hashed immediately,
    // never stored in plaintext), which sits until the admin approves or
    // rejects it from the new Password resets tab. This closes the
    // account-takeover-by-known-WhatsApp-number tradeoff the earlier
    // design accepted, at the cost of the passenger not being able to
    // log back in until the admin acts.
    case 'password_reset': {
        $whatsapp = normalizeWhatsapp($input['whatsapp_number'] ?? '');
        $new = (string)($input['new_password'] ?? '');
        if ($whatsapp === '') fail('Enter your WhatsApp number.');
        if (strlen($new) < 8) fail('New password must be at least 8 characters.');

        // Own throttle bucket ('reset:<number>'), sharing the
        // login_attempts table/mechanism rather than a new one. Recorded
        // on every submission — the point is "stop this one number from
        // generating request after request," not "stop password
        // guessing" (there's nothing to guess; each submission just
        // queues a request for the admin to look at).
        $resetIdentifier = 'reset:' . $whatsapp;
        if (tooManyFailedLogins($pdo, $resetIdentifier, 5, 15)) {
            fail('Too many reset attempts for this number — wait 15 minutes and try again.', 429);
        }
        recordFailedLogin($pdo, $resetIdentifier);

        // Same active-preferred ordering as my_login above, for the same
        // reason: if this number matches both a real active account and
        // an old deactivated duplicate, the reset should apply to the
        // active one, not whichever happens to have the lower id.
        $stmt = $pdo->prepare('SELECT id, name, password_hash, active, whatsapp_number FROM users WHERE ' . WHATSAPP_MATCH_SQL . ' ORDER BY active DESC, id ASC LIMIT 1');
        $stmt->execute([$whatsapp]);
        $row = $stmt->fetch();
        // One generic response for every reason this can fail to go
        // through — no account at all, an account with no password set
        // yet, or a deactivated account — previously each case returned
        // its own distinguishable message/status code, which let anyone
        // who didn't even know a real WhatsApp number enumerate which
        // numbers have accounts on this app just by submitting them here
        // (a round-104 finding, fixed this round). The queue write below
        // only happens for a genuine, active, already-registered account;
        // every other case just returns the same generic acknowledgement
        // without revealing which case it was, exactly like a real
        // "forgot password" flow would.
        if (!$row || empty($row['password_hash']) || !$row['active']) {
            respond(['ok' => true, 'name' => null]);
            break;
        }

        $hash = password_hash($new, PASSWORD_DEFAULT);

        // Converge onto the canonical stored WhatsApp form even though the
        // password itself isn't changing yet — same reasoning as every
        // other write path that touches whatsapp_number.
        if ($row['whatsapp_number'] !== $whatsapp) {
            convergeWhatsappNumber($pdo, $row['id'], $whatsapp);
        }

        // Upsert: replace an existing *pending* request for this user
        // rather than accumulating duplicates in the admin's queue — a
        // second "Forgot password?" submission almost always means "I
        // changed my mind about the new password" or "my first attempt
        // never went anywhere," not "please review both." Old
        // approved/rejected rows are left alone; only a still-pending row
        // gets replaced.
        $existing = $pdo->prepare("SELECT id FROM password_reset_requests WHERE user_id = ? AND status = 'pending' LIMIT 1");
        $existing->execute([$row['id']]);
        $pendingId = $existing->fetchColumn();
        if ($pendingId) {
            $pdo->prepare('UPDATE password_reset_requests SET new_password_hash = ?, requested_at = NOW() WHERE id = ?')
                ->execute([$hash, $pendingId]);
        } else {
            $pdo->prepare('INSERT INTO password_reset_requests (user_id, new_password_hash) VALUES (?, ?)')
                ->execute([$row['id'], $hash]);
        }
        respond(['ok' => true, 'name' => $row['name']]);
        break;
    }

    // ---------------- face lock (WebAuthn) ----------------
    // Extra, optional login method alongside the password — Face ID /
    // Windows Hello / Android biometric unlock, for both the admin and any
    // passenger. See webauthn_helper.php for what this app does and
    // doesn't store (never a photo, never face data — only a public key).
    // register_* need an existing session (you enroll a device from
    // inside your account, same idea as "Change password"); login_* are
    // deliberately public — that's the whole point, it's how you get a
    // session in the first place.

    case 'webauthn_register_options': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $label = trim((string)($input['label'] ?? '')) ?: null;
        $stmt = $pdo->prepare('SELECT credential_id FROM webauthn_credentials WHERE owner_type = ? AND owner_ref = ?');
        $stmt->execute([$owner['type'], $owner['ref']]);
        $exclude = array_map(fn($r) => $r['credential_id'], $stmt->fetchAll());
        $userName = $owner['type'] === 'admin'
            ? ('admin-' . $owner['ref'])
            : ('passenger-' . $owner['ref']);
        $displayName = $owner['type'] === 'admin' ? ($_SESSION['admin_name'] ?? 'Admin') : $userName;
        $webAuthn = webAuthnInstance();
        // requireResidentKey=true is what makes this a discoverable
        // "passkey" — the login side then needs no username/WhatsApp
        // number typed first, just "Unlock with face/biometrics". 'false'
        // for cross-platform attachment restricts registration to the
        // device's own built-in authenticator (Face ID/Windows Hello/
        // Android unlock) rather than also offering a USB security key,
        // matching what "face lock" actually means here.
        $createArgs = $webAuthn->getCreateArgs(
            $owner['type'] . ':' . $owner['ref'],
            $userName,
            $displayName,
            60,
            true,
            'required',
            false,
            $exclude
        );
        $_SESSION['webauthn_reg_challenge'] = $webAuthn->getChallenge()->getBinaryString();
        $_SESSION['webauthn_reg_owner_type'] = $owner['type'];
        $_SESSION['webauthn_reg_owner_ref'] = $owner['ref'];
        $_SESSION['webauthn_reg_label'] = $label;
        respond($createArgs);
        break;
    }

    case 'webauthn_register_verify': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $challenge = $_SESSION['webauthn_reg_challenge'] ?? null;
        if ($challenge === null
            || ($_SESSION['webauthn_reg_owner_type'] ?? null) !== $owner['type']
            || ($_SESSION['webauthn_reg_owner_ref'] ?? null) !== $owner['ref']) {
            fail('That enrollment expired — tap "Set up face lock" again.', 400);
        }
        $clientDataJSON = base64_decode((string)($input['clientDataJSON'] ?? ''));
        $attestationObject = base64_decode((string)($input['attestationObject'] ?? ''));
        try {
            $data = webAuthnInstance()->processCreate($clientDataJSON, $attestationObject, $challenge, true, true, false);
        } catch (\Throwable $e) {
            fail('Could not set up face lock on this device: ' . $e->getMessage(), 400);
        }
        $label = $_SESSION['webauthn_reg_label'] ?? null;
        unset($_SESSION['webauthn_reg_challenge'], $_SESSION['webauthn_reg_owner_type'], $_SESSION['webauthn_reg_owner_ref'], $_SESSION['webauthn_reg_label']);
        $stmt = $pdo->prepare(
            'INSERT INTO webauthn_credentials (owner_type, owner_ref, credential_id, public_key, sign_count, label)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $owner['type'],
            $owner['ref'],
            $data->credentialId,
            $data->credentialPublicKey,
            $data->signatureCounter ?? 0,
            $label ?: 'This device',
        ]);
        respond(['ok' => true]);
        break;
    }

    case 'webauthn_login_options': {
        $webAuthn = webAuthnInstance();
        // No credential ids passed in — this is the "usernameless" side of
        // a discoverable credential: the browser itself looks through
        // whatever passkeys it already has for this site and offers the
        // matching one(s), so there's no WhatsApp number / admin identity
        // to type first. allowInternal (device's own Face ID/Windows
        // Hello/biometric unlock) and allowHybrid (a passkey synced from a
        // phone) are offered; usb/nfc/ble left off since those are
        // security keys, not "face lock".
        $getArgs = $webAuthn->getGetArgs([], 60, false, false, false, true, true, 'required');
        $_SESSION['webauthn_login_challenge'] = $webAuthn->getChallenge()->getBinaryString();
        respond($getArgs);
        break;
    }

    case 'webauthn_login_verify': {
        $challenge = $_SESSION['webauthn_login_challenge'] ?? null;
        $credentialId = base64_decode((string)($input['id'] ?? ''));
        if ($challenge === null || $credentialId === '' || $credentialId === false) {
            fail('That face lock attempt expired — try again.', 400);
        }
        $stmt = $pdo->prepare('SELECT * FROM webauthn_credentials WHERE credential_id = ?');
        $stmt->execute([$credentialId]);
        $cred = $stmt->fetch();
        // Throttled per-credential rather than per-account, same sliding-
        // window mechanism as password logins (auth.php) — an unknown
        // credential id still gets throttled under a shared bucket so this
        // endpoint can't be hammered as a free enumeration/DoS oracle.
        $throttleKey = 'webauthn:' . ($cred ? bin2hex($cred['credential_id']) : 'unknown');
        if (tooManyFailedLogins($pdo, $throttleKey)) {
            fail('Too many attempts — wait 15 minutes and try again, or use your password.', 429);
        }
        if (!$cred) {
            recordFailedLogin($pdo, $throttleKey);
            fail('Face lock isn\'t set up on this device — log in with your password instead.', 401);
        }
        $clientDataJSON = base64_decode((string)($input['clientDataJSON'] ?? ''));
        $authenticatorData = base64_decode((string)($input['authenticatorData'] ?? ''));
        $signature = base64_decode((string)($input['signature'] ?? ''));
        // One instance, reused for both the verify call and the signature
        // counter it computes as a side effect — a fresh instance's own
        // counter would just be null, since getSignatureCounter() reads
        // state processGet() sets on the object it was called on.
        $webAuthnGet = webAuthnInstance();
        try {
            $webAuthnGet->processGet(
                $clientDataJSON, $authenticatorData, $signature,
                $cred['public_key'], $challenge, (int)$cred['sign_count'], true, true
            );
        } catch (\Throwable $e) {
            recordFailedLogin($pdo, $throttleKey);
            fail('Face lock verification failed — try again or use your password.', 401);
        }
        clearFailedLogins($pdo, $throttleKey);
        unset($_SESSION['webauthn_login_challenge']);
        $newCount = $webAuthnGet->getSignatureCounter();
        $pdo->prepare('UPDATE webauthn_credentials SET sign_count = ?, last_used_at = NOW() WHERE id = ?')
            ->execute([$newCount ?? $cred['sign_count'], $cred['id']]);

        session_regenerate_id(true);
        if ($cred['owner_type'] === 'admin') {
            $slot = (int)$cred['owner_ref'];
            $adminName = adminDisplayName($pdo, $slot);
            $_SESSION['is_admin'] = true;
            $_SESSION['admin_name'] = $adminName;
            $_SESSION['admin_slot'] = $slot;
            stampDeployEpoch();
            stampSessionActivity();
            respond(['ok' => true, 'kind' => 'admin', 'admin_name' => $adminName]);
        } else {
            $uid = (int)$cred['owner_ref'];
            $stmt = $pdo->prepare('SELECT id, name, active FROM users WHERE id = ?');
            $stmt->execute([$uid]);
            $row = $stmt->fetch();
            if (!$row || !$row['active']) {
                fail('This account is no longer available — log in with your password.', 403);
            }
            $_SESSION['user_id'] = (int)$row['id'];
            stampDeployEpoch();
            stampSessionActivity();
            stampUserSessionToken($pdo, (int)$row['id']);
            recordLoginHistory($pdo, (int)$row['id'], 'webauthn');
            respond(['ok' => true, 'kind' => 'passenger', 'id' => (int)$row['id'], 'name' => $row['name']]);
        }
        break;
    }

    case 'webauthn_credentials_list': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $stmt = $pdo->prepare(
            'SELECT id, label, created_at, last_used_at FROM webauthn_credentials
             WHERE owner_type = ? AND owner_ref = ? ORDER BY created_at DESC'
        );
        $stmt->execute([$owner['type'], $owner['ref']]);
        respond(['credentials' => $stmt->fetchAll()]);
        break;
    }

    case 'webauthn_credential_delete': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $pdo->prepare('DELETE FROM webauthn_credentials WHERE id = ? AND owner_type = ? AND owner_ref = ?')
            ->execute([$id, $owner['type'], $owner['ref']]);
        respond(['ok' => true]);
        break;
    }

    // ---------------- face lock (camera face match) ----------------
    // The second, independent "face lock" option — face-api.js runs
    // entirely in the browser and hands this server only a 128-number
    // descriptor, never a photo. See faceapi_helper.php for the matching
    // math and why this method is weaker than the WebAuthn one above (no
    // liveness check, and a descriptor is real biometric data in a way a
    // WebAuthn public key isn't) — surfaced to the person enrolling, not
    // just documented here.

    case 'face_register': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $descriptor = $input['descriptor'] ?? null;
        if (!validFaceDescriptor($descriptor)) fail('Could not read a face from that capture — try again.', 400);
        $label = trim((string)($input['label'] ?? '')) ?: 'This device';
        $pdo->prepare(
            'INSERT INTO face_credentials (owner_type, owner_ref, descriptor, label) VALUES (?, ?, ?, ?)'
        )->execute([$owner['type'], $owner['ref'], json_encode(array_values($descriptor)), $label]);
        respond(['ok' => true]);
        break;
    }

    case 'face_credentials_list': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $stmt = $pdo->prepare(
            'SELECT id, label, created_at, last_used_at FROM face_credentials
             WHERE owner_type = ? AND owner_ref = ? ORDER BY created_at DESC'
        );
        $stmt->execute([$owner['type'], $owner['ref']]);
        respond(['credentials' => $stmt->fetchAll()]);
        break;
    }

    case 'face_credential_delete': {
        $owner = currentWebAuthnOwner();
        if (!$owner) fail('Please log in first.', 401);
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $pdo->prepare('DELETE FROM face_credentials WHERE id = ? AND owner_type = ? AND owner_ref = ?')
            ->execute([$id, $owner['type'], $owner['ref']]);
        respond(['ok' => true]);
        break;
    }

    case 'face_login_verify': {
        // No identifier to look up by — unlike a WebAuthn credential id,
        // a face descriptor doesn't name an account on its own, so the
        // only way to find out who (if anyone) this face belongs to is to
        // compare it against every enrolled descriptor. Fine at this
        // app's real scale (a handful of admins/passengers); see the
        // Issues-still-open note in the project doc about this not
        // scaling to a large roster.
        $descriptor = $input['descriptor'] ?? null;
        $throttleKey = 'faceapi';
        if (tooManyFailedLogins($pdo, $throttleKey)) {
            fail('Too many attempts — wait 15 minutes and try again, or use your password.', 429);
        }
        if (!validFaceDescriptor($descriptor)) {
            recordFailedLogin($pdo, $throttleKey);
            fail('Could not read a face from that capture — try again or use your password.', 400);
        }
        $rows = $pdo->query('SELECT * FROM face_credentials')->fetchAll();
        $best = null; $bestDist = INF; $secondBestDist = INF;
        foreach ($rows as $row) {
            $stored = json_decode($row['descriptor'], true);
            if (!validFaceDescriptor($stored)) continue; // corrupt row — skip rather than fatal
            $dist = faceDescriptorDistance($descriptor, $stored);
            if ($dist < $bestDist) {
                $secondBestDist = $bestDist;
                $bestDist = $dist;
                $best = $row;
            } elseif ($dist < $secondBestDist) {
                $secondBestDist = $dist;
            }
        }
        $matched = $best !== null
            && $bestDist < FACE_MATCH_THRESHOLD
            && ($secondBestDist - $bestDist) >= FACE_MATCH_MARGIN;
        if (!$matched) {
            recordFailedLogin($pdo, $throttleKey);
            fail('Face not recognized — try again or use your password.', 401);
        }
        clearFailedLogins($pdo, $throttleKey);
        $pdo->prepare('UPDATE face_credentials SET last_used_at = NOW() WHERE id = ?')->execute([$best['id']]);

        session_regenerate_id(true);
        if ($best['owner_type'] === 'admin') {
            $slot = (int)$best['owner_ref'];
            $adminName = adminDisplayName($pdo, $slot);
            $_SESSION['is_admin'] = true;
            $_SESSION['admin_name'] = $adminName;
            $_SESSION['admin_slot'] = $slot;
            stampDeployEpoch();
            stampSessionActivity();
            respond(['ok' => true, 'kind' => 'admin', 'admin_name' => $adminName]);
        } else {
            $uid = (int)$best['owner_ref'];
            $stmt = $pdo->prepare('SELECT id, name, active FROM users WHERE id = ?');
            $stmt->execute([$uid]);
            $row = $stmt->fetch();
            if (!$row || !$row['active']) {
                fail('This account is no longer available — log in with your password.', 403);
            }
            $_SESSION['user_id'] = (int)$row['id'];
            stampDeployEpoch();
            stampSessionActivity();
            stampUserSessionToken($pdo, (int)$row['id']);
            recordLoginHistory($pdo, (int)$row['id'], 'webauthn');
            respond(['ok' => true, 'kind' => 'passenger', 'id' => (int)$row['id'], 'name' => $row['name']]);
        }
        break;
    }

    case 'my_status': {
        $uid = currentUserId();
        if (!$uid) { respond(['loggedIn' => false, 'app_name' => getAppName($pdo)]); break; }
        // whatsapp_number added (round 113) so the dashboard can build its
        // own screenshot-deterrent watermark (name + last 4 digits) —
        // this is the passenger's own number being handed back to them,
        // not exposed to any other passenger, so it doesn't touch the
        // existing whatsapp-number-privacy boundary this app otherwise
        // enforces between passengers.
        $stmt = $pdo->prepare('SELECT id, name, whatsapp_number, boarding_point, drop_point, boarding_lat, boarding_lng, drop_lat, drop_lng, gender, mfy_update_seen_at FROM users WHERE id = ? AND active = 1');
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!$row) { unset($_SESSION['user_id']); respond(['loggedIn' => false, 'app_name' => getAppName($pdo)]); break; }
        foreach (['boarding_lat', 'boarding_lng', 'drop_lat', 'drop_lng'] as $f) {
            $row[$f] = $row[$f] !== null ? (float)$row[$f] : null;
        }
        // Driver contact info, shown on the passenger dashboard — gender is
        // deliberately left out here, it's private to the admin's own
        // panel. upi_vpa (if the admin has set one) is what powers the
        // "Pay" button on an unpaid confirmed trip — see renderPayLink()
        // in dashboard.html.
        $driver = $pdo->query('SELECT whatsapp_number, start_point, end_point, upi_vpa, payments_enabled, news_published, entertainment_published, puzzle_published, aqi_published, sunmoon_published, stats_published, essentials_published, more_for_you_update_text, more_for_you_update_at FROM admin_profile WHERE id = 1')->fetch();
        if ($driver) {
            $driver['payments_enabled'] = (bool)$driver['payments_enabled'];
            // Round 107: whether the passenger-facing News/Entertainment
            // "More for you" tiles should even be shown — Weather and Games
            // are always on, but News/Entertainment default OFF until the
            // admin has actually tried them out and flips these on (see
            // admin_profile_update below and admin.html's new "More for
            // you" tile). dashboard.html reads these two flags to hide
            // those tiles entirely, and my_news/my_movies enforce the same
            // rule server-side too, so this is never just a client-side
            // hide.
            $driver['news_published'] = (bool)$driver['news_published'];
            $driver['entertainment_published'] = (bool)$driver['entertainment_published'];
            // Round 114 — same "hidden until published" flags for the four
            // new cards (Daily Puzzle, Air Quality, Sun & Moon, My Commute
            // Stats). See my_aqi/my_sunmoon/my_commute_stats/
            // my_puzzle_today above for the matching server-side enforcement.
            $driver['puzzle_published'] = (bool)$driver['puzzle_published'];
            $driver['aqi_published'] = (bool)$driver['aqi_published'];
            $driver['sunmoon_published'] = (bool)$driver['sunmoon_published'];
            $driver['stats_published'] = (bool)$driver['stats_published'];
            $driver['essentials_published'] = (bool)$driver['essentials_published'];
            // Round 115 — the one-time "🎁 New in More for you" dashboard
            // nudge: shown only if there IS a current update AND this
            // passenger hasn't already seen it (or a prior one) — compared
            // by timestamp, not a simple boolean, so a second, later
            // update after they've dismissed the first one shows again.
            // No 24-hour cutoff here (that's the public board's own rule,
            // see getMoreForYouUpdateForPublic()) — a passenger who logs in
            // three days later still gets to see it once, since they
            // couldn't have seen it before now.
            $updateAt = $driver['more_for_you_update_at'];
            $updateText = trim((string)$driver['more_for_you_update_text']);
            $alreadySeen = $row['mfy_update_seen_at'] && $updateAt && strtotime($row['mfy_update_seen_at']) >= strtotime($updateAt);
            $driver['more_for_you_update'] = ($updateAt && $updateText !== '' && !$alreadySeen) ? $updateText : null;
            unset($driver['more_for_you_update_text'], $driver['more_for_you_update_at']);
        }
        unset($row['mfy_update_seen_at']); // internal-only, not part of the passenger-facing user object
        respond(['loggedIn' => true, 'user' => $row, 'driver' => $driver ?: null, 'app_name' => getAppName($pdo)]);
        break;
    }

    case 'vapid_public_key':
        respond(['enabled' => pushIsEnabled(), 'publicKey' => pushPublicKey()]);
        break;

    // ---------------- passenger's own account (requires login) ----------------

    case 'my_requests': {
        $uid = currentUserId();
        // A passenger's own submitted requests are only half the story — an
        // admin can also confirm someone onto a trip directly from the
        // Board (typed name, or picking an existing passenger) without
        // that person ever submitting a request at all. Since round 43,
        // `add_passenger` always creates and links a `requests` row for
        // that too (created_by='admin'), so `source` below is really just
        // `created_by` renamed for the frontend's existing contract. The
        // UNION branch is a safety net for any `passengers` row that
        // somehow still has no linked request (pre-migrate_v13 data before
        // that migration's backfill runs, or an edge case this doesn't
        // anticipate) — without it, a booking like that would be
        // completely invisible here, the exact bug this UNION originally
        // existed to fix.
        // passenger_status (from the linked/matching passengers row, when
        // there is one) is a separate field from the `status` column above
        // on purpose: `status` here is the *request's* lifecycle
        // (pending/assigned/declined/...), while passenger_status is the
        // resulting *seat's* own confirmation state ('confirmed' or
        // 'tentative' — see passengers.status in schema.sql). A request can
        // be 'assigned' and still have a 'tentative' seat until the admin
        // taps Confirm on it.
        // `paid`/`rate` now come from the actual joined passengers row
        // (previously this first branch hardcoded `paid` to NULL and never
        // selected `rate` at all — meaning a passenger's own dashboard had
        // no reliable way to know what they owed on a self-submitted
        // booking, only on one the admin added directly). Both are needed
        // for the "total due" figure and the UPI pay link.
        // p.id (aliased passenger_id) is the specific booking row this
        // request resolved to, if any — needed so the dashboard's Payment
        // due card can tell payment_submit which exact trip a submitted
        // reference number belongs to (see payment_submissions in
        // schema.sql). Both LEFT JOIN and the UNION's plain JOIN already
        // had `p` in scope for `paid`/`rate`/`status` — this is just one
        // more column off the same already-joined row, not a new table
        // dependency, so it's safe to expose here unconditionally.
        $stmt = $pdo->prepare(
            "SELECT r.id, r.date, r.leg, r.status, r.type, r.note, r.created_at, r.created_by AS source, p.id AS passenger_id, p.paid AS paid, p.rate AS rate, p.status AS passenger_status
             FROM requests r LEFT JOIN passengers p ON p.request_id = r.id
             WHERE r.user_id = ?
             UNION ALL
             SELECT NULL AS id, d.date AS date, p.leg AS leg, 'assigned' AS status, NULL AS type, NULL AS note, NULL AS created_at, 'admin' AS source, p.id AS passenger_id, p.paid AS paid, p.rate AS rate, p.status AS passenger_status
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.user_id = ? AND p.request_id IS NULL
             ORDER BY date ASC, created_at ASC"
        );
        $stmt->execute([$uid, $uid]);
        $rows = $stmt->fetchAll();
        // PDO returns DECIMAL/TINYINT columns as strings by default — cast
        // here (same as getSchedule() already does for the admin's own
        // view) so the frontend can do real boolean/number comparisons
        // instead of string ones (a raw '0' string is truthy in JS).
        foreach ($rows as &$r) {
            $r['passenger_id'] = $r['passenger_id'] === null ? null : (int)$r['passenger_id'];
            $r['paid'] = $r['paid'] === null ? null : (bool)$r['paid'];
            $r['rate'] = $r['rate'] === null ? null : (float)$r['rate'];
        }
        unset($r);
        respond(['requests' => $rows]);
        break;
    }

    // A passenger's own history of self-reported payment references, most
    // recent first — the dashboard uses the first row for a given
    // passenger_id as that trip's current state (pending/rejected), since
    // a rejected attempt can be followed by a fresh one and only the
    // latest should drive what's shown. See payment_submit below for how
    // a row gets created, and payment_review (admin-only) for how one
    // gets resolved.
    case 'my_payment_submissions': {
        $uid = currentUserId();
        $stmt = $pdo->prepare(
            'SELECT id, passenger_id, amount, reference_number, status, reject_reason, submitted_at
             FROM payment_submissions WHERE user_id = ? ORDER BY id DESC'
        );
        $stmt->execute([$uid]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$r) {
            $r['passenger_id'] = (int)$r['passenger_id'];
            $r['amount'] = (float)$r['amount'];
        }
        unset($r);
        respond(['submissions' => $rows]);
        break;
    }

    // A passenger reports having paid for one specific trip — the free
    // alternative to a real payment-gateway integration (see this
    // round's project-doc entry for why: every gateway that can report
    // success/failure automatically requires a registered merchant
    // account with KYC, which isn't something this session can set up on
    // anyone's behalf). This just records the claim as 'pending'; nothing
    // about the trip's own paid state changes until an admin reviews it
    // via payment_review below.
    case 'payment_submit': {
        $uid = currentUserId();
        $passengerId = (int)($input['passenger_id'] ?? 0);
        $ref = trim((string)($input['reference_number'] ?? ''));
        if (!$passengerId || $ref === '') fail('Missing passenger_id or reference number.');
        if (strlen($ref) > 100) fail('Reference number is too long.');

        $stmt = $pdo->prepare(
            'SELECT p.id, p.user_id, p.paid, p.rate, p.leg, d.date
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.id = ?'
        );
        $stmt->execute([$passengerId]);
        $p = $stmt->fetch();
        if (!$p) fail('Trip not found.', 404);
        if ((int)$p['user_id'] !== $uid) fail('That trip is not yours.', 403);
        if ($p['paid']) fail('This trip is already marked paid.', 409);
        if ($p['rate'] === null) fail('This trip has no rate set — nothing to pay.', 409);

        // One pending submission per trip at a time — resubmitting while
        // the admin hasn't reviewed the last one yet would just clutter
        // the Payments tab with duplicates of the same claim (mirrors the
        // same one-pending-at-a-time rule my_request_create already uses
        // for modify/cancel requests).
        $dupe = $pdo->prepare("SELECT id FROM payment_submissions WHERE passenger_id = ? AND status = 'pending'");
        $dupe->execute([$passengerId]);
        if ($dupe->fetch()) fail('A payment reference for this trip is already awaiting review.', 409);

        $pdo->prepare(
            'INSERT INTO payment_submissions (passenger_id, user_id, amount, reference_number) VALUES (?, ?, ?, ?)'
        )->execute([$passengerId, $uid, $p['rate'], $ref]);

        $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $nameStmt->execute([$uid]);
        $name = $nameStmt->fetchColumn() ?: 'A passenger';
        $legFull = $p['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        sendPushToAdmin($pdo, '💰 Payment submitted', "$name — {$p['date']} ($legFull) — ₹" . number_format((float)$p['rate'], 2) . ", ref $ref");

        respond(['ok' => true]);
        break;
    }

    // Weather — see buildWeatherPayload() above. Round 118: now prefers the
    // passenger's actual live location (sent by the browser via
    // navigator.geolocation, best-effort — see loadWeather() in
    // dashboard.html) over their saved drop-point pin, so this shows the
    // weather wherever they actually are right now rather than always their
    // usual drop point. Falls back to the existing drop_lat/drop_lng pin
    // (set from Users & rates, the same one the live ETA feature uses)
    // whenever the browser didn't/couldn't supply a live position —
    // permission denied, no GPS, an older browser, or simply too slow to
    // answer before the frontend's own short timeout. `available: false`
    // covers every dead end the frontend treats identically (hide the
    // card): no live position AND no saved pin either, or the Open-Meteo
    // lookup itself failing for any reason. Never fails the request itself
    // either way — a passenger's dashboard should never break just because
    // a free weather API (or the browser's location prompt) had a bad
    // moment.
    case 'my_weather': {
        $uid = currentMoreForYouUserId($pdo);
        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $isCurrentLocation = is_numeric($rawLat) && is_numeric($rawLng)
            && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180;

        $pointLabel = null;
        $locationLabel = null;
        if ($isCurrentLocation) {
            $lat = (float)$rawLat;
            $lng = (float)$rawLng;
            // Round 121 — a real place name for the live fix, not just the
            // generic "Your current location" text; see resolveLocalityLabel()
            // above. Null (Nominatim unreachable, migration not run yet, or
            // a spot with no locality-level address data) just means the
            // frontend falls back to that same generic label — never an error.
            $locationLabel = resolveLocalityLabel($pdo, $lat, $lng);
        } else {
            $stmt = $pdo->prepare('SELECT drop_point, drop_lat, drop_lng FROM users WHERE id = ?');
            $stmt->execute([$uid]);
            $u = $stmt->fetch();
            if (!$u || $u['drop_lat'] === null || $u['drop_lng'] === null) {
                respond(['available' => false]);
                break;
            }
            $lat = $u['drop_lat'];
            $lng = $u['drop_lng'];
            $pointLabel = $u['drop_point'];
        }

        $url = OPEN_METEO_BASE_URL . '?latitude=' . urlencode($lat) . '&longitude=' . urlencode($lng) . '&current_weather=true&timezone=auto';
        $data = httpGetJson($url);
        if (!$data || !isset($data['current_weather'])) {
            respond(['available' => false]);
            break;
        }
        $payload = buildWeatherPayload($data['current_weather']);
        $payload['drop_point'] = $pointLabel;
        $payload['is_current_location'] = $isCurrentLocation;
        $payload['location_label'] = $locationLabel;
        respond($payload);
        break;
    }

    // Round 114 — Air Quality at the passenger's own drop point, same
    // provider/pin/publish-gate pattern as my_weather above, gated behind
    // admin_profile.aqi_published exactly like my_news/my_movies are —
    // hidden from a real passenger until the admin has previewed it and
    // turned it on, always visible to the admin's own preview. Falls back
    // to DEFAULT_ROUTE_LAT/LNG (clearly labelled, not silently) whenever
    // there's no real pin — a passenger who hasn't set one yet, or the
    // admin's shadow account, which never has one — so this card always
    // has something real to show rather than just hiding like Weather does.
    //
    // Round 125 — "AQI should calculate as per [live/geo] location," the
    // same request round 118 already granted Weather: this now prefers the
    // passenger's actual live location (sent by the browser via
    // navigator.geolocation, best-effort — see getCurrentLocationBestEffort()
    // in dashboard.html, shared with Weather) over the saved drop-point pin,
    // so the reading reflects wherever the passenger actually is right now.
    // Same three-way fallback ladder as before otherwise: live location,
    // then the saved pin, then DEFAULT_ROUTE_LAT/LNG — this card still never
    // just hides for lack of a pin the way Weather does.
    case 'my_aqi': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT aqi_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'available' => false]); break; }

        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $isCurrentLocation = is_numeric($rawLat) && is_numeric($rawLng)
            && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180;

        $isFallback = false;
        $locationLabel = null;
        if ($isCurrentLocation) {
            $lat = (float)$rawLat;
            $lng = (float)$rawLng;
            $pointLabel = null;
            // Same reverse-geocode as my_weather (round 121) — null just
            // means the frontend falls back to generic "Your current
            // location" text, never an error.
            $locationLabel = resolveLocalityLabel($pdo, $lat, $lng);
        } else {
            $stmt = $pdo->prepare('SELECT drop_point, drop_lat, drop_lng FROM users WHERE id = ?');
            $stmt->execute([$uid]);
            $u = $stmt->fetch();
            $isFallback = !$u || $u['drop_lat'] === null || $u['drop_lng'] === null;
            $lat = $isFallback ? DEFAULT_ROUTE_LAT : $u['drop_lat'];
            $lng = $isFallback ? DEFAULT_ROUTE_LNG : $u['drop_lng'];
            $pointLabel = $isFallback ? DEFAULT_ROUTE_LABEL : $u['drop_point'];
        }

        $url = OPEN_METEO_AQI_BASE_URL . '?latitude=' . urlencode($lat) . '&longitude=' . urlencode($lng) . '&current=us_aqi,pm2_5&timezone=auto';
        $data = httpGetJson($url);
        if (!$data || !isset($data['current'])) { respond(['published' => true, 'available' => false]); break; }

        $payload = buildAqiPayload($data['current'], $pointLabel, $isFallback);
        $payload['published'] = true;
        $payload['is_current_location'] = $isCurrentLocation;
        $payload['location_label'] = $locationLabel;
        respond($payload);
        break;
    }

    // Round 114 — sunrise/sunset (Open-Meteo's own `daily` block, same
    // keyless provider, no new endpoint needed) plus a locally-computed
    // moon phase (see moonPhaseInfo() above — no external call at all for
    // that half). Same publish-gate/fallback-location shape as my_aqi
    // just above.
    case 'my_sunmoon': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT sunmoon_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'available' => false]); break; }

        $stmt = $pdo->prepare('SELECT drop_point, drop_lat, drop_lng FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $u = $stmt->fetch();
        $isFallback = !$u || $u['drop_lat'] === null || $u['drop_lng'] === null;
        $lat = $isFallback ? DEFAULT_ROUTE_LAT : $u['drop_lat'];
        $lng = $isFallback ? DEFAULT_ROUTE_LNG : $u['drop_lng'];
        $pointLabel = $isFallback ? DEFAULT_ROUTE_LABEL : $u['drop_point'];

        $url = OPEN_METEO_BASE_URL . '?latitude=' . urlencode($lat) . '&longitude=' . urlencode($lng) . '&daily=sunrise,sunset&timezone=auto';
        $data = httpGetJson($url);
        if (!$data || !isset($data['daily']['sunrise'][0])) { respond(['published' => true, 'available' => false]); break; }

        $moon = moonPhaseInfo(date('Y-m-d'));
        respond([
            'published' => true,
            'available' => true,
            'sunrise' => $data['daily']['sunrise'][0],
            'sunset' => $data['daily']['sunset'][0],
            'moon_phase' => $moon['name'],
            'moon_emoji' => $moon['emoji'],
            'moon_illumination_pct' => $moon['illumination_pct'],
            'point_label' => $pointLabel,
            'is_fallback' => $isFallback,
        ]);
        break;
    }

    // Round 114 — a passenger's own recap: real trips taken, distance
    // covered on them, and total paid — computed on the fly from data this
    // app already has (no new table). Deliberately does NOT invent a
    // "money/CO2 saved vs driving alone" figure — there's no honest
    // baseline for what any one passenger's alternative commute would
    // have cost, so this only ever shows numbers this app can actually
    // count. Gated behind admin_profile.stats_published like the other
    // three new cards; the admin's own preview (a negative shadow id) will
    // honestly show all-zero, since no real trips/payments ever reference
    // it — that's expected, not a bug, when previewing this one.
    case 'my_commute_stats': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT stats_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false]); break; }

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS trip_count, COALESCE(SUM(p.rate), 0) AS total_expected,
                    COALESCE(SUM(CASE WHEN p.paid = 1 THEN p.rate ELSE 0 END), 0) AS total_paid,
                    MIN(d.date) AS first_trip_date
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.user_id = ? AND p.status IN ('confirmed', 'tentative')"
        );
        $stmt->execute([$uid]);
        $row = $stmt->fetch();

        // Total distance actually driven on this passenger's own confirmed
        // legs — trip_logs holds one distance per day+leg (the whole
        // car's trip), not per-passenger, so this sums the trip distance
        // for every day+leg this passenger was actually on, not a
        // per-seat figure.
        $distStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(tl.distance_km), 0) FROM trip_logs tl
             JOIN passengers p ON p.day_id = tl.day_id AND p.leg = tl.leg
             WHERE p.user_id = ? AND tl.status = 'completed' AND tl.distance_km IS NOT NULL"
        );
        $distStmt->execute([$uid]);
        $totalDistance = (float)$distStmt->fetchColumn();

        respond([
            'published' => true,
            'trip_count' => (int)($row['trip_count'] ?? 0),
            'total_expected' => (float)($row['total_expected'] ?? 0),
            'total_paid' => (float)($row['total_paid'] ?? 0),
            'total_distance_km' => round($totalDistance, 1),
            'first_trip_date' => $row['first_trip_date'] ?? null,
        ]);
        break;
    }

    // Round 123 — "in more for you can you add daily need applications and
    // essential application link as essentials(sub folder)." A short,
    // curated, static list of well-known everyday-India app/service links
    // (grouped by category) — see ESSENTIAL_APPS above (defined at the top
    // level alongside NATIONAL_EPAPERS/STATE_EPAPERS, since PHP's `const`
    // can't live inside this switch statement). Gated behind
    // admin_profile.essentials_published, same publish-preview pattern as
    // every other "More for you" card since round 107.
    case 'my_essentials': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT essentials_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'apps' => []]); break; }
        respond(['published' => true, 'apps' => ESSENTIAL_APPS]);
        break;
    }

    // Round 114 — today's shared Sudoku puzzle. Returns the puzzle as
    // dealt (0 for a blank cell) plus whether this passenger has already
    // solved today's — never the solution itself, which stays server-side
    // for 'puzzle_submit' to check against. Gated behind
    // admin_profile.puzzle_published like the other three new cards.
    case 'my_puzzle_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT puzzle_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false]); break; }

        $today = date('Y-m-d');
        $puzzle = getOrCreateDailyPuzzle($pdo, $today);
        $solved = false;
        if ($uid !== null) {
            $chk = $pdo->prepare('SELECT 1 FROM puzzle_progress WHERE user_id = ? AND puzzle_date = ?');
            $chk->execute([$uid, $today]);
            $solved = (bool)$chk->fetch();
        }
        respond(['published' => true, 'date' => $today, 'grid' => $puzzle['grid'], 'solved' => $solved]);
        break;
    }

    // Round 114 — checks a submitted Sudoku attempt against today's cached
    // solution. A correct solve is recorded once in puzzle_progress
    // (INSERT ... ON DUPLICATE KEY, so resubmitting an already-solved
    // puzzle just no-ops rather than erroring); a wrong attempt records
    // nothing and can simply be retried. The admin's own preview (a
    // negative shadow id, which still exists as a real users row per
    // migrate_v36.php) can solve and have it recorded exactly like a real
    // passenger — there's no real harm in that, and it's a fair way to
    // actually test the feature end to end before publishing it.
    case 'puzzle_submit': {
        $uid = currentMoreForYouUserId($pdo);
        $today = date('Y-m-d');
        $attempt = $input['grid'] ?? null;
        if (!is_array($attempt) || count($attempt) !== 9) fail('Invalid submission.');

        $puzzle = getOrCreateDailyPuzzle($pdo, $today);
        $correct = ($attempt == $puzzle['solution']);
        if ($correct && $uid !== null) {
            $pdo->prepare('INSERT INTO puzzle_progress (user_id, puzzle_date) VALUES (?, ?) ON DUPLICATE KEY UPDATE user_id = user_id')
                ->execute([$uid, $today]);
        }
        respond(['correct' => $correct]);
        break;
    }

    // Round 120 rewrite — the user's own words: "you can put daily regional
    // news paper only, no need highlighted news." Round 119's headline
    // feed (Google News RSS, per-scope caching, the regional-language
    // toggle) is gone entirely; see the round-120 comment block above
    // NOMINATIM_USER_AGENT for why. All that's left is: resolve the
    // passenger's live location to a state (falling back to West Bengal,
    // this app's own home base, when there's no location to resolve), and
    // hand back the matching e-paper link list.
    case 'my_news': {
        // Round 107: News defaults to hidden from real passengers until
        // the admin explicitly publishes it (admin_profile.news_published —
        // see admin_profile_update below) — the admin's own "More for you"
        // preview (a negative currentMoreForYouUserId(), never a real
        // passenger) always sees it regardless, since that's the whole
        // point of a preview: testing it before it goes live.
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT news_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) {
            respond(['published' => false, 'region' => null, 'epaper' => []]);
            break;
        }

        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;

        $region = null;
        if (is_numeric($rawLat) && is_numeric($rawLng) && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180) {
            $region = resolveNewsRegion($pdo, (float)$rawLat, (float)$rawLng);
        }
        $stateName = $region['state'] ?? 'West Bengal';

        respond([
            'published' => true,
            'region' => ['state' => $stateName, 'detected' => $region !== null],
            'epaper' => epapersForRegion($stateName),
        ]);
        break;
    }

    // Reads whatever refresh_movies last cached — never fetches live. See
    // ENTERTAINMENT_LANGUAGES/fetchTmdbCategory()/tmdbGet() above and the
    // 'refresh_movies' case below for how movies_cache actually gets
    // filled. A scope that's never been fetched yet (fresh install,
    // migration not run, TMDB key not set up yet, or a scheduler not set
    // up) simply comes back with an empty items array and a null
    // fetched_at — the dashboard shows "no picks yet" for that scope
    // rather than an error.
    case 'my_movies': {
        // Round 107: Entertainment defaults to hidden from real passengers
        // until the admin explicitly publishes it (admin_profile.
        // entertainment_published) — same reasoning as my_news above.
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT entertainment_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) {
            respond(['published' => false, 'movies' => ['items' => [], 'fetched_at' => null], 'webseries' => ['items' => [], 'fetched_at' => null]]);
            break;
        }
        $rows = [];
        try {
            $rows = $pdo->query('SELECT scope, items_json, fetched_at FROM movies_cache')->fetchAll();
        } catch (PDOException $e) {
            // movies_cache doesn't exist yet (migrate_v34.php not run) —
            // same "just show nothing" treatment as an empty table.
        }
        $out = ['published' => true, 'movies' => null, 'webseries' => null];
        foreach ($rows as $r) {
            $items = json_decode($r['items_json'], true);
            $out[$r['scope']] = [
                'items' => is_array($items) ? $items : [],
                'fetched_at' => $r['fetched_at'],
            ];
        }
        foreach ($out as $scope => $val) {
            if ($val === null) $out[$scope] = ['items' => [], 'fetched_at' => null];
        }
        respond($out);
        break;
    }

    // A passenger actually navigating into Weather, Daily news, Games, or
    // Entertainment (not the silent background prefetch every dashboard
    // load already does) — logged for the admin's new Engagement tab.
    // Fire-and-forget from the frontend; never fails the request even if
    // logging itself hits a problem (see logEngagement()).
    // Round 110: widened from the original 4 "More for you" sections to
    // every top-level dashboard screen (see dashboard.html's
    // ENGAGEMENT_SECTIONS/DASH_SCREEN_TITLES) so the admin's new "App
    // Analytics" tab can show which sections of the whole app get used
    // most, not just this corner of it. engagement_log.section is a plain
    // VARCHAR now (migrate_v37.php), not an ENUM, so this in_array() is
    // the only place the allowed set is actually enforced.
    case 'log_engagement': {
        $uid = currentUserId();
        $section = (string)($input['section'] ?? '');
        $validSections = ['weather', 'news', 'games', 'entertainment', 'today', 'payment', 'bookings', 'partner', 'book', 'more', 'profile'];
        if (!in_array($section, $validSections, true)) fail('Invalid section.');
        logEngagement($pdo, $uid, $section, 'opened');
        respond(['ok' => true]);
        break;
    }

    // ---------- App Analytics (round 110) ----------
    // Two small, fire-and-forget endpoints feeding the admin's new "App
    // Analytics" tab (installs and time-in-app) — see admin_app_analytics
    // further below for the read side, and log_install just below this
    // one for the third piece (installs).

    // Per-visit time-in-app tracking (round 110). dashboard.html mints a
    // random client_session_id into sessionStorage the moment login/resume
    // finishes, then pings this roughly every 30 seconds while the tab
    // stays open and visible — never while backgrounded, and never from
    // the admin's own "More for you" preview. The gap since the previous
    // ping is added to that one visit's duration_seconds, capped at 90s
    // (3x the expected interval) so a laptop left asleep mid-visit, or a
    // network hiccup that delays a ping, can't silently inflate the
    // number — a real passenger action, not idle time, is always live and
    // this stays close to actual time spent. Requires a real passenger
    // login, same gate as log_engagement above.
    case 'log_session_heartbeat': {
        $uid = currentUserId($pdo);
        $clientSessionId = substr((string)($input['client_session_id'] ?? ''), 0, 64);
        if ($clientSessionId === '') fail('Missing session id.');
        try {
            $stmt = $pdo->prepare('SELECT id, last_heartbeat_at FROM app_sessions WHERE user_id = ? AND client_session_id = ?');
            $stmt->execute([$uid, $clientSessionId]);
            $existing = $stmt->fetch();
            if ($existing) {
                $gap = max(0, time() - strtotime($existing['last_heartbeat_at']));
                $gap = min($gap, 90);
                $pdo->prepare('UPDATE app_sessions SET duration_seconds = duration_seconds + ?, last_heartbeat_at = NOW() WHERE id = ?')
                    ->execute([$gap, $existing['id']]);
            } else {
                $pdo->prepare('INSERT INTO app_sessions (user_id, client_session_id, started_at, last_heartbeat_at, duration_seconds) VALUES (?, ?, NOW(), NOW(), 0)')
                    ->execute([$uid, $clientSessionId]);
            }
        } catch (\Throwable $e) {
            // Table doesn't exist yet (migrate_v37.php not run) — swallowed
            // the same way logEngagement()/log_install above do.
        }
        respond(['ok' => true]);
        break;
    }

    // Logs one PWA install. Deliberately PUBLIC — installing is possible
    // straight from the public board before any login (see index.html's
    // own copy of the install-prompt code), so this can't require a
    // session. Whoever is logged in at that exact moment (if anyone) gets
    // attributed; otherwise the row is anonymous but still counts toward
    // the total. Never fails the request — a passenger's install
    // shouldn't visibly break over an analytics write.
    case 'log_install': {
        $platform = substr((string)($input['platform'] ?? 'unknown'), 0, 20);
        $source = substr((string)($input['source'] ?? 'unknown'), 0, 20);
        $uid = currentUserId($pdo);
        // uid <= 0 covers the admin's own "More for you" shadow identity
        // (round 107) — an admin testing the app on their own device isn't
        // a passenger install, so it's logged the same as "not logged in."
        $realUid = ($uid !== null && $uid > 0) ? $uid : null;
        try {
            $pdo->prepare('INSERT INTO app_installs (user_id, platform, source) VALUES (?, ?, ?)')
                ->execute([$realUid, $platform, $source]);
        } catch (\Throwable $e) {
            // Table doesn't exist yet (migrate_v37.php not run) — swallowed
            // the same way logEngagement() above does.
        }
        respond(['ok' => true]);
        break;
    }

    // Other active, registered passengers this passenger could challenge
    // to Tic-Tac-Toe — excludes themselves and anyone with no WhatsApp
    // number on file (the challenge invite is sent as a click-to-send
    // WhatsApp message, same as every other passenger-to-passenger nudge
    // in this app, so there'd be no way to actually reach someone
    // without one).
    case 'games_opponents': {
        $uid = currentMoreForYouUserId($pdo);
        // id > 0 is belt-and-suspenders here — the admin's two shadow rows
        // (ids -1/-2) already have no whatsapp_number, so they'd never
        // match anyway — but this keeps that exclusion explicit rather
        // than incidental.
        $stmt = $pdo->prepare(
            "SELECT id, name FROM users
             WHERE active = 1 AND id > 0 AND id != ? AND whatsapp_number IS NOT NULL AND whatsapp_number != ''
             ORDER BY name"
        );
        $stmt->execute([$uid]);
        respond(['opponents' => $stmt->fetchAll()]);
        break;
    }

    // Every match (pending invite sent/received, active, or completed)
    // this passenger is part of, newest-first — feeds the Games hub
    // screen's own match list.
    case 'games_matches': {
        $uid = currentMoreForYouUserId($pdo);
        $stmt = $pdo->prepare(
            "SELECT m.id, m.status, m.board, m.turn_user_id, m.result, m.created_at, m.updated_at,
                    m.player1_id, m.player2_id, u1.name AS player1_name, u2.name AS player2_name
             FROM game_matches m
             JOIN users u1 ON u1.id = m.player1_id
             JOIN users u2 ON u2.id = m.player2_id
             WHERE m.player1_id = ? OR m.player2_id = ?
             ORDER BY m.updated_at DESC
             LIMIT 30"
        );
        $stmt->execute([$uid, $uid]);
        $out = array_map(function ($m) use ($uid) {
            $isPlayer1 = (int)$m['player1_id'] === $uid;
            return [
                'id' => (int)$m['id'],
                'status' => $m['status'],
                'board' => $m['board'],
                'my_symbol' => $isPlayer1 ? 'X' : 'O',
                'opponent_name' => $isPlayer1 ? $m['player2_name'] : $m['player1_name'],
                'is_my_turn' => $m['turn_user_id'] !== null && (int)$m['turn_user_id'] === $uid,
                'i_am_challenger' => $isPlayer1,
                'result' => $m['result'],
                'i_won' => $m['result'] === null ? null : (
                    ($m['result'] === 'player1_win' && $isPlayer1) || ($m['result'] === 'player2_win' && !$isPlayer1)
                ),
                'created_at' => $m['created_at'],
                'updated_at' => $m['updated_at'],
            ];
        }, $stmt->fetchAll());
        respond(['matches' => $out]);
        break;
    }

    // Starts a new pending match and returns the opponent's WhatsApp
    // number so the frontend can open a pre-filled wa.me link right
    // away — the invite itself travels over WhatsApp, not push, so it
    // reaches someone even if they don't have the app open. One open
    // (pending or active) match per pair at a time in either direction,
    // so repeatedly tapping "Challenge" can't pile up duplicate matches
    // against the same person.
    case 'games_challenge': {
        $uid = currentMoreForYouUserId($pdo);
        $opponentId = (int)($input['opponent_id'] ?? 0);
        if ($opponentId <= 0 || $opponentId === $uid) fail('Pick a valid opponent.');

        $oppStmt = $pdo->prepare('SELECT id, name, whatsapp_number FROM users WHERE id = ? AND active = 1');
        $oppStmt->execute([$opponentId]);
        $opponent = $oppStmt->fetch();
        if (!$opponent) fail('That passenger is not available to challenge.', 404);

        $existing = $pdo->prepare(
            "SELECT id FROM game_matches
             WHERE status IN ('pending','active')
             AND ((player1_id = ? AND player2_id = ?) OR (player1_id = ? AND player2_id = ?))"
        );
        $existing->execute([$uid, $opponentId, $opponentId, $uid]);
        if ($existing->fetch()) fail("You already have an open match with {$opponent['name']} — finish or cancel that one first.", 409);

        $meStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $meStmt->execute([$uid]);
        $myName = $meStmt->fetchColumn() ?: 'A fellow passenger';

        $pdo->prepare("INSERT INTO game_matches (game_type, player1_id, player2_id, status) VALUES ('tictactoe', ?, ?, 'pending')")
            ->execute([$uid, $opponentId]);
        $matchId = (int)$pdo->lastInsertId();

        logEngagement($pdo, $uid, 'games', 'tictactoe_challenge_sent');
        sendPushToUser($pdo, $opponentId, '🎮 Tic-Tac-Toe challenge', "$myName challenged you to a game! Open More for you > Games to accept.");

        // opponent_whatsapp deliberately not returned — this endpoint
        // used to hand the challenger another passenger's raw WhatsApp
        // number so the frontend could offer an optional wa.me deep link
        // ("In-app + WhatsApp" notify choice). That's passenger-to-
        // passenger number exposure the app otherwise goes out of its way
        // to avoid everywhere else, so as of this round the challenge is
        // always in-app only — see dashboard.html's own comment where
        // that notify-choice UI used to live.
        respond([
            'ok' => true,
            'match_id' => $matchId,
            'opponent_name' => $opponent['name'],
            'my_name' => $myName,
        ]);
        break;
    }

    // Only the challenged passenger (player2) may accept/decline their
    // own pending invite.
    case 'games_respond': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);
        $accept = !empty($input['accept']);

        $stmt = $pdo->prepare('SELECT * FROM game_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        if ((int)$m['player2_id'] !== $uid) fail('Only the challenged passenger can respond to this invite.', 403);
        if ($m['status'] !== 'pending') fail('This invite is no longer pending.', 409);

        if ($accept) {
            $pdo->prepare("UPDATE game_matches SET status = 'active', turn_user_id = player1_id WHERE id = ?")->execute([$matchId]);
            logEngagement($pdo, $uid, 'games', 'tictactoe_challenge_accepted');
            sendPushToUser($pdo, (int)$m['player1_id'], '🎮 Challenge accepted', 'Your Tic-Tac-Toe match has started — your move!');
        } else {
            $pdo->prepare("UPDATE game_matches SET status = 'declined' WHERE id = ?")->execute([$matchId]);
            logEngagement($pdo, $uid, 'games', 'tictactoe_challenge_declined');
        }
        respond(['ok' => true]);
        break;
    }

    // Withdraws a pending invite the current passenger sent, or forfeits
    // (the other player wins outright) an active match either player is
    // in — a casual "time pass" game should always have a clean way out
    // rather than leaving a match stuck open forever.
    case 'games_cancel': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM game_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        $isPlayer1 = (int)$m['player1_id'] === $uid;
        $isPlayer2 = (int)$m['player2_id'] === $uid;
        if (!$isPlayer1 && !$isPlayer2) fail('Not your match.', 403);

        if ($m['status'] === 'pending') {
            if (!$isPlayer1) fail('Only the challenger can cancel a pending invite.', 403);
            $pdo->prepare("UPDATE game_matches SET status = 'cancelled' WHERE id = ?")->execute([$matchId]);
            respond(['ok' => true]);
            break;
        }
        if ($m['status'] === 'active') {
            $result = $isPlayer1 ? 'player2_win' : 'player1_win';
            $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];
            $pdo->prepare("UPDATE game_matches SET status = 'completed', result = ?, turn_user_id = NULL WHERE id = ?")
                ->execute([$result, $matchId]);
            logEngagement($pdo, $uid, 'games', 'tictactoe_match_forfeited');
            sendPushToUser($pdo, $opponentId, '🎮 Tic-Tac-Toe', 'Your opponent forfeited — you win this round!');
            respond(['ok' => true]);
            break;
        }
        fail('This match cannot be cancelled.', 409);
        break;
    }

    // A single move — validated server-side regardless of what the
    // frontend thinks the board looks like (whose turn it actually is,
    // that the match is actually active, that the square is actually
    // empty), so a stale/out-of-sync client can never corrupt a match.
    case 'games_move': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);
        $position = (int)($input['position'] ?? -1);
        if ($position < 0 || $position > 8) fail('Invalid board position.');

        $stmt = $pdo->prepare('SELECT * FROM game_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        if ($m['status'] !== 'active') fail('This match is not active.', 409);
        if ((int)$m['turn_user_id'] !== $uid) fail("It's not your turn.", 409);

        $isPlayer1 = (int)$m['player1_id'] === $uid;
        $mySymbol = $isPlayer1 ? 'X' : 'O';
        $board = $m['board'];
        if ($board[$position] !== '-') fail('That square is already taken.', 409);

        $board[$position] = $mySymbol;
        $winner = tictactoeWinner($board);
        $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];

        if ($winner === 'draw') {
            $pdo->prepare("UPDATE game_matches SET board = ?, status = 'completed', result = 'draw', turn_user_id = NULL WHERE id = ?")
                ->execute([$board, $matchId]);
            logEngagement($pdo, $uid, 'games', 'tictactoe_match_completed:draw');
            sendPushToUser($pdo, $opponentId, '🎮 Tic-Tac-Toe', "It's a draw!");
        } elseif ($winner === 'X' || $winner === 'O') {
            $result = ($winner === 'X') ? 'player1_win' : 'player2_win';
            $pdo->prepare("UPDATE game_matches SET board = ?, status = 'completed', result = ?, turn_user_id = NULL WHERE id = ?")
                ->execute([$board, $result, $matchId]);
            logEngagement($pdo, $uid, 'games', 'tictactoe_match_completed:won');
            sendPushToUser($pdo, $opponentId, '🎮 Tic-Tac-Toe', 'You lost this round — want a rematch?');
        } else {
            $pdo->prepare('UPDATE game_matches SET board = ?, turn_user_id = ? WHERE id = ?')
                ->execute([$board, $opponentId, $matchId]);
            sendPushToUser($pdo, $opponentId, '🎮 Your move', 'Your Tic-Tac-Toe opponent just moved — your turn!');
        }
        respond(['ok' => true]);
        break;
    }

    // Polled every couple of seconds by the frontend while a match
    // screen is open — this app runs on plain shared PHP/MySQL hosting
    // with no live/websocket connection available, so fast polling is
    // what actually stands in for "real-time" here; see the project doc
    // for the full reasoning.
    case 'games_state': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);
        $stmt = $pdo->prepare(
            "SELECT m.*, u1.name AS player1_name, u2.name AS player2_name
             FROM game_matches m
             JOIN users u1 ON u1.id = m.player1_id
             JOIN users u2 ON u2.id = m.player2_id
             WHERE m.id = ?"
        );
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        if ((int)$m['player1_id'] !== $uid && (int)$m['player2_id'] !== $uid) fail('Not your match.', 403);

        $isPlayer1 = (int)$m['player1_id'] === $uid;
        respond([
            'id' => (int)$m['id'],
            'status' => $m['status'],
            'board' => $m['board'],
            'my_symbol' => $isPlayer1 ? 'X' : 'O',
            'opponent_name' => $isPlayer1 ? $m['player2_name'] : $m['player1_name'],
            'is_my_turn' => $m['turn_user_id'] !== null && (int)$m['turn_user_id'] === $uid,
            'result' => $m['result'],
            'i_won' => $m['result'] === null ? null : (
                ($m['result'] === 'player1_win' && $isPlayer1) || ($m['result'] === 'player2_win' && !$isPlayer1)
            ),
        ]);
        break;
    }

    // Today's 5-question set — see todaysTriviaQuestionIds() above. If
    // this passenger has already completed today's quiz, the correct
    // answers and their own picks are included too (so they can review
    // what they got right/wrong); otherwise correct_option is withheld
    // from every question so the frontend can't just read it off the
    // response before submitting.
    case 'trivia_today': {
        $uid = currentMoreForYouUserId($pdo);
        $today = date('Y-m-d');

        $attemptStmt = $pdo->prepare('SELECT score, total, answers_json FROM trivia_attempts WHERE user_id = ? AND quiz_date = ?');
        $attemptStmt->execute([$uid, $today]);
        $attempt = $attemptStmt->fetch();

        $ids = todaysTriviaQuestionIds($pdo);
        if (!$ids) { respond(['available' => false]); break; }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $cols = 'id, question, option_a, option_b, option_c, option_d' . ($attempt ? ', correct_option' : '');
        $qStmt = $pdo->prepare("SELECT $cols FROM trivia_questions WHERE id IN ($placeholders)");
        $qStmt->execute($ids);
        $byId = [];
        foreach ($qStmt->fetchAll() as $r) $byId[(int)$r['id']] = $r;

        $questions = [];
        foreach ($ids as $id) {
            if (!isset($byId[$id])) continue;
            $q = $byId[$id];
            $out = [
                'id' => (int)$q['id'],
                'question' => $q['question'],
                'options' => ['a' => $q['option_a'], 'b' => $q['option_b'], 'c' => $q['option_c'], 'd' => $q['option_d']],
            ];
            if ($attempt) $out['correct_option'] = $q['correct_option'];
            $questions[] = $out;
        }
        respond([
            'available' => true,
            'questions' => $questions,
            'already_completed' => (bool)$attempt,
            'score' => $attempt ? (int)$attempt['score'] : null,
            'total' => $attempt ? (int)$attempt['total'] : count($questions),
            'your_answers' => $attempt ? json_decode($attempt['answers_json'], true) : null,
        ]);
        break;
    }

    // One attempt per day — enforced for real by trivia_attempts' own
    // UNIQUE (user_id, quiz_date) key (the pre-check below is just for a
    // clean error message rather than a raw duplicate-key exception
    // reaching the frontend on a genuine race).
    case 'trivia_submit': {
        $uid = currentMoreForYouUserId($pdo);
        $today = date('Y-m-d');
        $answers = is_array($input['answers'] ?? null) ? $input['answers'] : [];
        if (!$answers) fail('No answers submitted.');

        $ids = todaysTriviaQuestionIds($pdo);
        if (!$ids) fail('No trivia questions available right now.');

        $existing = $pdo->prepare('SELECT id FROM trivia_attempts WHERE user_id = ? AND quiz_date = ?');
        $existing->execute([$uid, $today]);
        if ($existing->fetch()) fail("You've already played today's trivia — come back tomorrow for a new set.", 409);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $qStmt = $pdo->prepare("SELECT id, correct_option FROM trivia_questions WHERE id IN ($placeholders)");
        $qStmt->execute($ids);
        $correctById = [];
        foreach ($qStmt->fetchAll() as $r) $correctById[(int)$r['id']] = $r['correct_option'];

        $score = 0;
        $cleanAnswers = [];
        foreach ($ids as $qid) {
            $picked = $answers[(string)$qid] ?? $answers[$qid] ?? null;
            if (!in_array($picked, ['a', 'b', 'c', 'd'], true)) $picked = null;
            $cleanAnswers[$qid] = $picked;
            if ($picked !== null && isset($correctById[$qid]) && $picked === $correctById[$qid]) $score++;
        }

        try {
            $pdo->prepare('INSERT INTO trivia_attempts (user_id, quiz_date, score, total, answers_json) VALUES (?, ?, ?, ?, ?)')
                ->execute([$uid, $today, $score, count($ids), json_encode($cleanAnswers)]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') fail("You've already played today's trivia — come back tomorrow for a new set.", 409);
            throw $e;
        }

        logEngagement($pdo, $uid, 'games', "trivia_completed:{$score}/" . count($ids));
        respond(['ok' => true, 'score' => $score, 'total' => count($ids)]);
        break;
    }

    // ---------------- Group games: Trivia Room / Word Chain / Poll (round 91) ----------------
    // Small, invite-only (4-6 passenger) group games under the Games hub,
    // alongside 1:1 Tic-Tac-Toe above. All three share game_rooms/
    // game_room_players for invite+lobby handling; only the "active room"
    // gameplay differs per type (see trivia_room_answers/word_chain_words/
    // poll_votes below). Same click-to-send-WhatsApp-optional invite
    // pattern as games_challenge above, and the same polling-based "live"
    // updates (no websocket/persistent process on this hosting).

    // Starter "this or that" prompts a host can pick from when creating a
    // Poll room (or they can write their own custom question instead).
    case 'grouproom_poll_prompts': {
        $rows = $pdo->query('SELECT id, question, option_a, option_b FROM poll_prompts WHERE active = 1 ORDER BY question')->fetchAll();
        respond(['prompts' => $rows]);
        break;
    }

    // Creates a new room and invites the chosen passengers — mirrors
    // games_challenge's shape (returns each invitee's WhatsApp number so
    // the frontend can offer an optional wa.me nudge per invitee; the
    // in-app push below always fires regardless of that choice).
    case 'grouproom_create': {
        $uid = currentMoreForYouUserId($pdo);
        $roomType = (string)($input['room_type'] ?? '');
        if (!in_array($roomType, ['trivia', 'word_chain', 'poll'], true)) fail('Invalid game type.');

        $inviteIds = array_values(array_unique(array_map('intval', is_array($input['invite_user_ids'] ?? null) ? $input['invite_user_ids'] : [])));
        $inviteIds = array_values(array_filter($inviteIds, function ($id) use ($uid) { return $id > 0 && $id !== $uid; }));
        if (count($inviteIds) < 3) fail('Invite at least 3 other passengers (a room needs at least 4 players including you).');
        if (count($inviteIds) > 5) fail('A room can have at most 6 players — invite up to 5 others.');

        $placeholders = implode(',', array_fill(0, count($inviteIds), '?'));
        $invStmt = $pdo->prepare("SELECT id, name, whatsapp_number FROM users WHERE id IN ($placeholders) AND active = 1");
        $invStmt->execute($inviteIds);
        $invitees = $invStmt->fetchAll();
        if (count($invitees) !== count($inviteIds)) fail('One or more invited passengers is not available.');

        $config = [];
        if ($roomType === 'trivia') {
            $qIds = $pdo->query('SELECT id FROM trivia_questions WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
            if (!$qIds) fail('No trivia questions available right now.');
            // One-time pick for this room, never needs to reproduce later —
            // unlike solo Daily Trivia's todaysTriviaQuestionIds() above, a
            // plain shuffle() is fine here (see that function's own comment
            // for why solo trivia avoids it).
            shuffle($qIds);
            $config['question_ids'] = array_values(array_slice($qIds, 0, min(5, count($qIds))));
        } elseif ($roomType === 'poll') {
            $promptId = (int)($input['prompt_id'] ?? 0);
            $customQuestion = trim((string)($input['question'] ?? ''));
            $customA = trim((string)($input['option_a'] ?? ''));
            $customB = trim((string)($input['option_b'] ?? ''));
            if ($promptId > 0) {
                $pStmt = $pdo->prepare('SELECT question, option_a, option_b FROM poll_prompts WHERE id = ? AND active = 1');
                $pStmt->execute([$promptId]);
                $prompt = $pStmt->fetch();
                if (!$prompt) fail('That prompt is no longer available — pick another.');
                $config['question'] = $prompt['question'];
                $config['option_a'] = $prompt['option_a'];
                $config['option_b'] = $prompt['option_b'];
            } elseif ($customQuestion !== '' && $customA !== '' && $customB !== '') {
                $config['question'] = $customQuestion;
                $config['option_a'] = $customA;
                $config['option_b'] = $customB;
            } else {
                fail('Pick a prompt or write your own question with two options.');
            }
        }
        // word_chain needs no config — the frontend simply plays the next
        // word once the room is active.

        $meStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $meStmt->execute([$uid]);
        $myName = $meStmt->fetchColumn() ?: 'A fellow passenger';

        $pdo->prepare("INSERT INTO game_rooms (room_type, host_id, status, max_players, config_json) VALUES (?, ?, 'waiting', 6, ?)")
            ->execute([$roomType, $uid, json_encode($config)]);
        $roomId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO game_room_players (room_id, user_id, status, responded_at) VALUES (?, ?, 'joined', NOW())")
            ->execute([$roomId, $uid]);
        $inviteStmt = $pdo->prepare("INSERT INTO game_room_players (room_id, user_id, status) VALUES (?, ?, 'invited')");
        foreach ($invitees as $inv) {
            $inviteStmt->execute([$roomId, $inv['id']]);
        }

        $typeLabel = ['trivia' => 'Trivia Room', 'word_chain' => 'Word Chain', 'poll' => 'This or That'][$roomType];
        logEngagement($pdo, $uid, 'games', "grouproom_created:{$roomType}");
        foreach ($invitees as $inv) {
            sendPushToUser($pdo, (int)$inv['id'], "👥 $typeLabel invite", "$myName invited you to a $typeLabel game! Open More for you > Games to join.");
        }

        // Same as games_challenge above — invitees[].whatsapp used to
        // expose each invitee's raw number to the host for an optional
        // wa.me nudge link; removed this round so room invites stay
        // in-app only, like every other passenger-to-passenger
        // notification in the app.
        respond([
            'ok' => true,
            'room_id' => $roomId,
            'room_type' => $roomType,
            'my_name' => $myName,
            'invitees' => array_map(function ($inv) {
                return ['id' => (int)$inv['id'], 'name' => $inv['name']];
            }, $invitees),
        ]);
        break;
    }

    // Every room (invite pending/waiting/active/completed/cancelled) this
    // passenger is part of, newest-first — feeds each group game hub's
    // "your rooms" list.
    case 'grouproom_list': {
        $uid = currentMoreForYouUserId($pdo);
        $stmt = $pdo->prepare(
            "SELECT r.id, r.room_type, r.status, r.host_id, r.turn_user_id, r.created_at, r.updated_at,
                    h.name AS host_name, my.status AS my_status
             FROM game_rooms r
             JOIN game_room_players my ON my.room_id = r.id AND my.user_id = ?
             JOIN users h ON h.id = r.host_id
             ORDER BY r.updated_at DESC
             LIMIT 30"
        );
        $stmt->execute([$uid]);
        $rooms = $stmt->fetchAll();

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM game_room_players WHERE room_id = ? AND status = 'joined'");
        $out = [];
        foreach ($rooms as $r) {
            $roomId = (int)$r['id'];
            $countStmt->execute([$roomId]);
            $out[] = [
                'id' => $roomId,
                'room_type' => $r['room_type'],
                'status' => $r['status'],
                'is_host' => (int)$r['host_id'] === $uid,
                'host_name' => $r['host_name'],
                'my_status' => $r['my_status'],
                'is_my_turn' => $r['turn_user_id'] !== null && (int)$r['turn_user_id'] === $uid,
                'joined_count' => (int)$countStmt->fetchColumn(),
                'created_at' => $r['created_at'],
                'updated_at' => $r['updated_at'],
            ];
        }
        respond(['rooms' => $out]);
        break;
    }

    // Only the invited passenger may accept/decline their own pending
    // invite — mirrors games_respond above.
    case 'grouproom_respond': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $accept = !empty($input['accept']);

        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        $player = groupRoomPlayerRow($pdo, $roomId, $uid);
        if (!$player) fail('You were not invited to this room.', 403);
        if ($player['status'] !== 'invited') fail('You already responded to this invite.', 409);
        if ($room['status'] !== 'waiting') fail('This room is no longer accepting responses.', 409);

        $newStatus = $accept ? 'joined' : 'declined';
        $pdo->prepare('UPDATE game_room_players SET status = ?, responded_at = NOW() WHERE room_id = ? AND user_id = ?')
            ->execute([$newStatus, $roomId, $uid]);

        $meStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $meStmt->execute([$uid]);
        $myName = $meStmt->fetchColumn() ?: 'A passenger';
        logEngagement($pdo, $uid, 'games', "grouproom_{$newStatus}");
        if ($accept) {
            sendPushToUser($pdo, (int)$room['host_id'], '👥 Room update', "$myName joined your game room!");
        }
        respond(['ok' => true]);
        break;
    }

    // Host-only: moves a room from 'waiting' to 'active' once enough
    // passengers have joined. Assigns word_chain's turn order here (a
    // one-time shuffle, same non-determinism reasoning as grouproom_create
    // above) — trivia and poll don't need a turn at all.
    case 'grouproom_start': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ((int)$room['host_id'] !== $uid) fail('Only the host can start this room.', 403);
        if ($room['status'] !== 'waiting') fail('This room has already started or ended.', 409);

        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        if (count($joined) < 3) fail('At least 3 players (including you) need to join before you can start.');

        $turnUserId = null;
        if ($room['room_type'] === 'word_chain') {
            shuffle($joined);
            $orderStmt = $pdo->prepare('UPDATE game_room_players SET turn_order = ? WHERE id = ?');
            foreach ($joined as $i => $p) {
                $orderStmt->execute([$i, $p['id']]);
            }
            $turnUserId = (int)$joined[0]['user_id'];
        }

        $pdo->prepare("UPDATE game_rooms SET status = 'active', started_at = NOW(), turn_user_id = ? WHERE id = ?")
            ->execute([$turnUserId, $roomId]);

        $typeLabel = ['trivia' => 'Trivia Room', 'word_chain' => 'Word Chain', 'poll' => 'This or That'][$room['room_type']];
        logEngagement($pdo, $uid, 'games', "grouproom_started:{$room['room_type']}");
        foreach ($joined as $p) {
            if ((int)$p['user_id'] === $uid) continue;
            sendPushToUser($pdo, (int)$p['user_id'], "👥 $typeLabel started", 'Your game room just started — open Games to play!');
        }
        respond(['ok' => true]);
        break;
    }

    // Host-only: withdraws a room that's still waiting for invitees to
    // respond — mirrors games_cancel's pending-invite branch above.
    case 'grouproom_cancel': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ((int)$room['host_id'] !== $uid) fail('Only the host can cancel this room.', 403);
        if ($room['status'] !== 'waiting') fail('This room can no longer be cancelled.', 409);
        $pdo->prepare("UPDATE game_rooms SET status = 'cancelled' WHERE id = ?")->execute([$roomId]);
        respond(['ok' => true]);
        break;
    }

    // Host-only: force-completes an active room. Trivia and Poll normally
    // auto-complete on their own once everyone's answered/voted (see
    // grouproom_trivia_submit/grouproom_poll_vote below), but Word Chain
    // has no natural end condition, so this is its only way to finish —
    // and it doubles as an "end it early" escape hatch for the other two.
    case 'grouproom_finish': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ((int)$room['host_id'] !== $uid) fail('Only the host can end this room.', 403);
        if ($room['status'] !== 'active') fail('This room is not currently active.', 409);
        $pdo->prepare("UPDATE game_rooms SET status = 'completed', completed_at = NOW(), turn_user_id = NULL WHERE id = ?")->execute([$roomId]);
        logEngagement($pdo, $uid, 'games', "grouproom_finished:{$room['room_type']}");
        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        foreach ($joined as $p) {
            if ((int)$p['user_id'] === $uid) continue;
            sendPushToUser($pdo, (int)$p['user_id'], '👥 Game room ended', 'The host ended this game room — check the results!');
        }
        respond(['ok' => true]);
        break;
    }

    // Full room detail, including type-specific gameplay data — polled by
    // the frontend every couple of seconds while a room screen is open,
    // same reasoning as games_state above (no live/websocket connection
    // available on this hosting).
    case 'grouproom_state': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        $player = groupRoomPlayerRow($pdo, $roomId, $uid);
        if (!$player) fail('Not your room.', 403);

        $hostStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $hostStmt->execute([$room['host_id']]);
        $hostName = $hostStmt->fetchColumn() ?: '—';

        $playersStmt = $pdo->prepare(
            "SELECT p.user_id, p.status, p.score, p.turn_order, u.name FROM game_room_players p
             JOIN users u ON u.id = p.user_id WHERE p.room_id = ? ORDER BY p.id ASC"
        );
        $playersStmt->execute([$roomId]);
        $players = array_map(function ($p) {
            return ['user_id' => (int)$p['user_id'], 'name' => $p['name'], 'status' => $p['status'], 'score' => (int)$p['score'], 'turn_order' => $p['turn_order'] !== null ? (int)$p['turn_order'] : null];
        }, $playersStmt->fetchAll());

        $config = json_decode($room['config_json'] ?? '{}', true) ?: [];
        $out = [
            'id' => (int)$room['id'],
            'room_type' => $room['room_type'],
            'status' => $room['status'],
            'is_host' => (int)$room['host_id'] === $uid,
            'host_name' => $hostName,
            'my_status' => $player['status'],
            'players' => $players,
            'created_at' => $room['created_at'],
            'started_at' => $room['started_at'],
            'completed_at' => $room['completed_at'],
        ];

        if ($room['room_type'] === 'trivia') {
            $qIds = $config['question_ids'] ?? [];
            $questions = [];
            if ($qIds) {
                $placeholders = implode(',', array_fill(0, count($qIds), '?'));
                $qStmt = $pdo->prepare("SELECT id, question, option_a, option_b, option_c, option_d, correct_option FROM trivia_questions WHERE id IN ($placeholders)");
                $qStmt->execute($qIds);
                $byId = [];
                foreach ($qStmt->fetchAll() as $r) $byId[(int)$r['id']] = $r;

                $myAnsStmt = $pdo->prepare('SELECT question_id, picked_option FROM trivia_room_answers WHERE room_id = ? AND user_id = ?');
                $myAnsStmt->execute([$roomId, $uid]);
                $myAnswers = [];
                foreach ($myAnsStmt->fetchAll() as $r) $myAnswers[(int)$r['question_id']] = $r['picked_option'];

                foreach ($qIds as $qid) {
                    if (!isset($byId[$qid])) continue;
                    $q = $byId[$qid];
                    $answered = isset($myAnswers[$qid]);
                    $entry = [
                        'id' => (int)$q['id'],
                        'question' => $q['question'],
                        'options' => ['a' => $q['option_a'], 'b' => $q['option_b'], 'c' => $q['option_c'], 'd' => $q['option_d']],
                        'answered' => $answered,
                    ];
                    // Withhold the correct answer until this passenger has
                    // actually answered — same reasoning as solo trivia_today.
                    if ($answered) {
                        $entry['correct_option'] = $q['correct_option'];
                        $entry['my_answer'] = $myAnswers[$qid];
                    }
                    $questions[] = $entry;
                }
            }
            $out['questions'] = $questions;
            $out['my_answered_count'] = count(array_filter($questions, function ($q) { return $q['answered']; }));
            $out['total_questions'] = count($questions);
        } elseif ($room['room_type'] === 'word_chain') {
            $wStmt = $pdo->prepare(
                "SELECT w.word, w.position, u.name AS user_name FROM word_chain_words w
                 JOIN users u ON u.id = w.user_id WHERE w.room_id = ? ORDER BY w.position ASC"
            );
            $wStmt->execute([$roomId]);
            $words = $wStmt->fetchAll();
            $out['words'] = $words;
            $out['is_my_turn'] = $room['turn_user_id'] !== null && (int)$room['turn_user_id'] === $uid;
            $lastWord = $words ? $words[count($words) - 1]['word'] : null;
            $out['next_letter'] = $lastWord ? strtoupper(substr($lastWord, -1)) : null;
        } elseif ($room['room_type'] === 'poll') {
            $out['question'] = $config['question'] ?? '';
            $out['option_a'] = $config['option_a'] ?? '';
            $out['option_b'] = $config['option_b'] ?? '';
            $myVoteStmt = $pdo->prepare('SELECT option_index FROM poll_votes WHERE room_id = ? AND user_id = ?');
            $myVoteStmt->execute([$roomId, $uid]);
            $myVote = $myVoteStmt->fetchColumn();
            $out['my_vote'] = $myVote === false ? null : (int)$myVote;
            // Vote counts are withheld until this passenger has voted
            // themselves (or the room is completed) — same "don't leak the
            // answer before you've committed" spirit as trivia above.
            if ($myVote !== false || $room['status'] === 'completed') {
                $countStmt = $pdo->prepare('SELECT option_index, COUNT(*) AS c FROM poll_votes WHERE room_id = ? GROUP BY option_index');
                $countStmt->execute([$roomId]);
                $counts = [0 => 0, 1 => 0];
                foreach ($countStmt->fetchAll() as $r) $counts[(int)$r['option_index']] = (int)$r['c'];
                $out['vote_counts'] = $counts;
            }
        }

        respond($out);
        break;
    }

    // One answer per request (not a bulk submit like solo trivia_submit) —
    // Trivia Room players progress independently and see their own
    // running score, so each pick is validated and scored the moment it's
    // made. Auto-completes the room once every joined player has answered
    // every question.
    case 'grouproom_trivia_submit': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $questionId = (int)($input['question_id'] ?? 0);
        $picked = (string)($input['option'] ?? '');
        if (!in_array($picked, ['a', 'b', 'c', 'd'], true)) fail('Invalid answer.');

        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ($room['room_type'] !== 'trivia') fail('This room is not a Trivia Room.');
        if ($room['status'] !== 'active') fail('This room is not active.', 409);
        $player = groupRoomPlayerRow($pdo, $roomId, $uid);
        if (!$player || $player['status'] !== 'joined') fail('You are not playing in this room.', 403);

        $config = json_decode($room['config_json'] ?? '{}', true) ?: [];
        $qIds = $config['question_ids'] ?? [];
        if (!in_array($questionId, $qIds, true)) fail('That question is not part of this room.');

        $qStmt = $pdo->prepare('SELECT correct_option FROM trivia_questions WHERE id = ?');
        $qStmt->execute([$questionId]);
        $correct = $qStmt->fetchColumn();
        if ($correct === false) fail('Question not found.', 404);
        $isCorrect = ($picked === $correct) ? 1 : 0;

        try {
            $pdo->prepare('INSERT INTO trivia_room_answers (room_id, user_id, question_id, picked_option, is_correct) VALUES (?, ?, ?, ?, ?)')
                ->execute([$roomId, $uid, $questionId, $picked, $isCorrect]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') fail('You already answered this question.', 409);
            throw $e;
        }
        if ($isCorrect) {
            $pdo->prepare('UPDATE game_room_players SET score = score + 1 WHERE room_id = ? AND user_id = ?')->execute([$roomId, $uid]);
        }

        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        $totalNeeded = count($joined) * count($qIds);
        $answeredCountStmt = $pdo->prepare('SELECT COUNT(*) FROM trivia_room_answers WHERE room_id = ?');
        $answeredCountStmt->execute([$roomId]);
        $answeredCount = (int)$answeredCountStmt->fetchColumn();
        if ($totalNeeded > 0 && $answeredCount >= $totalNeeded) {
            $pdo->prepare("UPDATE game_rooms SET status = 'completed', completed_at = NOW() WHERE id = ? AND status = 'active'")->execute([$roomId]);
            logEngagement($pdo, $uid, 'games', 'grouproom_trivia_all_completed');
        }

        logEngagement($pdo, $uid, 'games', 'grouproom_trivia_answer');
        respond(['ok' => true, 'is_correct' => (bool)$isCorrect, 'correct_option' => $correct]);
        break;
    }

    // A single word — validated server-side (whose turn it is, letters
    // only, at least 3 letters, must start with the previous word's last
    // letter, never reused in this room), same "never trust the client"
    // discipline as games_move above. No dictionary check — this app has
    // no word-list/dictionary API available, so (same as the rest of this
    // app's "casual time pass" games) any word meeting those rules is
    // accepted; the group can call out a bad one themselves.
    case 'grouproom_word_submit': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $word = strtolower(trim((string)($input['word'] ?? '')));

        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ($room['room_type'] !== 'word_chain') fail('This room is not a Word Chain.');
        if ($room['status'] !== 'active') fail('This room is not active.', 409);
        if ((int)$room['turn_user_id'] !== $uid) fail("It's not your turn.", 409);

        if (!preg_match('/^[a-z]{3,}$/', $word)) fail('Enter a word of at least 3 letters, letters only.');

        $lastStmt = $pdo->prepare('SELECT word, position FROM word_chain_words WHERE room_id = ? ORDER BY position DESC LIMIT 1');
        $lastStmt->execute([$roomId]);
        $last = $lastStmt->fetch();
        if ($last && $word[0] !== strtolower(substr($last['word'], -1))) {
            fail('Your word must start with "' . strtoupper(substr($last['word'], -1)) . '" — the last letter of "' . $last['word'] . '".');
        }

        $dupStmt = $pdo->prepare('SELECT 1 FROM word_chain_words WHERE room_id = ? AND word = ? LIMIT 1');
        $dupStmt->execute([$roomId, $word]);
        if ($dupStmt->fetch()) fail('That word has already been used in this room.');

        $nextPosition = $last ? (int)$last['position'] + 1 : 1;
        $pdo->prepare('INSERT INTO word_chain_words (room_id, user_id, word, position) VALUES (?, ?, ?, ?)')
            ->execute([$roomId, $uid, $word, $nextPosition]);
        $pdo->prepare('UPDATE game_room_players SET score = score + 1 WHERE room_id = ? AND user_id = ?')->execute([$roomId, $uid]);

        // Advance to the next joined player, round-robin by turn_order.
        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        $order = array_values(array_map(function ($p) { return (int)$p['user_id']; }, $joined));
        $idx = array_search($uid, $order, true);
        $nextUserId = $order[($idx + 1) % count($order)];
        $pdo->prepare('UPDATE game_rooms SET turn_user_id = ? WHERE id = ?')->execute([$nextUserId, $roomId]);

        logEngagement($pdo, $uid, 'games', 'grouproom_word_played');
        sendPushToUser($pdo, $nextUserId, '🔤 Your turn', 'It\'s your turn in Word Chain — the next word starts with "' . strtoupper(substr($word, -1)) . '".');
        respond(['ok' => true]);
        break;
    }

    // One vote per player — auto-completes the room once every joined
    // player has voted.
    case 'grouproom_poll_vote': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);
        $optionIndex = (int)($input['option_index'] ?? -1);
        if (!in_array($optionIndex, [0, 1], true)) fail('Invalid option.');

        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ($room['room_type'] !== 'poll') fail('This room is not a Poll.');
        if ($room['status'] !== 'active') fail('This room is not active.', 409);
        $player = groupRoomPlayerRow($pdo, $roomId, $uid);
        if (!$player || $player['status'] !== 'joined') fail('You are not playing in this room.', 403);

        try {
            $pdo->prepare('INSERT INTO poll_votes (room_id, user_id, option_index) VALUES (?, ?, ?)')
                ->execute([$roomId, $uid, $optionIndex]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') fail('You already voted in this poll.', 409);
            throw $e;
        }

        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        $voteCountStmt = $pdo->prepare('SELECT COUNT(*) FROM poll_votes WHERE room_id = ?');
        $voteCountStmt->execute([$roomId]);
        $voteCount = (int)$voteCountStmt->fetchColumn();
        if (count($joined) > 0 && $voteCount >= count($joined)) {
            $pdo->prepare("UPDATE game_rooms SET status = 'completed', completed_at = NOW() WHERE id = ? AND status = 'active'")->execute([$roomId]);
            logEngagement($pdo, $uid, 'games', 'grouproom_poll_all_voted');
        }

        logEngagement($pdo, $uid, 'games', 'grouproom_poll_voted');
        respond(['ok' => true]);
        break;
    }

    case 'my_update': {
        $uid = currentUserId();
        $fields = [];
        $params = [];
        if (array_key_exists('boarding_point', $input)) {
            $v = trim((string)$input['boarding_point']);
            $fields[] = 'boarding_point = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('drop_point', $input)) {
            $v = trim((string)$input['drop_point']);
            $fields[] = 'drop_point = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('gender', $input)) {
            $fields[] = 'gender = ?'; $params[] = normalizeGender($input['gender']);
        }
        if (!$fields) fail('Nothing to update.');
        $params[] = $uid;
        $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        respond(['ok' => true]);
        break;
    }

    case 'my_change_password': {
        $uid = currentUserId();
        $current = (string)($input['current_password'] ?? '');
        $new = (string)($input['new_password'] ?? '');
        if ($current === '' || $new === '') fail('Enter your current password and a new password.');
        if (strlen($new) < 8) fail('New password must be at least 8 characters.');

        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        if (!$row || empty($row['password_hash']) || !password_verify($current, $row['password_hash'])) {
            // 403, not 401 — apiCall() in dashboard.html treats ANY 401 as
            // "your session died, show the login screen," which would log a
            // passenger out of their own dashboard just for mistyping their
            // current password. 403 (authenticated, but this particular
            // action isn't allowed) reaches the inline error note instead,
            // same as the admin_change_password fix below (round 82).
            fail('Your current password is incorrect.', 403);
        }

        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $uid]);
        respond(['ok' => true]);
        break;
    }

    case 'my_request_create': {
        $uid = currentUserId();
        $date = $input['date'] ?? '';
        $leg = $input['leg'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($leg, ['kc', 'ck'], true)) {
            fail('Missing or invalid fields.');
        }
        // type/note let this same endpoint carry a "modify" or "cancel" ask
        // against an already-confirmed trip, not just a brand-new date —
        // see the "Need a change?" flow on the dashboard's confirmed-
        // bookings card. Ordinary new-trip requests are unaffected: type
        // defaults to 'new' and note stays null, exactly as before this
        // column existed.
        $type = $input['type'] ?? 'new';
        if (!in_array($type, ['new', 'modify', 'cancel'], true)) fail('Invalid request type.');
        $note = trim((string)($input['note'] ?? ''));
        if ($note !== '' && strlen($note) > 300) $note = substr($note, 0, 300);
        if ($type !== 'new' && $note === '') fail('Please describe what you\'d like changed.');

        $dayCheck = $pdo->prepare('SELECT id, kc_cancelled, ck_cancelled FROM days WHERE date = ? AND published = 1');
        $dayCheck->execute([$date]);
        $dayRow = $dayCheck->fetch();
        if (!$dayRow) fail('This date has not been opened for requests yet.', 404);
        // A cancelled leg (cancel_trip, round 95) can't take new requests —
        // same reasoning as the published check just above, just per-leg
        // instead of per-day. Only blocks fresh 'new' requests; a
        // modify/cancel ticket against an already-confirmed trip couldn't
        // exist here anyway once cancel_trip has cleared that leg's seats.
        if ($type === 'new' && !empty($dayRow[$leg . '_cancelled'])) {
            fail('This trip has been cancelled.', 409);
        }

        // A "new" (addition) request and a "modify"/"cancel" request are
        // bounded by the same line, from opposite sides: addition only
        // makes sense for a date/direction the passenger *isn't* already
        // confirmed on, and modify/cancel only makes sense for one they
        // *are* — checked here against `passengers` (the actual seat),
        // not `requests`, since a confirmed trip can come from either an
        // approved request or an admin-direct add (see my_requests's own
        // UNION for why both count). The dashboard's own UI already keeps
        // a passenger from reaching either invalid combination normally
        // (confirmed legs are excluded from the "Request a seat" list;
        // "Need a change?" only appears on rows that are already
        // confirmed) — this is the same rule enforced server-side too.
        $confirmedCheck = $pdo->prepare(
            'SELECT p.id FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE d.date = ? AND p.leg = ? AND p.user_id = ?'
        );
        $confirmedCheck->execute([$date, $leg, $uid]);
        $alreadyConfirmed = (bool)$confirmedCheck->fetch();

        if ($type === 'new' && $alreadyConfirmed) {
            fail('You already have a confirmed trip on this date and direction — use "Need a change?" on your confirmed booking instead.', 409);
        }
        if ($type !== 'new' && !$alreadyConfirmed) {
            fail("You don't have a confirmed trip on this date and direction to request a change for.", 404);
        }

        // One pending change-request per trip at a time — resubmitting
        // while the driver hasn't reviewed the last one yet would just
        // clutter the Requests queue with duplicates.
        if ($type !== 'new') {
            $dupe = $pdo->prepare("SELECT id FROM requests WHERE user_id = ? AND date = ? AND leg = ? AND type != 'new' AND status = 'pending'");
            $dupe->execute([$uid, $date, $leg]);
            if ($dupe->fetch()) fail('You already have a pending change request for this trip.', 409);
        }

        $stmt = $pdo->prepare('INSERT INTO requests (user_id, date, leg, type, note) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$uid, $date, $leg, $type, $note === '' ? null : $note]);
        respond(['id' => (int)$pdo->lastInsertId()]);
        break;
    }

    case 'push_subscribe': {
        $uid = currentUserId();
        $endpoint = trim($input['endpoint'] ?? '');
        $p256dh = trim($input['p256dh'] ?? '');
        $auth = trim($input['auth'] ?? '');
        if ($endpoint === '' || $p256dh === '' || $auth === '') fail('Missing subscription fields.');
        $existing = $pdo->prepare('SELECT id FROM push_subscriptions WHERE endpoint = ?');
        $existing->execute([$endpoint]);
        $row = $existing->fetch();
        if ($row) {
            $pdo->prepare('UPDATE push_subscriptions SET user_id = ?, p256dh = ?, auth = ? WHERE id = ?')->execute([$uid, $p256dh, $auth, $row['id']]);
        } else {
            $pdo->prepare('INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (?, ?, ?, ?)')->execute([$uid, $endpoint, $p256dh, $auth]);
        }
        respond(['ok' => true]);
        break;
    }

    case 'push_unsubscribe': {
        $endpoint = trim($input['endpoint'] ?? '');
        if ($endpoint === '') fail('Missing endpoint.');
        $pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint = ?')->execute([$endpoint]);
        respond(['ok' => true]);
        break;
    }

    // Round 115 — called once the passenger's dashboard has actually shown
    // them the "🎁 New in More for you" nudge (see my_status's
    // driver.more_for_you_update above), so it doesn't show again on
    // their next login. Stamps "now" rather than the update's own
    // timestamp — harmless either way, but "now" also correctly covers
    // the (rare) case where two updates land back-to-back before they
    // next log in.
    case 'my_ack_more_for_you_update': {
        $uid = currentUserId();
        $pdo->prepare('UPDATE users SET mfy_update_seen_at = NOW() WHERE id = ?')->execute([$uid]);
        respond(['ok' => true]);
        break;
    }

    // Lets a logged-in passenger's own dashboard mirror the same live
    // journey timer + distance the admin sees on the Board — but scoped to
    // THEIR OWN ride: this only ever returns something if the currently
    // active trip (if any) is a day/leg this passenger actually has a
    // confirmed seat on, via the same `passengers` table every other
    // per-user check in this file uses. A passenger not on that leg gets
    // back `null`, same as if no trip were active at all — this can never
    // reveal that some other leg's drive is under way.
    case 'trip_progress': {
        $row = $pdo->query(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.distance_km, tl.distance_source,
                    tl.current_lat, tl.current_lng,
                    TIMESTAMPDIFF(SECOND, tl.started_at, NOW()) AS elapsed_seconds
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id
             WHERE tl.status = 'active' LIMIT 1"
        )->fetch();
        if (!$row) respond(['trip' => null]);
        $mine = $pdo->prepare('SELECT 1 FROM passengers WHERE day_id = ? AND leg = ? AND user_id = ? LIMIT 1');
        $mine->execute([$row['day_id'], $row['leg'], currentUserId()]);
        if (!$mine->fetch()) respond(['trip' => null]);
        $row['distance_km'] = $row['distance_km'] !== null ? (float)$row['distance_km'] : null;
        $row['current_lat'] = $row['current_lat'] !== null ? (float)$row['current_lat'] : null;
        $row['current_lng'] = $row['current_lng'] !== null ? (float)$row['current_lng'] : null;
        // This passenger's own boarding/drop point — "original details" for
        // the live card, plus the GPS pin (if the admin has set one) so the
        // browser can compute a live ETA to it. Scoped to currentUserId()
        // only, same as the rest of this endpoint — never another
        // passenger's point.
        $u = $pdo->prepare('SELECT boarding_point, drop_point, boarding_lat, boarding_lng, drop_lat, drop_lng FROM users WHERE id = ?');
        $u->execute([currentUserId()]);
        $me = $u->fetch();
        if ($me) {
            $row['boarding_point'] = $me['boarding_point'];
            $row['drop_point'] = $me['drop_point'];
            foreach (['boarding_lat', 'boarding_lng', 'drop_lat', 'drop_lng'] as $f) {
                $row[$f] = $me[$f] !== null ? (float)$me[$f] : null;
            }
            // Same route-reversal as tripPassengerList() above, and for the
            // same reason: on the return leg this passenger's saved "drop"
            // point is where they actually board, and their saved
            // "boarding" point is where they're actually dropped. Without
            // this, a passenger's own live card would show the wrong label
            // and the ETA countdown would count down to the wrong place on
            // every Candor -> Kalyani trip.
            if ($row['leg'] === 'ck') {
                [$row['boarding_point'], $row['drop_point']] = [$row['drop_point'], $row['boarding_point']];
                [$row['boarding_lat'], $row['drop_lat']] = [$row['drop_lat'], $row['boarding_lat']];
                [$row['boarding_lng'], $row['drop_lng']] = [$row['drop_lng'], $row['boarding_lng']];
            }
        }
        respond(['trip' => $row]);
        break;
    }

    // ---------- admin<->passenger chat (passenger's own thread) ----------
    // One private thread per passenger — see chat_messages in schema.sql.
    // Every action here is implicitly scoped to currentUserId()'s own
    // thread; there is no way for a passenger to read or send into anyone
    // else's.

    case 'chat_history': {
        $uid = currentUserId();
        $rows = $pdo->prepare(
            'SELECT id, sender, message, created_at FROM chat_messages WHERE user_id = ? ORDER BY created_at ASC'
        );
        $rows->execute([$uid]);
        $messages = $rows->fetchAll();
        // Opening/polling the thread is what marks the admin's messages as
        // read from this passenger's side — same "viewing it counts as
        // reading it" behavior a normal chat app has. Only touches rows
        // that are actually unread, so this is cheap to call repeatedly.
        $pdo->prepare("UPDATE chat_messages SET read_at = NOW() WHERE user_id = ? AND sender = 'admin' AND read_at IS NULL")->execute([$uid]);
        respond(['messages' => $messages]);
        break;
    }

    case 'chat_send': {
        $uid = currentUserId();
        $message = trim((string)($input['message'] ?? ''));
        if ($message === '') fail('Message cannot be empty.');
        if (strlen($message) > 1000) $message = substr($message, 0, 1000);
        $pdo->prepare("INSERT INTO chat_messages (user_id, sender, message) VALUES (?, 'passenger', ?)")->execute([$uid, $message]);

        $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $nameStmt->execute([$uid]);
        $name = $nameStmt->fetchColumn() ?: 'A passenger';
        $preview = strlen($message) > 120 ? substr($message, 0, 117) . '...' : $message;
        sendPushToAdmin($pdo, "💬 $name", $preview);

        respond(['ok' => true]);
        break;
    }

    // Lightweight badge poll — just a count, no read-marking side effect
    // (unlike chat_history above), so a passenger's dashboard can show an
    // accurate unread badge on the floating chat button without silently
    // clearing it just because the badge itself was checked.
    case 'chat_unread_count': {
        $uid = currentUserId();
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM chat_messages WHERE user_id = ? AND sender = 'admin' AND read_at IS NULL");
        $stmt->execute([$uid]);
        respond(['count' => (int)$stmt->fetchColumn()]);
        break;
    }

    // ---------- in-app notifications feed (round 113) ----------
    // Every row here was written by notifyUser() — an admin action that
    // changed something about THIS passenger's own booking or payment
    // status. Most recent first, capped at 50 — this is a running feed to
    // glance at, not a full archive, so no date-range picker like the
    // admin's own bounded-list tabs get.

    case 'notifications_list': {
        $uid = currentUserId();
        $rows = $pdo->prepare('SELECT id, title, body, created_at, read_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50');
        $rows->execute([$uid]);
        respond(['notifications' => $rows->fetchAll()]);
        break;
    }

    case 'notifications_unread_count': {
        $uid = currentUserId();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
        $stmt->execute([$uid]);
        respond(['count' => (int)$stmt->fetchColumn()]);
        break;
    }

    // Marks every one of this passenger's own unread notifications read —
    // called the moment the bell panel is opened, same "seeing it is
    // reading it" convention chat_history already uses for admin messages.
    case 'notifications_mark_read': {
        $uid = currentUserId();
        $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL')->execute([$uid]);
        respond(['ok' => true]);
        break;
    }

    // ---------- recurring "auto-book me" requests (passenger's own) ----------
    // A standing rule, per (weekday, leg) — e.g. "every Mon and Wed,
    // K->C" — applied automatically the moment a matching day is created
    // (see applyRecurringRequests(), called from add_day/generate_week).
    // Still just creates an ordinary pending request; the admin still
    // reviews and assigns it like any other. Scoped to currentUserId()
    // throughout, same as every other $USER_ACTIONS case.

    case 'recurring_get': {
        $uid = currentUserId();
        $rows = $pdo->prepare('SELECT weekday, leg, active FROM recurring_requests WHERE user_id = ?');
        $rows->execute([$uid]);
        respond(['rules' => array_map(function ($r) {
            $r['active'] = (bool)$r['active'];
            return $r;
        }, $rows->fetchAll())]);
        break;
    }

    case 'recurring_set': {
        $uid = currentUserId();
        $weekday = $input['weekday'] ?? '';
        $leg = $input['leg'] ?? '';
        if (!in_array($weekday, $GLOBALS['WEEKDAY_KEYS'], true) || !in_array($leg, ['kc', 'ck'], true)) {
            fail('Invalid weekday or leg.');
        }
        $active = !empty($input['active']) ? 1 : 0;
        $pdo->prepare(
            'INSERT INTO recurring_requests (user_id, weekday, leg, active) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE active = VALUES(active)'
        )->execute([$uid, $weekday, $leg, $active]);
        respond(['ok' => true]);
        break;
    }

    case 'login': {
        $pw = (string)($input['password'] ?? '');
        // Throttle bucket is per-IP, not a single shared 'admin' bucket —
        // a fixed identifier meant anyone, anywhere, could lock the real
        // admin out for 15 minutes just by submitting 5 wrong passwords
        // from their own connection (found in a round-104 audit, fixed
        // this round). Scoping by REMOTE_ADDR keeps the "stop unlimited
        // password guessing" protection (still a well-known-default-
        // password risk pre-round-50) while an attacker guessing from one
        // IP no longer collaterally locks out the legitimate admin
        // logging in from a different one.
        $loginIdentifier = 'admin:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        if (tooManyFailedLogins($pdo, $loginIdentifier)) {
            fail('Too many attempts — wait 15 minutes and try again.', 429);
        }
        $adminName = null;
        $adminSlot = null;
        // Round 82: prefer the real `admins` table (hashed passwords) over
        // admin_config.php's plain constants, once migrate_v28.php has
        // populated it — see adminDbRows()'s own comment above for why
        // this falls back cleanly on an install that hasn't migrated yet.
        $dbAdmins = adminDbRows($pdo);
        if ($dbAdmins) {
            foreach ($dbAdmins as $a) {
                if ($pw !== '' && password_verify($pw, $a['password_hash'])) {
                    $adminName = $a['name'];
                    $adminSlot = (int)$a['id'];
                    break;
                }
            }
        } else {
            require __DIR__ . '/admin_config.php';
            // A second named admin is entirely optional and additive — see
            // admin_config.php's own comment. $ADMIN_PASSWORD_2/$ADMIN_NAME/
            // $ADMIN_NAME_2 may simply not exist in an install that hasn't
            // set one up; isset()/empty() on an undefined variable is safe
            // in PHP (no warning). Checking both possible passwords even
            // when the first already matched would leak nothing new via
            // timing here — hash_equals is already constant-time per
            // comparison, and a failed login is rejected the same way
            // regardless of which (if either) came close.
            if ($pw !== '' && isset($ADMIN_PASSWORD) && hash_equals((string)$ADMIN_PASSWORD, $pw)) {
                $adminName = (isset($ADMIN_NAME) && trim((string)$ADMIN_NAME) !== '') ? $ADMIN_NAME : 'Admin';
                $adminSlot = 1;
            } elseif ($pw !== '' && !empty($ADMIN_PASSWORD_2) && hash_equals((string)$ADMIN_PASSWORD_2, $pw)) {
                $adminName = (isset($ADMIN_NAME_2) && trim((string)$ADMIN_NAME_2) !== '') ? $ADMIN_NAME_2 : 'Admin 2';
                $adminSlot = 2;
            }
        }
        if ($adminName === null) {
            recordFailedLogin($pdo, $loginIdentifier);
            fail('Incorrect password.', 401);
        }
        clearFailedLogins($pdo, $loginIdentifier);
        session_regenerate_id(true);
        $_SESSION['is_admin'] = true;
        $_SESSION['admin_name'] = $adminName;
        // Which of the (up to two) admin logins matched — this is the
        // only identity an admin has. Face-lock credentials are enrolled
        // per slot (see webauthn_helper.php's currentWebAuthnOwner()) so
        // "Admin" and "Admin 2" each get their own independent set of
        // enrolled devices; round 82's `admins` table (once migrated)
        // keys on this same slot number too.
        $_SESSION['admin_slot'] = $adminSlot;
        stampDeployEpoch();
        stampSessionActivity();
        respond(['ok' => true, 'admin_name' => $adminName]);
        break;
    }

    case 'logout':
        $_SESSION = [];
        session_destroy();
        respond(['ok' => true]);
        break;

    case 'admin_status': {
        // games_player_id (round 107) is the admin's own "More for you"
        // shadow identity — see currentMoreForYouUserId() in auth.php —
        // handed to dashboard.html's admin-preview boot
        // (?admin_preview=1) so it can greet the admin by name without a
        // second round trip. news_published/entertainment_published are
        // handed over the same way, so that same preview tab can show its
        // own inline "Published to passengers" switches pre-set to the
        // current value. All three are null/omitted-equivalent whenever
        // isAdmin() is false.
        $newsPublished = null;
        $entertainmentPublished = null;
        // Round 114 — same idea, for the four new "More for you" cards.
        $puzzlePublished = null;
        $aqiPublished = null;
        $sunmoonPublished = null;
        $statsPublished = null;
        $essentialsPublished = null;
        if (isAdmin()) {
            $flags = $pdo->query('SELECT news_published, entertainment_published, puzzle_published, aqi_published, sunmoon_published, stats_published, essentials_published FROM admin_profile WHERE id = 1')->fetch();
            if ($flags) {
                $newsPublished = (bool)$flags['news_published'];
                $entertainmentPublished = (bool)$flags['entertainment_published'];
                $puzzlePublished = (bool)$flags['puzzle_published'];
                $aqiPublished = (bool)$flags['aqi_published'];
                $sunmoonPublished = (bool)$flags['sunmoon_published'];
                $statsPublished = (bool)$flags['stats_published'];
                $essentialsPublished = (bool)$flags['essentials_published'];
            }
        }
        respond([
            'isAdmin' => isAdmin(),
            'admin_name' => $_SESSION['admin_name'] ?? 'Admin',
            'app_name' => getAppName($pdo),
            'games_player_id' => isAdmin() ? currentMoreForYouUserId($pdo) : null,
            'news_published' => $newsPublished,
            'entertainment_published' => $entertainmentPublished,
            'puzzle_published' => $puzzlePublished,
            'aqi_published' => $aqiPublished,
            'sunmoon_published' => $sunmoonPublished,
            'stats_published' => $statsPublished,
            'essentials_published' => $essentialsPublished,
        ]);
        break;
    }

    // Change the currently-logged-in admin's own password (round 82) — the
    // in-app tool round 81's admin unlocked by choosing to migrate admin
    // credentials into the database. Mirrors my_change_password (require
    // the current password, at least 8 characters for the new one)
    // exactly, just against the `admins` table instead of `users`. Only
    // works once migrate_v28.php has actually run — see adminDbRows()'s
    // own comment for why an unmigrated install fails cleanly here rather
    // than doing something unsafe to admin_config.php.
    case 'admin_change_password': {
        $slot = (int)($_SESSION['admin_slot'] ?? 0);
        if (!$slot) fail('Could not determine which admin login this is — log out and back in, then try again.', 401);
        $current = (string)($input['current_password'] ?? '');
        $new = (string)($input['new_password'] ?? '');
        if ($current === '' || $new === '') fail('Enter your current password and a new password.');
        if (strlen($new) < 8) fail('New password must be at least 8 characters.');

        $stmt = $pdo->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $stmt->execute([$slot]);
        $row = $stmt->fetch();
        if (!$row) fail('Run migrate_v28.php first — admin passwords aren\'t stored in the database on this install yet.', 409);
        // 403, not 401 — admin.html's apiCall() treats ANY 401 as "your
        // session died, show the login screen," which would boot the admin
        // back to the login screen just for mistyping their current
        // password (found via testing this round). 403 reaches the inline
        // error note instead, same fix applied to my_change_password above.
        if (!password_verify($current, $row['password_hash'])) fail('Your current password is incorrect.', 403);

        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([$hash, $slot]);
        logAdminAction($pdo, 'Change admin password', null);
        respond(['ok' => true]);
        break;
    }

    // Directly set a new password for a passenger, from Users & rates
    // (round 82) — for when a locked-out passenger reaches the admin by
    // phone/WhatsApp rather than submitting a "Forgot password?" request
    // through the app themselves. Unlike password_reset/password_reset_review
    // above, this applies immediately: the admin is already authenticated
    // and is the one setting it, so there's no separate approval step to
    // gate it behind. Any pending self-submitted request for the same
    // passenger is superseded rather than left dangling — otherwise a
    // later Approve on that stale request could silently overwrite the
    // password just set here with whatever the passenger had originally
    // typed.
    case 'admin_reset_passenger_password': {
        $id = (int)($input['id'] ?? 0);
        $new = (string)($input['new_password'] ?? '');
        if (!$id) fail('Missing passenger id.');
        if (strlen($new) < 8) fail('New password must be at least 8 characters.');

        $stmt = $pdo->prepare('SELECT id, name, whatsapp_number FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $user = $stmt->fetch();
        if (!$user) fail('Passenger not found.', 404);

        $hash = password_hash($new, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $id]);
        if ($user['whatsapp_number']) clearFailedLogins($pdo, $user['whatsapp_number']);

        $adminName = $_SESSION['admin_name'] ?? 'Admin';
        // Best-effort — password_reset_requests (migrate_v27.php) may not
        // exist yet on this install; the password set above already
        // succeeded regardless, so a missing table here shouldn't fail
        // the whole action, just skip superseding a request that (on an
        // unmigrated install) couldn't exist in the first place.
        try {
            $pdo->prepare(
                "UPDATE password_reset_requests SET status = 'rejected',
                    reject_reason = 'Superseded by a direct password reset from Users & rates.',
                    decided_at = NOW(), decided_by = ?
                 WHERE user_id = ? AND status = 'pending'"
            )->execute([$adminName, $id]);
        } catch (\PDOException $e) {
            // Not migrated yet — nothing to supersede.
        }

        logAdminAction($pdo, 'Reset passenger password', "For {$user['name']}");
        sendPushToUser($pdo, $id, '🔑 Password reset', 'The admin has set a new password for your account.');
        respond(['ok' => true, 'name' => $user['name']]);
        break;
    }

    // ---------------- admin: board ----------------

    case 'admin_schedule':
        respond(getSchedule($pdo, true));
        break;

    case 'add_day': {
        $date = $input['date'] ?? '';
        $kcTime = trim($input['kc_time'] ?? '') ?: '8.30 - 6.00';
        $ckTime = trim($input['ck_time'] ?? '') ?: '8.30 - 6.00';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('Invalid date.');
        $stmt = $pdo->prepare('INSERT IGNORE INTO days (date, kc_time, ck_time) VALUES (?, ?, ?)');
        $stmt->execute([$date, $kcTime, $ckTime]);
        if ($stmt->rowCount() === 0) fail('That date is already on the board.', 409);
        $newDayId = (int)$pdo->lastInsertId();
        applyRecurringRequests($pdo, $newDayId, $date);
        respond(['id' => $newDayId]);
        break;
    }

    case 'update_day_time': {
        $id = (int)($input['id'] ?? 0);
        $leg = $input['leg'] ?? '';
        $time = trim($input['time'] ?? '');
        if (!$id || $time === '' || !in_array($leg, ['kc', 'ck'], true)) fail('Missing id, leg, or time.');
        $col = $leg === 'kc' ? 'kc_time' : 'ck_time';
        $stmt = $pdo->prepare("UPDATE days SET $col = ? WHERE id = ?");
        $stmt->execute([$time, $id]);
        respond(['ok' => true]);
        break;
    }

    case 'delete_day': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        // Deleting a day cascades to delete every passenger on it (FK
        // ON DELETE CASCADE) — same silent-vanishing problem as removing
        // one passenger at a time, just for everyone on the day at once.
        // Cancel each of their bookings first so nothing disappears
        // without a trace.
        $dateStmt = $pdo->prepare('SELECT date FROM days WHERE id = ?');
        $dateStmt->execute([$id]);
        $date = $dateStmt->fetchColumn();
        if ($date !== false) {
            $rows = $pdo->prepare('SELECT request_id, user_id, leg FROM passengers WHERE day_id = ?');
            $rows->execute([$id]);
            foreach ($rows->fetchAll() as $p) {
                $p['date'] = $date;
                cancelPassengerRecord($pdo, $p);
            }
        }
        $stmt = $pdo->prepare('DELETE FROM days WHERE id = ?');
        $stmt->execute([$id]);
        if ($date !== false) logAdminAction($pdo, 'Delete day', (string)$date);
        respond(['ok' => true]);
        break;
    }

    case 'set_published': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $value = !empty($input['value']) ? 1 : 0;
        $pdo->prepare('UPDATE days SET published = ? WHERE id = ?')->execute([$value, $id]);
        respond(['ok' => true]);
        break;
    }

    case 'set_finalized': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $value = !empty($input['value']) ? 1 : 0;
        $pdo->prepare('UPDATE days SET roster_finalized = ? WHERE id = ?')->execute([$value, $id]);
        respond(['ok' => true]);
        break;
    }

    // Round 129 — "only the new to be published dates will be there as
    // roster open for booking," not every already-published day the
    // "Announce booking open" modal's own week-wide message would
    // otherwise pull in. So this now hands back exactly which days it just
    // flipped to published (id/date/times), captured right before the
    // UPDATE, so the frontend can build that modal's WhatsApp message from
    // only these — never a day that was already public and possibly
    // already announced/booked before this click.
    case 'publish_all_draft': {
        $newlyPublished = $pdo->query('SELECT id, date, kc_time, ck_time FROM days WHERE published = 0 ORDER BY date ASC')->fetchAll();
        $n = $pdo->exec('UPDATE days SET published = 1 WHERE published = 0');
        respond([
            'ok' => true,
            'count' => (int)$n,
            'newly_published' => array_map(function ($r) {
                return ['id' => (int)$r['id'], 'date' => $r['date'], 'kc_time' => $r['kc_time'], 'ck_time' => $r['ck_time']];
            }, $newlyPublished),
        ]);
        break;
    }

    case 'finalize_all_published': {
        $n = $pdo->exec('UPDATE days SET roster_finalized = 1 WHERE published = 1 AND roster_finalized = 0');
        respond(['ok' => true, 'count' => (int)$n]);
        break;
    }

    case 'add_passenger': {
        $dayId = (int)($input['day_id'] ?? 0);
        $leg = $input['leg'] ?? '';
        $userId = isset($input['user_id']) && $input['user_id'] !== '' ? (int)$input['user_id'] : null;
        $name = trim($input['name'] ?? '');
        $rateInput = $input['rate'] ?? null;

        if (!$dayId || !in_array($leg, ['kc', 'ck'], true)) fail('Missing or invalid fields.');

        // A negative id can only be one of the admin's own "More for you"
        // shadow rows (round 107 — see migrate_v36.php) — those exist only
        // so the admin can play/test Games/Trivia, never to be booked onto
        // a real carpool trip as a "passenger," so reject it outright
        // rather than silently falling through to "create a new passenger."
        if ($userId !== null && $userId < 0) fail('Unknown passenger.');

        if ($userId) {
            $u = $pdo->prepare('SELECT id, name, default_rate FROM users WHERE id = ?');
            $u->execute([$userId]);
            $user = $u->fetch();
            if (!$user) fail('Unknown passenger.');
            $name = $user['name'];
            $rate = ($rateInput !== null && $rateInput !== '') ? (float)$rateInput : (float)$user['default_rate'];
        } else {
            // A typed name (rather than an existing passenger picked from the
            // dropdown) now always creates a real row in `users` too — this
            // used to insert a name-only passenger with no user record at
            // all, which meant it could never show up on the Users & rates
            // tab and could never have a boarding point, drop point,
            // WhatsApp number, or gender set for it.
            if ($name === '') fail('Name is required for a new passenger.');
            $rate = ($rateInput !== null && $rateInput !== '') ? (float)$rateInput : 0.00;
            $ins = $pdo->prepare('INSERT INTO users (name, default_rate) VALUES (?, ?)');
            $ins->execute([$name, $rate]);
            $userId = (int)$pdo->lastInsertId();
        }

        $dayDateStmt = $pdo->prepare('SELECT date FROM days WHERE id = ?');
        $dayDateStmt->execute([$dayId]);
        $dayDate = $dayDateStmt->fetchColumn();
        if ($dayDate === false) fail('Unknown day.', 404);

        // Every booking gets a `requests` row now, whichever way it was
        // made — this one links immediately (status already 'assigned',
        // no pending step), so it's part of the same history ledger a
        // self-submitted-then-approved request uses, and so cancelling it
        // later (see cancelPassengerRecord) has something real to update
        // instead of having to invent a record retroactively.
        $reqStmt = $pdo->prepare("INSERT INTO requests (user_id, date, leg, status, type, created_by) VALUES (?, ?, ?, 'assigned', 'new', 'admin')");
        $reqStmt->execute([$userId, $dayDate, $leg]);
        $requestId = (int)$pdo->lastInsertId();

        $ord = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) AS maxOrder FROM passengers WHERE day_id = ? AND leg = ?');
        $ord->execute([$dayId, $leg]);
        $nextOrder = (int)$ord->fetch()['maxOrder'] + 1;

        $stmt = $pdo->prepare('INSERT INTO passengers (day_id, leg, name, sort_order, user_id, request_id, rate) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$dayId, $leg, $name, $nextOrder, $userId, $requestId, $rate]);
        // Round 113: this used to be the one direct-booking path with no
        // notification at all — a passenger added straight from the Board
        // (rather than through their own request being assigned) had no
        // way to know unless they happened to open the app and look.
        $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        notifyUser($pdo, $userId, '✅ You\'ve been added to a ride', "You've been booked on the $legLabel ride on {$dayDate}.");
        respond(['id' => (int)$pdo->lastInsertId(), 'user_id' => $userId]);
        break;
    }

    case 'update_passenger': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $hasName = array_key_exists('name', $input);
        $hasRate = array_key_exists('rate', $input);
        if (!$hasName && !$hasRate) fail('Nothing to update.');

        // A passenger's name and rate are one value for that person, not a
        // per-trip setting — editing either one here, from a single day's
        // chip on the Board, updates every day/leg they're already on (and,
        // for a linked passenger, the Users & rates record itself) exactly
        // the same as editing from Users & rates does. Whichever screen the
        // edit is made from, the result is the same: it's now their name/
        // rate everywhere, not just on this one trip.
        $userIdStmt = $pdo->prepare('SELECT user_id FROM passengers WHERE id = ?');
        $userIdStmt->execute([$id]);
        $row = $userIdStmt->fetch();
        if (!$row) fail('Unknown passenger.');
        $userId = $row['user_id'];

        if ($hasName) {
            $name = trim($input['name']);
            if ($name === '') fail('Name cannot be empty.');
            if ($userId) {
                $pdo->prepare('UPDATE passengers SET name = ? WHERE user_id = ?')->execute([$name, $userId]);
                $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $userId]);
            } else {
                $pdo->prepare('UPDATE passengers SET name = ? WHERE id = ?')->execute([$name, $id]);
            }
        }
        if ($hasRate) {
            $rate = ($input['rate'] === null || $input['rate'] === '') ? null : (float)$input['rate'];
            if ($userId) {
                $pdo->prepare('UPDATE passengers SET rate = ? WHERE user_id = ?')->execute([$rate, $userId]);
                // users.default_rate can't be NULL — clearing a rate blank
                // clears it everywhere it's shown, but leaves the default
                // rate used for future adds as it was.
                if ($rate !== null) {
                    $pdo->prepare('UPDATE users SET default_rate = ? WHERE id = ?')->execute([$rate, $userId]);
                }
            } else {
                $pdo->prepare('UPDATE passengers SET rate = ? WHERE id = ?')->execute([$rate, $id]);
            }
        }
        logAdminAction($pdo, 'Edit passenger', ($hasName ? "name→{$name} " : '') . ($hasRate ? "rate→{$input['rate']}" : ''));
        respond(['ok' => true]);
        break;
    }

    case 'set_passenger_paid': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $paid = !empty($input['paid']) ? 1 : 0;
        $pdo->prepare('UPDATE passengers SET paid = ? WHERE id = ?')->execute([$paid, $id]);
        // Round 113: the Collection tab's own Paid/Due toggle used to be
        // completely silent to the passenger — this is the "collection
        // received... should be communicated" gap from the security/
        // notification review. Fetched after the update so the message
        // reflects the leg/date this exact row is for.
        $row = $pdo->prepare(
            "SELECT p.user_id, p.leg, d.date FROM passengers p JOIN days d ON d.id = p.day_id WHERE p.id = ?"
        );
        $row->execute([$id]);
        $p = $row->fetch();
        if ($p) {
            $legLabel = $p['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
            if ($paid) {
                notifyUser($pdo, (int)$p['user_id'], '✅ Payment received', "Your payment for the $legLabel ride on {$p['date']} has been marked received. Thanks!");
            } else {
                notifyUser($pdo, (int)$p['user_id'], 'Payment status updated', "Your payment for the $legLabel ride on {$p['date']} has been marked as still due.");
            }
        }
        respond(['ok' => true]);
        break;
    }

    // Every self-reported payment reference on record, most recent first
    // — the Payments tab's own list. Deliberately its own action rather
    // than folded into admin_schedule: payment_submissions is a brand-new
    // table this round, so an install that hasn't run migrate_v22.php yet
    // would have this one query fail — kept separate so that only the
    // Payments tab itself degrades (admin.html's own try/catch shows "run
    // the migration"), instead of that failure taking down the single
    // bundled query the whole rest of the dashboard (Board, Requests,
    // Collection, everything) depends on.
    case 'payment_submissions_list': {
        $rows = $pdo->query(
            "SELECT ps.id, ps.passenger_id, ps.user_id, u.name AS user_name, d.date, p.leg, ps.amount,
                    ps.reference_number, ps.status, ps.reject_reason, ps.submitted_at, ps.reviewed_at, ps.reviewed_by
             FROM payment_submissions ps
             JOIN passengers p ON p.id = ps.passenger_id
             JOIN days d ON d.id = p.day_id
             JOIN users u ON u.id = ps.user_id
             ORDER BY ps.submitted_at DESC"
        )->fetchAll();
        foreach ($rows as &$r) {
            $r['amount'] = (float)$r['amount'];
        }
        unset($r);
        respond(['submissions' => $rows]);
        break;
    }

    // Confirming or rejecting one self-reported payment. Confirming flips
    // the linked booking's own `passengers.paid` flag — the exact same
    // column the Collection tab's "Mark paid"/"✓ Paid" toggle already
    // reads and writes, so there's nothing separate to keep in sync: the
    // moment this runs, that passenger's row on the Board/Collection/
    // History tabs all show Paid too. Rejecting requires a reason, which
    // is pushed straight to the passenger so they know what to fix or
    // resubmit.
    case 'payment_review': {
        $id = (int)($input['id'] ?? 0);
        $decision = $input['decision'] ?? '';
        if (!$id || !in_array($decision, ['confirm', 'reject'], true)) fail('Missing id or invalid decision.');

        $stmt = $pdo->prepare('SELECT * FROM payment_submissions WHERE id = ?');
        $stmt->execute([$id]);
        $sub = $stmt->fetch();
        if (!$sub) fail('Submission not found.', 404);
        if ($sub['status'] !== 'pending') fail('This submission was already reviewed.', 409);

        $adminName = $_SESSION['admin_name'] ?? 'Admin';
        $amountStr = number_format((float)$sub['amount'], 2);

        if ($decision === 'confirm') {
            $pdo->prepare("UPDATE payment_submissions SET status = 'confirmed', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                ->execute([$adminName, $id]);
            $pdo->prepare('UPDATE passengers SET paid = 1 WHERE id = ?')->execute([$sub['passenger_id']]);
            logAdminAction($pdo, 'Confirm payment', "Ref {$sub['reference_number']}, ₹$amountStr");
            notifyUser($pdo, (int)$sub['user_id'], '✅ Payment confirmed', "Your payment of ₹$amountStr has been confirmed. Thanks!");
        } else {
            $reason = trim((string)($input['reason'] ?? ''));
            if ($reason === '') fail('A reason is required to reject a payment.');
            $pdo->prepare("UPDATE payment_submissions SET status = 'rejected', reject_reason = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                ->execute([$reason, $adminName, $id]);
            logAdminAction($pdo, 'Reject payment', "Ref {$sub['reference_number']}: $reason");
            notifyUser($pdo, (int)$sub['user_id'], '⚠️ Payment not confirmed', "Your payment reference wasn't confirmed: $reason");
        }
        respond(['ok' => true]);
        break;
    }

    // Every pending/approved/rejected password-reset request on record,
    // most recent first — the Password resets tab's own list. Its own
    // action for the same reason payment_submissions_list is its own
    // action: password_reset_requests is a brand-new table this round, so
    // an install that hasn't run migrate_v27.php yet only fails this one
    // query (admin.html's own try/catch shows "run the migration")
    // instead of taking down admin_schedule's single bundled query.
    case 'password_reset_requests_list': {
        $rows = $pdo->query(
            "SELECT prr.id, prr.user_id, u.name AS user_name, u.whatsapp_number,
                    prr.status, prr.reject_reason, prr.requested_at, prr.decided_at, prr.decided_by
             FROM password_reset_requests prr
             JOIN users u ON u.id = prr.user_id
             ORDER BY prr.requested_at DESC"
        )->fetchAll();
        respond(['requests' => $rows]);
        break;
    }

    // Approving or rejecting one pending password-reset request.
    // Approving is the only moment the originally-submitted (hashed)
    // password actually reaches users.password_hash — see password_reset
    // above for why this two-step design exists. Also lifts any login
    // lockout on the number, same as the old immediate-reset flow did,
    // since the passenger is about to try logging in with the new
    // password. Rejecting requires a reason, pushed to the passenger —
    // though unlike a payment rejection, this passenger may well be
    // logged out with nowhere to see it except a push notification, so
    // the admin.html UI also offers a wa.me link as a manual backup.
    case 'password_reset_review': {
        $id = (int)($input['id'] ?? 0);
        $decision = $input['decision'] ?? '';
        if (!$id || !in_array($decision, ['approve', 'reject'], true)) fail('Missing id or invalid decision.');

        $stmt = $pdo->prepare('SELECT * FROM password_reset_requests WHERE id = ?');
        $stmt->execute([$id]);
        $reqRow = $stmt->fetch();
        if (!$reqRow) fail('Request not found.', 404);
        if ($reqRow['status'] !== 'pending') fail('This request was already reviewed.', 409);

        $userStmt = $pdo->prepare('SELECT id, name, whatsapp_number FROM users WHERE id = ?');
        $userStmt->execute([$reqRow['user_id']]);
        $user = $userStmt->fetch();
        if (!$user) fail('That passenger account no longer exists.', 404);

        $adminName = $_SESSION['admin_name'] ?? 'Admin';

        if ($decision === 'approve') {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([$reqRow['new_password_hash'], $user['id']]);
            $pdo->prepare("UPDATE password_reset_requests SET status = 'approved', decided_at = NOW(), decided_by = ? WHERE id = ?")
                ->execute([$adminName, $id]);
            if ($user['whatsapp_number']) clearFailedLogins($pdo, $user['whatsapp_number']);
            logAdminAction($pdo, 'Approve password reset', "For {$user['name']}");
            notifyUser($pdo, (int)$user['id'], '✅ Password reset approved', 'Your new password is active — you can log in with it now.');
        } else {
            $reason = trim((string)($input['reason'] ?? ''));
            if ($reason === '') fail('A reason is required to reject a password reset.');
            $pdo->prepare("UPDATE password_reset_requests SET status = 'rejected', reject_reason = ?, decided_at = NOW(), decided_by = ? WHERE id = ?")
                ->execute([$reason, $adminName, $id]);
            logAdminAction($pdo, 'Reject password reset', "For {$user['name']}: $reason");
            notifyUser($pdo, (int)$user['id'], '⚠️ Password reset not approved', "Your password reset wasn't approved: $reason");
        }
        respond(['ok' => true]);
        break;
    }

    // Turns a 'tentative' seat (see request_assign's tentative flag) into a
    // normal 'confirmed' one — the one-click "Confirm" button on a
    // Tentative chip/history row. Nothing about the seat itself changes
    // (same day, leg, rate, sort order) — only the status flag and the
    // badge/colour it drives everywhere it's shown.
    case 'passenger_confirm': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $stmt = $pdo->prepare(
            "SELECT p.id, p.user_id, p.leg, p.status, d.date
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.id = ?"
        );
        $stmt->execute([$id]);
        $passenger = $stmt->fetch();
        if (!$passenger) fail('Passenger not found.', 404);
        if ($passenger['status'] !== 'tentative') fail('This booking is already confirmed.', 409);

        $pdo->prepare("UPDATE passengers SET status = 'confirmed' WHERE id = ?")->execute([$id]);

        if ($passenger['user_id']) {
            $legLabel = $passenger['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
            notifyUser($pdo, (int)$passenger['user_id'], '✅ Booking confirmed', "Your $legLabel ride on {$passenger['date']} is now fully confirmed.");
        }
        respond(['ok' => true]);
        break;
    }

    // The reverse of passenger_confirm above: takes an already-'confirmed'
    // seat and demotes it back to 'tentative' — for when the admin needs to
    // flag a booking that was solid as no longer certain (a passenger's own
    // plans changed, a seat needs re-checking, etc.), not just at the
    // moment a new request is first accepted. Same seat, same day/leg/rate
    // — only the status flag and the badge/colour it drives everywhere
    // (the Board chip, Booking History, the passenger's own dashboard)
    // change.
    case 'passenger_make_tentative': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $stmt = $pdo->prepare(
            "SELECT p.id, p.user_id, p.name, p.leg, p.status, d.date
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.id = ?"
        );
        $stmt->execute([$id]);
        $passenger = $stmt->fetch();
        if (!$passenger) fail('Passenger not found.', 404);
        if ($passenger['status'] !== 'confirmed') fail('This booking is already tentative.', 409);

        $pdo->prepare("UPDATE passengers SET status = 'tentative' WHERE id = ?")->execute([$id]);

        $legLabel = $passenger['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        if ($passenger['user_id']) {
            notifyUser($pdo, (int)$passenger['user_id'], '📌 Booking now tentative', "Your $legLabel ride on {$passenger['date']} has been marked tentative — the admin will confirm it again soon.");
        }
        logAdminAction($pdo, 'Mark tentative', "{$passenger['name']} — $legLabel {$passenger['date']}");
        respond(['ok' => true]);
        break;
    }

    case 'remove_passenger': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $row = $pdo->prepare('SELECT p.request_id, p.user_id, p.leg, p.name, p.day_id, d.date FROM passengers p JOIN days d ON d.id = p.day_id WHERE p.id = ?');
        $row->execute([$id]);
        $passenger = $row->fetch();
        if ($passenger) cancelPassengerRecord($pdo, $passenger);
        $stmt = $pdo->prepare('DELETE FROM passengers WHERE id = ?');
        $stmt->execute([$id]);
        if ($passenger) {
            logAdminAction($pdo, 'Remove passenger', ($passenger['name'] ?? 'Unknown') . ' — ' . ($passenger['leg'] === 'kc' ? 'K→C' : 'C→K') . ' ' . $passenger['date']);
            // A confirmed seat just freed up — see if the oldest still-
            // pending request for this exact day/leg can now take it.
            tryAutoPromoteWaitlist($pdo, (int)$passenger['day_id'], $passenger['leg']);
        }
        respond(['ok' => true]);
        break;
    }

    case 'save_defaults': {
        $defaults = $input['defaults'] ?? [];
        if (!is_array($defaults)) fail('Invalid defaults payload.');
        $stmt = $pdo->prepare('UPDATE weekday_defaults SET active = ?, kc_time = ?, ck_time = ? WHERE weekday = ?');
        foreach ($defaults as $day => $def) {
            if (!in_array($day, $GLOBALS['WEEKDAY_KEYS'], true)) continue;
            $active = !empty($def['active']) ? 1 : 0;
            $kcTime = trim($def['kc_time'] ?? '') ?: '8.30 - 6.00';
            $ckTime = trim($def['ck_time'] ?? '') ?: '8.30 - 6.00';
            $stmt->execute([$active, $kcTime, $ckTime, $day]);
        }
        respond(['ok' => true]);
        break;
    }

    case 'generate_week': {
        $start = $input['start'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) fail('Invalid start date.');
        $defaultsRows = $pdo->query('SELECT weekday, active, kc_time, ck_time FROM weekday_defaults')->fetchAll();
        $defaults = [];
        foreach ($defaultsRows as $r) $defaults[$r['weekday']] = $r;

        $startDt = DateTime::createFromFormat('Y-m-d', $start);
        if (!$startDt) fail('Invalid start date.');

        $insert = $pdo->prepare('INSERT IGNORE INTO days (date, kc_time, ck_time) VALUES (?, ?, ?)');
        $added = 0;
        $skipped = 0;
        for ($i = 0; $i < 7; $i++) {
            $d = clone $startDt;
            $d->modify("+{$i} day");
            $key = $GLOBALS['WEEKDAY_KEYS'][(int)$d->format('w')];
            $def = $defaults[$key] ?? null;
            if (!$def || !$def['active']) continue;
            $insert->execute([$d->format('Y-m-d'), $def['kc_time'], $def['ck_time']]);
            if ($insert->rowCount() > 0) {
                $added++;
                applyRecurringRequests($pdo, (int)$pdo->lastInsertId(), $d->format('Y-m-d'));
            } else {
                $skipped++;
            }
        }
        respond(['added' => $added, 'skipped' => $skipped]);
        break;
    }

    // ---------------- admin: users & rates ----------------

    case 'user_add': {
        $name = trim($input['name'] ?? '');
        $rate = isset($input['default_rate']) && $input['default_rate'] !== '' ? (float)$input['default_rate'] : 0.00;
        $boarding = isset($input['boarding_point']) ? trim($input['boarding_point']) : '';
        $drop = isset($input['drop_point']) ? trim($input['drop_point']) : '';
        $whatsapp = isset($input['whatsapp_number']) ? normalizeWhatsapp($input['whatsapp_number']) : '';
        $gender = normalizeGender($input['gender'] ?? '');
        if ($name === '') fail('Name is required.');
        try {
            $stmt = $pdo->prepare('INSERT INTO users (name, default_rate, boarding_point, drop_point, whatsapp_number, gender) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$name, $rate, $boarding === '' ? null : $boarding, $drop === '' ? null : $drop, $whatsapp === '' ? null : $whatsapp, $gender]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') fail('That WhatsApp number is already used by another passenger.', 409);
            throw $e;
        }
        respond(['id' => (int)$pdo->lastInsertId()]);
        break;
    }

    case 'user_update': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $fields = [];
        $params = [];

        if (array_key_exists('name', $input)) {
            $name = trim($input['name']);
            if ($name === '') fail('Name cannot be empty.');
            $fields[] = 'name = ?';
            $params[] = $name;
        }
        if (array_key_exists('default_rate', $input)) {
            $fields[] = 'default_rate = ?';
            $params[] = (float)$input['default_rate'];
        }
        if (array_key_exists('boarding_point', $input)) {
            $boarding = trim((string)$input['boarding_point']);
            $fields[] = 'boarding_point = ?';
            $params[] = $boarding === '' ? null : $boarding;
        }
        if (array_key_exists('drop_point', $input)) {
            $drop = trim((string)$input['drop_point']);
            $fields[] = 'drop_point = ?';
            $params[] = $drop === '' ? null : $drop;
        }
        // One-time GPS pin for boarding/drop (see migrate_v18.php). Each
        // pair is set/cleared together — sending null (or omitting) clears
        // the pin, e.g. from the 📍 "clear" option in the Users & rates
        // tab, so a passenger's live ETA cleanly falls back to "location
        // not set" rather than keeping a stale coordinate.
        foreach (['boarding_lat' => 'boarding_lng', 'drop_lat' => 'drop_lng'] as $latKey => $lngKey) {
            if (!array_key_exists($latKey, $input) && !array_key_exists($lngKey, $input)) continue;
            $lat = $input[$latKey] ?? null;
            $lng = $input[$lngKey] ?? null;
            if ($lat === null || $lat === '' || $lng === null || $lng === '') {
                $fields[] = "$latKey = ?"; $params[] = null;
                $fields[] = "$lngKey = ?"; $params[] = null;
                continue;
            }
            if (!is_numeric($lat) || !is_numeric($lng) || (float)$lat < -90 || (float)$lat > 90 || (float)$lng < -180 || (float)$lng > 180) {
                fail('Invalid GPS coordinates.');
            }
            $fields[] = "$latKey = ?"; $params[] = round((float)$lat, 7);
            $fields[] = "$lngKey = ?"; $params[] = round((float)$lng, 7);
        }
        if (array_key_exists('whatsapp_number', $input)) {
            $whatsapp = normalizeWhatsapp($input['whatsapp_number']);
            $fields[] = 'whatsapp_number = ?';
            $params[] = $whatsapp === '' ? null : $whatsapp;
        }
        if (array_key_exists('gender', $input)) {
            $fields[] = 'gender = ?';
            $params[] = normalizeGender($input['gender']);
        }
        if (array_key_exists('active', $input)) {
            $fields[] = 'active = ?';
            $params[] = !empty($input['active']) ? 1 : 0;
        }
        if (!$fields) fail('Nothing to update.');
        $params[] = $id;
        try {
            $pdo->prepare('UPDATE users SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') fail('That WhatsApp number is already used by another passenger.', 409);
            throw $e;
        }

        // A passenger's name and rate are one value for that person, not a
        // per-trip setting — cascade onto every day/leg this user is already
        // on (Board chips, Collection tab, WhatsApp reminders all read this
        // same passengers data), exactly as editing name/rate from a single
        // day's chip on the Board also now cascades back here (see
        // update_passenger). Whichever screen the edit is made from, the
        // result is the same everywhere.
        if (array_key_exists('name', $input)) {
            $pdo->prepare('UPDATE passengers SET name = ? WHERE user_id = ?')->execute([$name, $id]);
        }
        if (array_key_exists('default_rate', $input)) {
            $pdo->prepare('UPDATE passengers SET rate = ? WHERE user_id = ?')->execute([(float)$input['default_rate'], $id]);
        }

        // Same scope as update_passenger's own logging — name/rate only,
        // not every field (boarding point, GPS pin, active toggle) this
        // action can also touch, to keep the log meaningful rather than noisy.
        if (array_key_exists('name', $input) || array_key_exists('default_rate', $input)) {
            $bits = [];
            if (array_key_exists('name', $input)) $bits[] = "name→{$name}";
            if (array_key_exists('default_rate', $input)) $bits[] = "rate→{$input['default_rate']}";
            logAdminAction($pdo, 'Edit passenger (Users & rates)', implode(' ', $bits));
        }

        respond(['ok' => true]);
        break;
    }

    case 'admin_profile_update': {
        $fields = [];
        $params = [];
        // Round 115 — before anything else, snapshot the CURRENT value of
        // every "publish to passengers" flag this call might touch, so we
        // can tell afterward which ones just flipped OFF->ON (a newly
        // published card, worth announcing) as opposed to already being
        // on, or being turned off (nothing to announce either way). Only
        // bothers querying if this call actually touches one of them.
        $publishKeys = array_keys(moreForYouFeatureLabels());
        $touchesPublish = false;
        foreach ($publishKeys as $k) {
            if (array_key_exists($k, $input)) { $touchesPublish = true; break; }
        }
        $before = [];
        if ($touchesPublish) {
            try {
                $before = $pdo->query('SELECT ' . implode(', ', $publishKeys) . ' FROM admin_profile WHERE id = 1')->fetch() ?: [];
            } catch (PDOException $e) {
                $before = []; // pre-migrate_v39 install — nothing to compare against yet
            }
        }
        if (array_key_exists('whatsapp_number', $input)) {
            $v = normalizeWhatsapp($input['whatsapp_number']);
            $fields[] = 'whatsapp_number = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('start_point', $input)) {
            $v = trim((string)$input['start_point']);
            $fields[] = 'start_point = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('end_point', $input)) {
            $v = trim((string)$input['end_point']);
            $fields[] = 'end_point = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('gender', $input)) {
            $fields[] = 'gender = ?'; $params[] = normalizeGender($input['gender']);
        }
        if (array_key_exists('app_name', $input)) {
            $v = trim((string)$input['app_name']);
            if ($v === '') fail('App name cannot be empty.');
            if (mb_strlen($v) > 60) fail('App name is too long (60 characters max).');
            $fields[] = 'app_name = ?'; $params[] = $v;
        }
        if (array_key_exists('upi_vpa', $input)) {
            // Free text, not validated against a strict VPA pattern —
            // UPI handles vary by provider and a false-negative regex
            // would just be annoying to work around. Worst case a typo'd
            // VPA makes the Pay link fail on the passenger's UPI app,
            // which is no worse than a typo'd WhatsApp number already is
            // elsewhere in this app.
            $v = trim((string)$input['upi_vpa']);
            if (mb_strlen($v) > 100) fail('UPI ID is too long (100 characters max).');
            $fields[] = 'upi_vpa = ?'; $params[] = $v === '' ? null : $v;
        }
        if (array_key_exists('payments_enabled', $input)) {
            // The passenger-facing payment flow's on/off switch — see
            // migrate_v25.php. Turning this off doesn't touch upi_vpa or any
            // rate/paid data; it only changes what dashboard.html renders
            // for the Pay button and reference-submission UI (still shows
            // the amount due either way — see renderPaymentDue()).
            $fields[] = 'payments_enabled = ?'; $params[] = !empty($input['payments_enabled']) ? 1 : 0;
        }
        if (array_key_exists('news_published', $input)) {
            // Round 107 — "publish to passengers" switch, set inline on the
            // admin's own News tile (admin.html's new "More for you"
            // section), not from this Profile tab at all — but it's stored
            // here on the same admin_profile row as everything else above,
            // so this one action still covers it. See migrate_v36.php.
            $fields[] = 'news_published = ?'; $params[] = !empty($input['news_published']) ? 1 : 0;
        }
        if (array_key_exists('entertainment_published', $input)) {
            // Same as news_published just above, for the Entertainment tile.
            $fields[] = 'entertainment_published = ?'; $params[] = !empty($input['entertainment_published']) ? 1 : 0;
        }
        // Round 114 — same "publish to passengers" switches, set inline on
        // each new card in the admin's own "More for you" preview, for the
        // Daily Puzzle/Air Quality/Sun & Moon/My Commute Stats cards.
        if (array_key_exists('puzzle_published', $input)) {
            $fields[] = 'puzzle_published = ?'; $params[] = !empty($input['puzzle_published']) ? 1 : 0;
        }
        if (array_key_exists('aqi_published', $input)) {
            $fields[] = 'aqi_published = ?'; $params[] = !empty($input['aqi_published']) ? 1 : 0;
        }
        if (array_key_exists('sunmoon_published', $input)) {
            $fields[] = 'sunmoon_published = ?'; $params[] = !empty($input['sunmoon_published']) ? 1 : 0;
        }
        if (array_key_exists('stats_published', $input)) {
            $fields[] = 'stats_published = ?'; $params[] = !empty($input['stats_published']) ? 1 : 0;
        }
        // Round 123 — same pattern, for the new Essentials card (a curated
        // list of daily-need app links — see ESSENTIAL_APPS below).
        if (array_key_exists('essentials_published', $input)) {
            $fields[] = 'essentials_published = ?'; $params[] = !empty($input['essentials_published']) ? 1 : 0;
        }
        if (array_key_exists('max_seats', $input)) {
            // Round 113 — "seats per car," at the admin's own request
            // ("Max Seat availability will be variable controlled by
            // admin"). A sane bound rather than trusting any integer —
            // 1 to 20 comfortably covers everything from a bike to a
            // minibus without allowing an obviously-mistyped value.
            $v = (int)$input['max_seats'];
            if ($v < 1 || $v > 20) fail('Seats per car must be between 1 and 20.');
            $fields[] = 'max_seats = ?'; $params[] = $v;
        }
        if (!$fields) fail('Nothing to update.');
        // The admin_profile row (id=1) is seeded by schema.sql/migrate_v8.php;
        // this UPDATE assumes it already exists rather than upserting, so a
        // skipped migration fails loudly (0 rows affected is harmless here —
        // PDO doesn't throw on that) rather than silently creating a second row.
        $pdo->prepare('UPDATE admin_profile SET ' . implode(', ', $fields) . ' WHERE id = 1')->execute($params);

        // Round 115 — now that the update above has actually run, see
        // which (if any) of the flags snapshotted at the top just turned
        // on for the first time in this call, and if so, post + push the
        // automatic "🎁 New in More for you" nudge (public board banner
        // for 24h, one-time passenger dashboard nudge — see
        // getMoreForYouUpdateForPublic()/my_status above).
        $moreForYouUpdate = null;
        $moreForYouSent = 0;
        if ($before) {
            $labels = moreForYouFeatureLabels();
            $newlyOn = [];
            foreach ($labels as $key => $label) {
                if (array_key_exists($key, $input) && empty($before[$key]) && !empty($input[$key])) {
                    $newlyOn[] = $label;
                }
            }
            if ($newlyOn) {
                $message = buildMoreForYouUpdateMessage($newlyOn);
                $pdo->prepare('UPDATE admin_profile SET more_for_you_update_text = ?, more_for_you_update_at = NOW() WHERE id = 1')->execute([$message]);
                $moreForYouUpdate = $message;
                $moreForYouSent = sendPushToAllUsers($pdo, '🎁 ' . getAppName($pdo), $message);
            }
        }

        respond(['ok' => true, 'moreForYouUpdate' => $moreForYouUpdate, 'pushEnabled' => pushIsEnabled(), 'moreForYouSent' => $moreForYouSent]);
        break;
    }

    case 'user_delete': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        // Checked explicitly rather than relying on the DB to reject the
        // delete: passengers.user_id is ON DELETE SET NULL and
        // requests.user_id is ON DELETE CASCADE, so a raw DELETE here
        // would silently orphan trip history and wipe request records
        // instead of failing. A person with any history gets deactivated,
        // not deleted.
        $refs = $pdo->prepare('SELECT
            (SELECT COUNT(*) FROM passengers WHERE user_id = ?) +
            (SELECT COUNT(*) FROM requests WHERE user_id = ?) AS c');
        $refs->execute([$id, $id]);
        if ((int)$refs->fetch()['c'] > 0) {
            fail('This person has requests or trips on record — deactivate them instead of deleting.', 409);
        }
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        respond(['ok' => true]);
        break;
    }

    // ---------------- admin: requests ----------------

    case 'admin_request_history': {
        // Every booking ever made, any status, self-submitted or admin-
        // direct — the full ledger. Used by both the Reports tab's
        // "Request history" Excel export and the admin's live "History"
        // tab. Deliberately a separate on-demand action rather than
        // folded into admin_schedule, since this list only grows and
        // admin_schedule is fetched constantly for every other tab. The
        // UNION branch is the same safety net `my_requests` uses, for any
        // passengers row that still has no linked request.
        $rows = $pdo->query(
            "SELECT r.id, r.user_id, u.name AS user_name, r.date, r.leg, r.status, r.type, r.note, r.decline_reason, r.created_by, r.created_at, p.status AS passenger_status
             FROM requests r JOIN users u ON u.id = r.user_id LEFT JOIN passengers p ON p.request_id = r.id
             UNION ALL
             SELECT NULL AS id, p.user_id, u.name AS user_name, d.date AS date, p.leg AS leg, 'assigned' AS status, 'new' AS type, NULL AS note, NULL AS decline_reason, 'admin' AS created_by, NULL AS created_at, p.status AS passenger_status
             FROM passengers p JOIN days d ON d.id = p.day_id JOIN users u ON u.id = p.user_id
             WHERE p.request_id IS NULL
             ORDER BY date DESC, created_at DESC"
        )->fetchAll();
        respond(['requests' => $rows]);
        break;
    }

    case 'request_assign': {
        $requestId = (int)($input['request_id'] ?? 0);
        if (!$requestId) fail('Missing request_id.');
        $rq = $pdo->prepare('SELECT r.*, u.name AS user_name, u.default_rate FROM requests r JOIN users u ON u.id = r.user_id WHERE r.id = ?');
        $rq->execute([$requestId]);
        $request = $rq->fetch();
        if (!$request) fail('Request not found.', 404);
        if ($request['status'] !== 'pending') fail('That request was already handled.', 409);
        // 'Assign' means "give this person a fresh seat" — inserting a new
        // passengers row. For a modify/cancel request that trip is already
        // confirmed (that's what's being changed), so assigning here would
        // silently create a duplicate booking. Those go through
        // 'request_acknowledge' instead, once the admin has made whatever
        // change was asked for on the Board directly.
        if (($request['type'] ?? 'new') !== 'new') {
            fail('This is a modify/cancel request, not a new-seat request — use "Mark handled" after updating the Board.', 409);
        }

        // Make sure the day exists — auto-create it from the weekday default if not.
        $dayStmt = $pdo->prepare('SELECT id FROM days WHERE date = ?');
        $dayStmt->execute([$request['date']]);
        $day = $dayStmt->fetch();
        if ($day) {
            $dayId = (int)$day['id'];
        } else {
            $wd = $GLOBALS['WEEKDAY_KEYS'][(int)(new DateTime($request['date']))->format('w')];
            $defStmt = $pdo->prepare('SELECT kc_time, ck_time FROM weekday_defaults WHERE weekday = ?');
            $defStmt->execute([$wd]);
            $def = $defStmt->fetch();
            $kcTime = $def ? $def['kc_time'] : '8.30 - 6.00';
            $ckTime = $def ? $def['ck_time'] : '8.30 - 6.00';
            $pdo->prepare('INSERT INTO days (date, kc_time, ck_time) VALUES (?, ?, ?)')->execute([$request['date'], $kcTime, $ckTime]);
            $dayId = (int)$pdo->lastInsertId();
        }

        $rateInput = $input['rate'] ?? null;
        $rate = ($rateInput !== null && $rateInput !== '') ? (float)$rateInput : (float)$request['default_rate'];

        $ord = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) AS maxOrder FROM passengers WHERE day_id = ? AND leg = ?');
        $ord->execute([$dayId, $request['leg']]);
        $nextOrder = (int)$ord->fetch()['maxOrder'] + 1;

        // 'Tentative' is the same real seat as a normal Assign — it counts
        // toward MAX_SEATS, shows on the Board/Collection/dashboards — it
        // just carries a 'tentative' status until the admin taps the
        // separate "Confirm" button (passenger_confirm below) on it.
        $tentative = !empty($input['tentative']);
        $status = $tentative ? 'tentative' : 'confirmed';

        $pdo->prepare('INSERT INTO passengers (day_id, leg, name, sort_order, user_id, request_id, rate, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$dayId, $request['leg'], $request['user_name'], $nextOrder, $request['user_id'], $requestId, $rate, $status]);
        $passengerId = (int)$pdo->lastInsertId();

        $pdo->prepare("UPDATE requests SET status = 'assigned' WHERE id = ?")->execute([$requestId]);

        $legLabel = $request['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        if ($tentative) {
            notifyUser($pdo, (int)$request['user_id'], '📌 Request tentatively accepted', "Your $legLabel ride on {$request['date']} has been tentatively accepted — the admin will confirm it soon.");
        } else {
            notifyUser($pdo, (int)$request['user_id'], '✅ Request confirmed', "Your $legLabel ride on {$request['date']} has been accepted.");
        }
        logAdminAction($pdo, $tentative ? 'Tentative accept' : 'Assign', "{$request['user_name']} — $legLabel {$request['date']}");

        respond(['ok' => true, 'day_id' => $dayId, 'passenger_id' => $passengerId]);
        break;
    }

    case 'request_decline': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        // Round 131 — "there should be a small comment box which text will
        // sent via whatsapp say apology with the reason." The Requests
        // tab's own inline decline box now always collects this before it
        // ever calls this action, so it's required here too rather than
        // silently allowed to be blank.
        $reason = trim((string)($input['reason'] ?? ''));
        if ($reason === '') fail('A reason is required to decline a request.');
        $rq = $pdo->prepare("SELECT r.user_id, r.date, r.leg, r.type, u.name AS user_name FROM requests r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.status = 'pending'");
        $rq->execute([$id]);
        $request = $rq->fetch();
        if ($request) {
            $pdo->prepare("UPDATE requests SET status = 'declined', decline_reason = ? WHERE id = ?")->execute([$reason, $id]);
            $legLabel = $request['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
            $type = $request['type'] ?? 'new';
            $body = $type === 'new'
                ? "Your $legLabel ride request for {$request['date']} couldn't be accommodated this time."
                : "Your requested change to your $legLabel ride on {$request['date']} couldn't be made this time — it's still booked as-is.";
            // Same "fold the reason into the existing notification" pattern
            // payment_review's own reject path already uses.
            $body .= " Reason: $reason";
            notifyUser($pdo, (int)$request['user_id'], 'Request update', $body);
            logAdminAction($pdo, 'Decline', "{$request['user_name']} — $legLabel {$request['date']}: $reason");
        }
        respond(['ok' => true]);
        break;
    }

    case 'request_acknowledge': {
        // For a 'cancel' ticket: this action now performs the cancellation
        // itself — finds the actual seat the ticket is about and cancels
        // it the same way a direct Board removal would (cancelPassengerRecord),
        // so a passenger-initiated cancel produces exactly the same result
        // as an admin-initiated one: gone from "confirmed," kept in history
        // as Cancelled, gone from the Board, seat freed for someone else.
        // This used to require the admin to separately go remove the
        // passenger from the Board by hand first — easy to forget, and the
        // two could drift out of sync if only one half was done.
        //
        // For a 'modify' ticket: there's no safe way to automate an
        // arbitrary requested change (different date, different rate,
        // whatever the note says), so the admin still makes that edit on
        // the Board by hand, then calls this just to clear the ticket and
        // let the passenger know it's been looked at.
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $rq = $pdo->prepare("SELECT user_id, date, leg, type FROM requests WHERE id = ? AND status = 'pending'");
        $rq->execute([$id]);
        $request = $rq->fetch();
        if (!$request) fail('Request not found or already handled.', 404);

        if ($request['type'] === 'cancel') {
            $row = $pdo->prepare(
                "SELECT p.id, p.request_id, p.user_id, p.leg, p.day_id, d.date
                 FROM passengers p JOIN days d ON d.id = p.day_id
                 WHERE p.user_id = ? AND d.date = ? AND p.leg = ?
                 LIMIT 1"
            );
            $row->execute([$request['user_id'], $request['date'], $request['leg']]);
            $passenger = $row->fetch();
            if ($passenger) {
                // Also auto-resolves this very ticket to 'handled' (see
                // cancelPassengerRecord) and sends the "Booking cancelled"
                // push, so nothing further is needed here.
                cancelPassengerRecord($pdo, $passenger);
                $pdo->prepare('DELETE FROM passengers WHERE id = ?')->execute([$passenger['id']]);
                // Same as remove_passenger — a seat just freed up here too.
                tryAutoPromoteWaitlist($pdo, (int)$passenger['day_id'], $passenger['leg']);
            } else {
                // The seat was already removed some other way (e.g. the
                // whole day was deleted) — just close the ticket.
                $pdo->prepare("UPDATE requests SET status = 'handled' WHERE id = ?")->execute([$id]);
                $legLabel = $request['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
                notifyUser($pdo, (int)$request['user_id'], 'Request reviewed', "Your requested cancellation of your $legLabel ride on {$request['date']} has been reviewed — check your dashboard.");
            }
            respond(['ok' => true]);
            break;
        }

        // Deliberately 'handled', not 'assigned' — 'assigned' means "this
        // request has a seat" and is what the confirmed-bookings list on
        // the dashboard keys off; using it here would make the same trip
        // show up twice (once from the original booking, once from this
        // ticket about it).
        $pdo->prepare("UPDATE requests SET status = 'handled' WHERE id = ?")->execute([$id]);
        $legLabel = $request['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        notifyUser($pdo, (int)$request['user_id'], 'Request reviewed', "Your requested change to your $legLabel ride on {$request['date']} has been reviewed — check your dashboard.");
        respond(['ok' => true]);
        break;
    }

    case 'request_delete': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $pdo->prepare('DELETE FROM requests WHERE id = ?')->execute([$id]);
        respond(['ok' => true]);
        break;
    }

    // ---------- admin<->passenger chat (admin's inbox) ----------
    // Admin-only (not listed in $PUBLIC_ACTIONS or $USER_ACTIONS above, so
    // these all fall through to requireAdmin()). One private thread per
    // passenger — see chat_messages in schema.sql — the admin's own side
    // of the same actions passenger's get above (chat_history/chat_send).

    case 'admin_chat_list': {
        // Every active passenger, whether or not they've ever messaged —
        // so the admin can start a conversation too, not just reply to
        // one — with each one's last message (if any) and how many of
        // their messages are still unread by the admin. Sorted so the
        // inbox reads like a normal chat app: anyone with unread messages
        // first (most unread first), then everyone else by most recent
        // activity, then alphabetically for anyone with no messages yet.
        $rows = $pdo->query(
            "SELECT u.id AS user_id, u.name,
                    (SELECT message FROM chat_messages WHERE user_id = u.id ORDER BY created_at DESC LIMIT 1) AS last_message,
                    (SELECT sender FROM chat_messages WHERE user_id = u.id ORDER BY created_at DESC LIMIT 1) AS last_sender,
                    (SELECT created_at FROM chat_messages WHERE user_id = u.id ORDER BY created_at DESC LIMIT 1) AS last_at,
                    (SELECT COUNT(*) FROM chat_messages WHERE user_id = u.id AND sender = 'passenger' AND read_at IS NULL) AS unread_count
             FROM users u
             -- id > 0 excludes the admin's own More for you shadow rows
             -- (round 107 — see migrate_v36.php) so the admin never sees a
             -- fake chat thread with themselves here.
             WHERE u.active = 1 AND u.id > 0
             ORDER BY unread_count > 0 DESC, unread_count DESC, last_at IS NULL, last_at DESC, u.name ASC"
        )->fetchAll();
        foreach ($rows as &$r) { $r['unread_count'] = (int)$r['unread_count']; }
        unset($r);
        respond(['threads' => $rows]);
        break;
    }

    case 'admin_chat_history': {
        $userId = (int)($input['user_id'] ?? 0);
        if (!$userId) fail('Missing user_id.');
        $rows = $pdo->prepare(
            'SELECT id, sender, message, created_at FROM chat_messages WHERE user_id = ? ORDER BY created_at ASC'
        );
        $rows->execute([$userId]);
        $messages = $rows->fetchAll();
        // Opening this passenger's thread is what marks their messages as
        // read from the admin's side — clears their row's unread badge in
        // admin_chat_list without needing a separate "mark read" click.
        $pdo->prepare("UPDATE chat_messages SET read_at = NOW() WHERE user_id = ? AND sender = 'passenger' AND read_at IS NULL")->execute([$userId]);
        respond(['messages' => $messages]);
        break;
    }

    case 'admin_chat_send': {
        $userId = (int)($input['user_id'] ?? 0);
        $message = trim((string)($input['message'] ?? ''));
        if (!$userId) fail('Missing user_id.');
        if ($message === '') fail('Message cannot be empty.');
        if (strlen($message) > 1000) $message = substr($message, 0, 1000);
        $exists = $pdo->prepare('SELECT 1 FROM users WHERE id = ?');
        $exists->execute([$userId]);
        if (!$exists->fetch()) fail('Unknown passenger.', 404);

        $pdo->prepare("INSERT INTO chat_messages (user_id, sender, message) VALUES (?, 'admin', ?)")->execute([$userId, $message]);

        $preview = strlen($message) > 120 ? substr($message, 0, 117) . '...' : $message;
        sendPushToUser($pdo, $userId, '💬 Message from your Travel Partner', $preview);

        respond(['ok' => true]);
        break;
    }

    case 'admin_push_subscribe': {
        $endpoint = trim($input['endpoint'] ?? '');
        $p256dh = trim($input['p256dh'] ?? '');
        $auth = trim($input['auth'] ?? '');
        if ($endpoint === '' || $p256dh === '' || $auth === '') fail('Missing subscription fields.');
        $existing = $pdo->prepare('SELECT id FROM admin_push_subscriptions WHERE endpoint = ?');
        $existing->execute([$endpoint]);
        $row = $existing->fetch();
        if ($row) {
            $pdo->prepare('UPDATE admin_push_subscriptions SET p256dh = ?, auth = ? WHERE id = ?')->execute([$p256dh, $auth, $row['id']]);
        } else {
            $pdo->prepare('INSERT INTO admin_push_subscriptions (endpoint, p256dh, auth) VALUES (?, ?, ?)')->execute([$endpoint, $p256dh, $auth]);
        }
        respond(['ok' => true]);
        break;
    }

    case 'admin_push_unsubscribe': {
        $endpoint = trim($input['endpoint'] ?? '');
        if ($endpoint === '') fail('Missing endpoint.');
        $pdo->prepare('DELETE FROM admin_push_subscriptions WHERE endpoint = ?')->execute([$endpoint]);
        respond(['ok' => true]);
        break;
    }

    case 'notify_trip_started': {
        $dayId = (int)($input['day_id'] ?? 0);
        $leg = $input['leg'] ?? '';
        if (!$dayId || !in_array($leg, ['kc', 'ck'], true)) fail('Missing day_id or leg.');
        $dayStmt = $pdo->prepare('SELECT date, roster_finalized FROM days WHERE id = ?');
        $dayStmt->execute([$dayId]);
        $day = $dayStmt->fetch();
        if (!$day) fail('Day not found.', 404);
        if (!$day['roster_finalized']) fail('This day is not finalized yet.', 409);
        $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        $ps = $pdo->prepare('SELECT DISTINCT user_id FROM passengers WHERE day_id = ? AND leg = ? AND user_id IS NOT NULL');
        $ps->execute([$dayId, $leg]);
        $notified = 0;
        foreach ($ps->fetchAll() as $p) {
            sendPushToUser($pdo, (int)$p['user_id'], '🚗 Trip started', "Your $legLabel ride today ({$day['date']}) has started.");
            $notified++;
        }
        respond(['ok' => true, 'notified' => $notified, 'pushEnabled' => pushIsEnabled()]);
        break;
    }

    // ---------- cancel a whole trip (round 95) ----------
    // "❌ Cancel trip" on the Board, one leg at a time — for when a trip
    // has to be called off after passengers are already confirmed on it
    // (bad weather, the admin's own emergency, and so on), not the
    // ordinary per-passenger removal the Board already supported. Two
    // things happen together: every passenger currently on that leg gets
    // removed (same effect, and the same history-preserving
    // cancelPassengerRecord() call, as the admin removing each one by
    // hand — see removePassenger/delete_day above), and the leg itself is
    // flagged kc_cancelled/ck_cancelled so it stays visibly "Cancelled"
    // afterward and drops out of "Request a seat" (see my_request_create's
    // own check above), not just for whoever saw the notice in the moment.
    case 'cancel_trip': {
        $dayId = (int)($input['day_id'] ?? 0);
        $leg = $input['leg'] ?? '';
        if (!$dayId || !in_array($leg, ['kc', 'ck'], true)) fail('Missing day_id or leg.');
        $reason = trim((string)($input['reason'] ?? ''));
        if (strlen($reason) > 200) $reason = substr($reason, 0, 200);
        // The admin's own per-cancellation choice (see the "who gets
        // notified" question this feature started from): true reaches
        // every registered passenger via one broadcast push, same as
        // "Announce booking open"; false (the default — most cancellations
        // are one ordinary trip, not a whole-roster event) reaches only
        // the passengers actually affected, same precise targeting
        // "Start trip"'s own push already uses.
        $notifyAll = !empty($input['notify_all']);

        $dayStmt = $pdo->prepare('SELECT date FROM days WHERE id = ?');
        $dayStmt->execute([$dayId]);
        $day = $dayStmt->fetch();
        if (!$day) fail('Day not found.', 404);

        $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
        $appName = getAppName($pdo);

        // Read the affected passengers BEFORE clearing them, so the
        // response can still hand the frontend real names/numbers to build
        // personalized WhatsApp links from afterward, exactly like
        // openStartTrip()'s own passenger list in admin.html.
        $ps = $pdo->prepare(
            'SELECT p.id, p.name, p.user_id, p.request_id, u.whatsapp_number
             FROM passengers p LEFT JOIN users u ON u.id = p.user_id
             WHERE p.day_id = ? AND p.leg = ? ORDER BY p.sort_order ASC, p.id ASC'
        );
        $ps->execute([$dayId, $leg]);
        $affected = $ps->fetchAll();

        foreach ($affected as $p) {
            // $sendPush = !$notifyAll — when broadcasting to everyone
            // below, an affected passenger would otherwise get pinged
            // twice (once here, once in the broadcast); when notifying
            // just this trip's own passengers, this individual push *is*
            // the notification, so it stays on.
            cancelPassengerRecord($pdo, [
                'user_id' => $p['user_id'],
                'leg' => $leg,
                'date' => $day['date'],
                'request_id' => $p['request_id'],
            ], $reason, !$notifyAll);
        }
        $pdo->prepare('DELETE FROM passengers WHERE day_id = ? AND leg = ?')->execute([$dayId, $leg]);

        $col = $leg === 'kc' ? 'kc_cancelled' : 'ck_cancelled';
        $reasonCol = $leg === 'kc' ? 'kc_cancel_reason' : 'ck_cancel_reason';
        $pdo->prepare("UPDATE days SET $col = 1, $reasonCol = ? WHERE id = ?")
            ->execute([$reason !== '' ? $reason : null, $dayId]);

        $sentBroadcast = 0;
        if ($notifyAll) {
            $body = "$legLabel on {$day['date']} has been cancelled.";
            if ($reason !== '') $body .= " Reason: $reason";
            $sentBroadcast = sendPushToAllUsers($pdo, "❌ $appName — trip cancelled", $body);
        }

        logAdminAction($pdo, 'Cancel trip', "$legLabel, {$day['date']}" . ($reason !== '' ? " — $reason" : '') . ' (' . count($affected) . ' passenger(s) removed)');

        respond([
            'ok' => true,
            'date' => $day['date'],
            'affected' => array_map(fn($p) => ['name' => $p['name'], 'whatsapp_number' => $p['whatsapp_number']], $affected),
            'pushEnabled' => pushIsEnabled(),
            'notifyAll' => $notifyAll,
            'notifiedIndividually' => $notifyAll ? 0 : count(array_filter($affected, fn($p) => !empty($p['user_id']))),
            'notifiedBroadcast' => $sentBroadcast,
        ]);
        break;
    }

    // Reverses the "Cancelled" label a leg picked up from cancel_trip
    // above — e.g. the admin cancelled the wrong leg by mistake, or
    // circumstances changed and the trip is back on. Deliberately does
    // NOT restore any of the seats cancel_trip cleared (those passengers'
    // requests are already marked 'cancelled' in the permanent history,
    // same as any other removal) — the admin re-adds anyone still riding
    // the normal way (Board or Users & rates), same as undoing an ordinary
    // passenger removal already works today.
    case 'set_trip_cancelled': {
        $dayId = (int)($input['id'] ?? 0);
        $leg = $input['leg'] ?? '';
        if (!$dayId || !in_array($leg, ['kc', 'ck'], true)) fail('Missing id or leg.');
        $col = $leg === 'kc' ? 'kc_cancelled' : 'ck_cancelled';
        $reasonCol = $leg === 'kc' ? 'kc_cancel_reason' : 'ck_cancel_reason';
        $pdo->prepare("UPDATE days SET $col = 0, $reasonCol = NULL WHERE id = ?")->execute([$dayId]);
        respond(['ok' => true]);
        break;
    }

    // ---------- expenses (fuel, maintenance, tolls, ...) ----------
    // Admin-only (not listed in $PUBLIC_ACTIONS or $USER_ACTIONS above, so
    // these all fall through to requireAdmin()). Free-text description
    // rather than a fixed category list, so a new kind of expense never
    // needs a code change — see schema.sql's comment on the table itself.

    case 'expense_add': {
        $date = trim($input['date'] ?? '');
        $description = trim($input['description'] ?? '');
        $amount = $input['amount'] ?? null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('A valid date is required.');
        if ($description === '') fail('A description is required.');
        if ($amount === null || $amount === '' || !is_numeric($amount) || (float)$amount <= 0) fail('Amount must be a positive number.');
        $stmt = $pdo->prepare('INSERT INTO expenses (date, description, amount) VALUES (?, ?, ?)');
        $stmt->execute([$date, $description, round((float)$amount, 2)]);
        respond(['id' => (int)$pdo->lastInsertId()]);
        break;
    }

    case 'expense_update': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $date = trim($input['date'] ?? '');
        $description = trim($input['description'] ?? '');
        $amount = $input['amount'] ?? null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) fail('A valid date is required.');
        if ($description === '') fail('A description is required.');
        if ($amount === null || $amount === '' || !is_numeric($amount) || (float)$amount <= 0) fail('Amount must be a positive number.');
        $stmt = $pdo->prepare('UPDATE expenses SET date = ?, description = ?, amount = ? WHERE id = ?');
        $stmt->execute([$date, $description, round((float)$amount, 2), $id]);
        respond(['ok' => true]);
        break;
    }

    case 'expense_delete': {
        $id = (int)($input['id'] ?? 0);
        if (!$id) fail('Missing id.');
        $pdo->prepare('DELETE FROM expenses WHERE id = ?')->execute([$id]);
        respond(['ok' => true]);
        break;
    }

    case 'expense_list': {
        // Always the full list, unfiltered — the Expenses tab and the
        // Collection & payment report's date-range filter both do their
        // own filtering client-side over this, same pattern as every other
        // "load everything, filter in the browser" list in this app.
        $rows = $pdo->query('SELECT id, date, description, amount FROM expenses ORDER BY date DESC, id DESC')->fetchAll();
        foreach ($rows as &$r) { $r['amount'] = (float)$r['amount']; }
        respond(['expenses' => $rows]);
        break;
    }

    // ---------- announce booking open (push half only) ----------
    // The WhatsApp half of "Announce booking open" is entirely client-side
    // (admin.html builds the message from the already-loaded schedule and
    // opens a wa.me link per passenger, same as every other WhatsApp
    // feature) — no server action needed for that part. This action is
    // just the push-notification half: one broadcast to every device
    // anyone has ever subscribed on, not the per-user sendPushToUser()
    // used everywhere else in this file for a single passenger's own
    // booking events. Admin-only (not listed in $PUBLIC_ACTIONS or
    // $USER_ACTIONS above, so it falls through to requireAdmin()).
    case 'notify_booking_open': {
        $sent = sendPushToAllUsers(
            $pdo,
            '🚗 ' . getAppName($pdo) . ' — next week is open!',
            "Next week's trip calendar is published. Open the app to request your seat."
        );
        respond(['ok' => true, 'pushEnabled' => pushIsEnabled(), 'sent' => $sent]);
        break;
    }

    // One admin-editable announcement (round 103), shown on the public
    // board, every passenger's dashboard, and the admin's own — see
    // getAnnouncement() above for why this lives on admin_profile rather
    // than its own table. An empty $text clears it (same "empty means
    // gone" convention as clearing app_name back to its default) rather
    // than needing a separate delete action. Posting/editing pushes
    // immediately to every passenger with notifications on — WhatsApp
    // sharing is a deliberately separate, optional step the admin triggers
    // from the banner afterward, never automatic (this app has no way to
    // post into an arbitrary WhatsApp group on its own, only to hand the
    // admin a pre-filled link they choose where to send).
    case 'set_announcement': {
        $text = trim((string)($input['text'] ?? ''));
        if (mb_strlen($text) > 2000) fail('Keep it under 2000 characters.');
        try {
            if ($text === '') {
                $pdo->prepare('UPDATE admin_profile SET announcement_text = NULL, announcement_updated_at = NULL WHERE id = 1')->execute();
                logAdminAction($pdo, 'Cleared announcement');
            } else {
                $pdo->prepare('UPDATE admin_profile SET announcement_text = ?, announcement_updated_at = NOW() WHERE id = 1')->execute([$text]);
                logAdminAction($pdo, 'Posted announcement', mb_substr($text, 0, 80));
            }
        } catch (PDOException $e) {
            fail('Run migrate_v35.php first — this install\'s database doesn\'t have the announcement columns yet.');
        }
        $sent = 0;
        if ($text !== '') {
            $sent = sendPushToAllUsers($pdo, '📣 ' . getAppName($pdo), mb_substr($text, 0, 150));
        }
        respond(['ok' => true, 'announcement' => getAnnouncement($pdo), 'pushEnabled' => pushIsEnabled(), 'sent' => $sent]);
        break;
    }

    // ---------- trip logs (live journey timer + GPS distance) ----------
    // Backs the Board's 🚀 Start trip / 🏁 End trip buttons: pressing Start
    // trip opens a trip_logs row (status 'active') and the browser starts
    // timing the drive and summing GPS-derived distance; pressing End trip
    // closes it out. Only one row is ever 'active' system-wide at a time —
    // there's only one admin actually driving — enforced here, not by the
    // schema. Admin-only (not listed in $PUBLIC_ACTIONS or $USER_ACTIONS
    // above, so these all fall through to requireAdmin()).

    case 'trip_active': {
        // Lets admin.html figure out, on every page load/reconnect, whether
        // a trip is already being tracked (maybe this page was simply
        // reloaded mid-drive) so it can resume showing the live banner
        // instead of losing track of it. At most one row, since at most one
        // is ever active. elapsed_seconds is computed here (not left for
        // the browser to derive from started_at) so the live ticker can't
        // be thrown off by the server and the admin's phone being in
        // different timezones — the browser just anchors its own clock to
        // "now minus elapsed_seconds" instead of parsing started_at itself.
        $row = $pdo->query(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.started_at,
                    TIMESTAMPDIFF(SECOND, tl.started_at, NOW()) AS elapsed_seconds
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id
             WHERE tl.status = 'active' LIMIT 1"
        )->fetch();
        if ($row) $row['passengers'] = tripPassengerList($pdo, (int)$row['day_id'], $row['leg']);
        respond(['trip' => $row ?: null]);
        break;
    }

    case 'trip_start': {
        $dayId = (int)($input['day_id'] ?? 0);
        $leg = $input['leg'] ?? '';
        if (!$dayId || !in_array($leg, ['kc', 'ck'], true)) fail('Missing day_id or leg.');
        $dayStmt = $pdo->prepare('SELECT id, date FROM days WHERE id = ?');
        $dayStmt->execute([$dayId]);
        $day = $dayStmt->fetch();
        if (!$day) fail('Day not found.', 404);

        $existing = $pdo->query(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.started_at,
                    TIMESTAMPDIFF(SECOND, tl.started_at, NOW()) AS elapsed_seconds
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id
             WHERE tl.status = 'active' LIMIT 1"
        )->fetch();
        if ($existing) {
            if ((int)$existing['day_id'] === $dayId && $existing['leg'] === $leg) {
                // Same trip already active (double-tap, a page reload racing
                // this call, etc.) — hand back the same row instead of
                // erroring or starting a second timer for it.
                $existing['passengers'] = tripPassengerList($pdo, (int)$existing['day_id'], $existing['leg']);
                respond(['trip' => $existing]);
            }
            $legLabel = $existing['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
            fail("A trip is already being tracked ($legLabel, {$existing['date']}). End that one before starting another.", 409);
        }

        $stmt = $pdo->prepare("INSERT INTO trip_logs (day_id, leg, started_at, status) VALUES (?, ?, NOW(), 'active')");
        $stmt->execute([$dayId, $leg]);
        $id = (int)$pdo->lastInsertId();
        $passengers = tripPassengerList($pdo, $dayId, $leg);
        respond(['trip' => ['id' => $id, 'day_id' => $dayId, 'date' => $day['date'], 'leg' => $leg, 'started_at' => date('Y-m-d H:i:s'), 'elapsed_seconds' => 0, 'passengers' => $passengers]]);
        break;
    }

    case 'trip_update_progress': {
        // A periodic "here's roughly how far we've gone" push from the
        // admin's own browser while a trip is being tracked — this is what
        // lets a passenger's `trip_progress` poll (above) show a
        // close-to-live distance without the passenger's own device doing
        // any GPS work itself. Deliberately lightweight compared to
        // trip_end: only touches distance_km on the still-active row,
        // never changes status, and a slightly-stale number here gets
        // superseded by the real one the moment the admin presses End trip.
        $tripId = (int)($input['id'] ?? 0);
        if (!$tripId) fail('Missing id.');
        $km = $input['distance_km'] ?? null;
        if ($km === null || $km === '' || !is_numeric($km) || (float)$km < 0) fail('Distance must be a non-negative number.');
        // Current position, alongside distance — this is what lets every
        // passenger's own live card (and the admin's own passenger-ETA
        // list) compute a straight-line distance/ETA to a drop point
        // without any device but the admin's doing GPS work. Optional: an
        // older client or a momentary GPS gap just leaves it unset for this
        // push, which reads as "ETA unavailable this update" downstream,
        // not an error.
        $lat = isset($input['lat']) && is_numeric($input['lat']) ? round((float)$input['lat'], 7) : null;
        $lng = isset($input['lng']) && is_numeric($input['lng']) ? round((float)$input['lng'], 7) : null;
        $pdo->prepare("UPDATE trip_logs SET distance_km = ?, distance_source = 'gps', current_lat = ?, current_lng = ? WHERE id = ? AND status = 'active'")
            ->execute([round((float)$km, 2), $lat, $lng, $tripId]);
        respond(['ok' => true]);
        break;
    }

    case 'trip_end': {
        $tripId = (int)($input['id'] ?? 0);
        if (!$tripId) fail('Missing id.');
        $stmt = $pdo->prepare("SELECT id FROM trip_logs WHERE id = ? AND status = 'active'");
        $stmt->execute([$tripId]);
        if (!$stmt->fetch()) fail('No active trip with that id — it may have already been ended.', 404);

        $distanceKm = null;
        $source = null;
        if (array_key_exists('distance_km', $input) && $input['distance_km'] !== null && $input['distance_km'] !== '') {
            if (!is_numeric($input['distance_km']) || (float)$input['distance_km'] < 0) fail('Distance must be a non-negative number.');
            $distanceKm = round((float)$input['distance_km'], 2);
            $source = ($input['distance_source'] ?? '') === 'manual' ? 'manual' : 'gps';
        }

        $upd = $pdo->prepare(
            "UPDATE trip_logs
             SET ended_at = NOW(),
                 duration_seconds = TIMESTAMPDIFF(SECOND, started_at, NOW()),
                 distance_km = ?, distance_source = ?, status = 'completed'
             WHERE id = ?"
        );
        $upd->execute([$distanceKm, $source, $tripId]);

        $row = $pdo->prepare(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.started_at, tl.ended_at, tl.duration_seconds, tl.distance_km, tl.distance_source, tl.status
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id WHERE tl.id = ?"
        );
        $row->execute([$tripId]);
        $result = $row->fetch();
        $result['distance_km'] = $result['distance_km'] !== null ? (float)$result['distance_km'] : null;
        respond(['trip' => $result]);
        break;
    }

    case 'trip_set_distance': {
        // Corrects/fills in a trip's distance after the fact — used right
        // after End trip if the GPS number looks off, or if there wasn't
        // one at all. Works on a trip regardless of status (unlike
        // trip_end, which only acts on the still-'active' row), since this
        // is purely a bookkeeping fix, not "ending" anything.
        $tripId = (int)($input['id'] ?? 0);
        if (!$tripId) fail('Missing id.');
        $km = $input['distance_km'] ?? null;
        if ($km === null || $km === '' || !is_numeric($km) || (float)$km < 0) fail('Distance must be a non-negative number.');
        $stmt = $pdo->prepare("UPDATE trip_logs SET distance_km = ?, distance_source = 'manual' WHERE id = ?");
        $stmt->execute([round((float)$km, 2), $tripId]);
        $row = $pdo->prepare(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.started_at, tl.ended_at, tl.duration_seconds, tl.distance_km, tl.distance_source, tl.status
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id WHERE tl.id = ?"
        );
        $row->execute([$tripId]);
        $result = $row->fetch();
        if (!$result) fail('Trip not found.', 404);
        $result['distance_km'] = $result['distance_km'] !== null ? (float)$result['distance_km'] : null;
        respond(['trip' => $result]);
        break;
    }

    case 'trip_discard': {
        // "Oops, tapped Start trip by mistake" — closes the active row out
        // without recording it as a real drive, but keeps the row (rather
        // than deleting it) so it doesn't just vanish with no trace. Kept
        // out of the Trips tab's default view by its 'discarded' status,
        // same idea as 'declined' vs 'cancelled' on requests.
        $tripId = (int)($input['id'] ?? 0);
        if (!$tripId) fail('Missing id.');
        $pdo->prepare("UPDATE trip_logs SET status = 'discarded', ended_at = NOW() WHERE id = ? AND status = 'active'")->execute([$tripId]);
        respond(['ok' => true]);
        break;
    }

    case 'trip_log_list': {
        $rows = $pdo->query(
            "SELECT tl.id, tl.day_id, d.date, tl.leg, tl.started_at, tl.ended_at, tl.duration_seconds, tl.distance_km, tl.distance_source, tl.status
             FROM trip_logs tl JOIN days d ON d.id = tl.day_id
             ORDER BY tl.started_at DESC"
        )->fetchAll();
        foreach ($rows as &$r) { $r['distance_km'] = $r['distance_km'] !== null ? (float)$r['distance_km'] : null; }
        respond(['trips' => $rows]);
        break;
    }

    // ---------------- admin: activity log & analytics ----------------

    case 'admin_activity_log': {
        $rows = $pdo->query(
            'SELECT id, admin_name, action, details, created_at FROM admin_action_log ORDER BY created_at DESC LIMIT 200'
        )->fetchAll();
        respond(['log' => $rows]);
        break;
    }

    // Weekly attendance/revenue trend for the last ~12 weeks, for the
    // Reports tab's chart — built from the same passengers/days data the
    // Collection report already reads, just bucketed by week instead of
    // by day and covering the full recent history instead of one selected
    // range. Bucketing is done in PHP (group by Monday-of-week) rather
    // than with a MySQL date-truncation function, to sidestep any
    // version-specific YEARWEEK() mode differences.
    case 'admin_analytics': {
        $rows = $pdo->query(
            "SELECT d.date, p.rate
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE d.date >= DATE_SUB(CURDATE(), INTERVAL 84 DAY)
             ORDER BY d.date ASC"
        )->fetchAll();
        $weeks = [];
        foreach ($rows as $r) {
            $weekStart = new DateTime($r['date']);
            $weekStart->modify('monday this week');
            $key = $weekStart->format('Y-m-d');
            if (!isset($weeks[$key])) $weeks[$key] = ['week_start' => $key, 'rides' => 0, 'revenue' => 0.0];
            $weeks[$key]['rides']++;
            if ($r['rate'] !== null) $weeks[$key]['revenue'] += (float)$r['rate'];
        }
        ksort($weeks);
        foreach ($weeks as &$w) { $w['revenue'] = round($w['revenue'], 2); }
        unset($w);
        respond(['weeks' => array_values($weeks)]);
        break;
    }

    // ---------------- scheduled reminders (secret-gated, not session-gated) ----------------
    // Both of these are meant to be called by an external scheduler, not a
    // browser — see cron_config.php for the setup this needs. Neither one
    // ever throws just because it wasn't configured; it replies with a
    // clear "not configured" error instead, so a scheduler hitting these
    // before setup is done just gets a harmless 401, not a 500.

    case 'send_departure_reminders': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'kc7pR2mNx9qWvL4tZ8bJ6yFhD3sK5cA' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $today = date('Y-m-d');
        $now = new DateTime();
        // A roughly 15-minute-wide window centered ~25 minutes out, so a
        // scheduler firing every 5-10 minutes reliably catches each
        // booking exactly once even if its own timing drifts a little.
        $windowStart = (clone $now)->modify('+18 minutes');
        $windowEnd = (clone $now)->modify('+32 minutes');
        $rows = $pdo->prepare(
            "SELECT p.id, p.user_id, p.leg, d.kc_time, d.ck_time
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE d.date = ? AND d.roster_finalized = 1 AND p.reminder_sent IS NULL AND p.user_id IS NOT NULL"
        );
        $rows->execute([$today]);
        $sent = 0;
        foreach ($rows->fetchAll() as $p) {
            $timeStr = $p['leg'] === 'kc' ? $p['kc_time'] : $p['ck_time'];
            // Only the admin's own picker-format times ("8:30 AM") can be
            // compared against a clock — a day whose time was hand-typed
            // into some other free-text shape simply can't be scheduled
            // against, so it's skipped rather than guessed at.
            //
            // Round 132 — real, previously-unnoticed bug found while
            // building the new auto-finalize feature below, which parses
            // the exact same "8:30 AM" shape: 'n' is PHP's MONTH-without-
            // leading-zero placeholder, not an hour, so 'n:i A' could never
            // actually match a time string at all ("Meridian can only come
            // after an hour has been found") — createFromFormat returned
            // false every single time, `continue`d past every passenger,
            // and this whole scheduled action has likely never sent a
            // single "Ride leaving soon" push since it shipped. The hour
            // placeholder for a 12-hour clock is 'g' (no leading zero,
            // matching the picker's own "8:30 AM" rather than "08:30 AM").
            $t = DateTime::createFromFormat('g:i A', trim((string)$timeStr));
            if (!$t) continue;
            $t->setDate((int)$now->format('Y'), (int)$now->format('m'), (int)$now->format('d'));
            if ($t >= $windowStart && $t <= $windowEnd) {
                $legLabel = $p['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
                sendPushToUser($pdo, (int)$p['user_id'], '⏰ Ride leaving soon', "Your $legLabel ride today departs around $timeStr.");
                $pdo->prepare('UPDATE passengers SET reminder_sent = NOW() WHERE id = ?')->execute([$p['id']]);
                $sent++;
            }
        }
        respond(['ok' => true, 'sent' => $sent]);
        break;
    }

    case 'send_payment_reminders': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'kc7pR2mNx9qWvL4tZ8bJ6yFhD3sK5cA' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        // Same "who owes what" total the Collection tab's due filter and
        // the passenger dashboard's own total-due figure both use — summed
        // per person here since the message is one nudge per person, not
        // one per trip. Anyone reminded in the last 6 days is skipped, so
        // a scheduler run more than once a day doesn't spam.
        $rows = $pdo->query(
            "SELECT p.user_id, SUM(p.rate) AS due
             FROM passengers p
             WHERE p.paid = 0 AND p.rate IS NOT NULL AND p.rate > 0 AND p.user_id IS NOT NULL
             GROUP BY p.user_id"
        )->fetchAll();
        $sent = 0;
        $lastStmt = $pdo->prepare('SELECT last_payment_reminder_at FROM users WHERE id = ?');
        foreach ($rows as $r) {
            $uid = (int)$r['user_id'];
            $due = (float)$r['due'];
            if ($due <= 0) continue;
            $lastStmt->execute([$uid]);
            $last = $lastStmt->fetchColumn();
            if ($last) {
                $next = (new DateTime($last))->modify('+6 days');
                if ($next > $now = new DateTime()) continue;
            }
            sendPushToUser($pdo, $uid, '💳 Payment reminder', 'You have ₹' . number_format($due, 2) . ' due for your carpool rides — check your dashboard to settle up.');
            $pdo->prepare('UPDATE users SET last_payment_reminder_at = NOW() WHERE id = ?')->execute([$uid]);
            $sent++;
        }
        respond(['ok' => true, 'sent' => $sent]);
        break;
    }

    // Round 132 — "24 hours before the trip 'all published but Not
    // finalized trip' will be automatically Finalized if not manually
    // finalized till that time." Same secret-gated, external-scheduler
    // shape as the two reminder actions above — this app has no job runner
    // of its own, so something outside it has to visit this on a schedule.
    // Finalizing only ever reveals confirmed seat counts on the public
    // board (see the admin.html/api.php comments on `published` vs
    // `roster_finalized` from rounds 127-129) — it never changes whether
    // anyone can still book, so auto-finalizing a forgotten day is a safe
    // thing to do on its own with no admin action needed, unlike publish
    // (which stays 100% manual, since that's the actual "booking open"
    // moment and always fires its own WhatsApp/push announcement).
    case 'auto_finalize_days': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'kc7pR2mNx9qWvL4tZ8bJ6yFhD3sK5cA' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $now = new DateTime();
        $rows = $pdo->query(
            "SELECT id, date, kc_time, ck_time FROM days WHERE published = 1 AND roster_finalized = 0"
        )->fetchAll();
        $finalized = [];
        foreach ($rows as $d) {
            // "The trip" means whichever leg leaves first that day — always
            // kc_time, the morning Kalyani→Candor leg, when it's set, so
            // both legs' seat counts are visible a full day before anyone
            // actually needs to show up; falls back to ck_time if somehow
            // only that leg has a time. Same picker-format parsing
            // send_departure_reminders uses just above (and the same 'g'
            // — not 'n' — hour placeholder that fix just corrected); a day
            // whose time can't be parsed at all falls back to the very
            // start of its calendar date, so it finalizes a little early
            // rather than never finalizing at all.
            $timeStr = trim((string)($d['kc_time'] ?: $d['ck_time']));
            $tripStart = $timeStr !== '' ? DateTime::createFromFormat('Y-m-d g:i A', $d['date'] . ' ' . $timeStr) : false;
            if (!$tripStart) $tripStart = new DateTime($d['date'] . ' 00:00:00');
            $deadline = (clone $tripStart)->modify('-24 hours');
            if ($now >= $deadline) {
                $pdo->prepare('UPDATE days SET roster_finalized = 1 WHERE id = ?')->execute([$d['id']]);
                logAdminAction($pdo, 'Auto-finalize', "{$d['date']} — 24h before the trip, wasn't manually finalized");
                $finalized[] = $d['date'];
            }
        }
        respond(['ok' => true, 'finalized' => $finalized]);
        break;
    }

    // Re-fetches both entertainment scopes (movies, webseries) and
    // overwrites movies_cache — meant to be called by an external
    // scheduler once a day (see cron_config.php), same secret-gated shape
    // as the two reminder actions above. Needs its own separate TMDB API
    // key (see movies_config.php.example) — a fresh install, or one where
    // that key hasn't been set yet, gets a clear "not configured" reply
    // rather than silently caching two empty scopes.
    case 'refresh_movies': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'kc7pR2mNx9qWvL4tZ8bJ6yFhD3sK5cA' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $moviesConfigPath = __DIR__ . '/movies_config.php';
        if (!file_exists($moviesConfigPath)) {
            fail('Not configured — copy movies_config.php.example to movies_config.php and set your own free TMDB API key first.', 400);
        }
        require $moviesConfigPath;
        if (empty($TMDB_API_KEY) || $TMDB_API_KEY === 'd5f8803ff01e4222336290ffec1f4448') {
            fail('Not configured — set your own TMDB API key in movies_config.php first (see that file for how to get one free).', 400);
        }
        // A quick, cheap sanity call before doing any real work — TMDB's
        // /configuration endpoint needs no params beyond the key itself.
        // If even this fails, the key is wrong (or TMDB/this server's
        // outbound HTTPS is briefly down) — better to say so plainly than
        // to silently cache two empty-array scopes and let a passenger's
        // "no picks yet" look like a quiet week instead of a broken setup.
        if (tmdbGet('/configuration', [], $TMDB_API_KEY) === null) {
            fail('Could not reach TMDB, or the API key in movies_config.php is invalid — double check it against your themoviedb.org account.', 400);
        }
        $upsert = $pdo->prepare(
            'INSERT INTO movies_cache (scope, items_json, fetched_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE items_json = VALUES(items_json), fetched_at = VALUES(fetched_at)'
        );
        $updated = [];
        $failed = [];
        foreach (['movies' => 'movie', 'webseries' => 'tv'] as $scope => $mediaType) {
            try {
                $items = fetchTmdbCategory($mediaType, $TMDB_API_KEY);
            } catch (\Throwable $e) {
                $failed[] = $scope;
                continue;
            }
            $upsert->execute([$scope, json_encode($items)]);
            $updated[] = $scope;
        }
        respond(['ok' => true, 'updated' => $updated, 'failed' => $failed]);
        break;
    }

    // Admin-only (not in $PUBLIC_ACTIONS/$USER_ACTIONS, so requireAdmin()
    // gates it automatically) — the read side of the new "App Analytics"
    // tab (round 110, admin's own request: "track all user activity...
    // who has installed and total count, who is in app for how long time,
    // what are the applications mostly searched"). All-time, no date
    // range — installs and time-in-app are naturally cumulative, and
    // section popularity is more useful as an overall ranking than sliced
    // by week. Every query excludes id/user_id <= 0 (the admin's own
    // "More for you" shadow rows, round 107) so the admin's own testing
    // never shows up as passenger activity — same convention as
    // admin_engagement_summary just below, roster, and the others.
    case 'admin_app_analytics': {
        $totalInstalls = 0;
        $installs = [];
        try {
            // user_id IS NULL (anonymous, installed before login) or > 0
            // (a real passenger) both count — this can never actually see
            // a negative user_id in practice since log_install already
            // converts the admin's own shadow identity to NULL before
            // inserting, but the exclusion is made explicit here anyway,
            // same convention as every other passenger-facing query in
            // this file.
            $totalInstalls = (int)$pdo->query('SELECT COUNT(*) FROM app_installs WHERE user_id IS NULL OR user_id > 0')->fetchColumn();
            $installs = $pdo->query(
                "SELECT ai.installed_at, ai.platform, ai.source, u.name
                 FROM app_installs ai
                 LEFT JOIN users u ON u.id = ai.user_id AND u.id > 0
                 WHERE ai.user_id IS NULL OR ai.user_id > 0
                 ORDER BY ai.installed_at DESC
                 LIMIT 200"
            )->fetchAll();
        } catch (\PDOException $e) {
            // app_installs doesn't exist yet (migrate_v37.php not run) —
            // same "nothing to show" treatment used elsewhere in this file.
        }

        $timeInApp = [];
        try {
            $timeInApp = $pdo->query(
                "SELECT u.id AS user_id, u.name,
                        COUNT(s.id) AS session_count,
                        COALESCE(SUM(s.duration_seconds), 0) AS total_seconds,
                        MAX(s.last_heartbeat_at) AS last_active_at
                 FROM app_sessions s
                 JOIN users u ON u.id = s.user_id
                 WHERE u.id > 0
                 GROUP BY u.id, u.name
                 ORDER BY total_seconds DESC"
            )->fetchAll();
        } catch (\PDOException $e) {
        }

        $sectionPopularity = [];
        try {
            $sectionPopularity = $pdo->query(
                "SELECT e.section, COUNT(*) AS views
                 FROM engagement_log e
                 JOIN users u ON u.id = e.user_id
                 WHERE u.id > 0
                 GROUP BY e.section
                 ORDER BY views DESC"
            )->fetchAll();
        } catch (\PDOException $e) {
        }

        respond([
            'total_installs' => $totalInstalls,
            'installs' => $installs,
            'time_in_app' => array_map(function ($r) {
                return [
                    'user_id' => (int)$r['user_id'], 'name' => $r['name'],
                    'session_count' => (int)$r['session_count'], 'total_seconds' => (int)$r['total_seconds'],
                    'last_active_at' => $r['last_active_at'],
                ];
            }, $timeInApp),
            'section_popularity' => array_map(function ($r) {
                return ['section' => $r['section'], 'views' => (int)$r['views']];
            }, $sectionPopularity),
        ]);
        break;
    }

    // Every passenger login on record (round 113), most recent first —
    // the admin's new "Login activity" tab. id > 0 excludes the admin's
    // own shadow rows the same way every other passenger-facing query in
    // this file does (though in practice a shadow row can never appear
    // here at all — nothing ever calls recordLoginHistory() for the admin
    // session itself, see login_history's own schema comment for why).
    // Wrapped in try/catch, same "migration not run yet" shrug as
    // admin_app_analytics above, since login_history is a brand-new table
    // this round too.
    case 'admin_login_history': {
        $rows = [];
        try {
            $rows = $pdo->query(
                "SELECT lh.id, lh.method, lh.ip_address, lh.user_agent, lh.created_at, u.name, u.whatsapp_number
                 FROM login_history lh
                 JOIN users u ON u.id = lh.user_id
                 WHERE u.id > 0
                 ORDER BY lh.created_at DESC
                 LIMIT 500"
            )->fetchAll();
        } catch (\PDOException $e) {
            // login_history doesn't exist yet (migrate_v38.php not run).
        }
        respond(['logins' => $rows]);
        break;
    }

    // Admin-only (not in $PUBLIC_ACTIONS/$USER_ACTIONS, so requireAdmin()
    // gates it automatically, same as every other admin-only action) —
    // per-passenger counts of how much of "More for you" actually gets
    // used, for whatever date range the admin's new Engagement tab is
    // showing. Reads engagement_log (Weather/Daily news/Games opens) and
    // trivia_attempts (attempts + total score) separately since they're
    // different shapes of "activity," then merges by passenger.
    case 'admin_engagement_summary': {
        $from = $input['from'] ?? '';
        $to = $input['to'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            fail('Invalid date range.');
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT u.id, u.name,
                        SUM(CASE WHEN e.section = 'weather' THEN 1 ELSE 0 END) AS weather_opens,
                        SUM(CASE WHEN e.section = 'news' THEN 1 ELSE 0 END) AS news_opens,
                        SUM(CASE WHEN e.section = 'games' THEN 1 ELSE 0 END) AS games_opens,
                        SUM(CASE WHEN e.section = 'entertainment' THEN 1 ELSE 0 END) AS entertainment_opens
                 FROM engagement_log e
                 JOIN users u ON u.id = e.user_id
                 -- u.id > 0 excludes the admin's own shadow rows (round
                 -- 107) — this tab is about real passenger engagement, and
                 -- the admin's own testing is never logged here anyway
                 -- (dashboard.html?admin_preview=1 skips log_engagement),
                 -- but this keeps that guarantee explicit at the query too.
                 WHERE DATE(e.created_at) BETWEEN ? AND ? AND u.id > 0
                 GROUP BY u.id, u.name"
            );
            $stmt->execute([$from, $to]);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            // engagement_log doesn't exist yet (migrate_v31.php not run) —
            // same "nothing to show" treatment as an empty range.
        }

        $triviaByUser = [];
        try {
            // user_id > 0 excludes the admin's own trivia attempts, played
            // from their own "More for you" preview (round 107) — those are
            // real rows in trivia_attempts (the admin genuinely plays, using
            // their shadow id — see currentMoreForYouUserId()), but they're
            // the admin's own testing, not passenger engagement, so this
            // leaderboard-style summary excludes them the same way
            // log_engagement's rows already are.
            $tStmt = $pdo->prepare(
                "SELECT user_id, COUNT(*) AS attempts, SUM(score) AS total_score
                 FROM trivia_attempts WHERE quiz_date BETWEEN ? AND ? AND user_id > 0 GROUP BY user_id"
            );
            $tStmt->execute([$from, $to]);
            foreach ($tStmt->fetchAll() as $r) $triviaByUser[(int)$r['user_id']] = $r;
        } catch (\PDOException $e) {
        }

        // A passenger who only ever played trivia (never logged a plain
        // "opened" against weather/news/games) still needs a row here —
        // engagement_log's own rows don't cover that on their own.
        $byUser = [];
        foreach ($rows as $r) {
            $byUser[(int)$r['id']] = [
                'user_id' => (int)$r['id'], 'name' => $r['name'],
                'weather_opens' => (int)$r['weather_opens'], 'news_opens' => (int)$r['news_opens'], 'games_opens' => (int)$r['games_opens'],
                'entertainment_opens' => (int)$r['entertainment_opens'],
            ];
        }
        foreach ($triviaByUser as $uid => $t) {
            if (!isset($byUser[$uid])) {
                $nameStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
                $nameStmt->execute([$uid]);
                $byUser[$uid] = ['user_id' => $uid, 'name' => $nameStmt->fetchColumn() ?: '—', 'weather_opens' => 0, 'news_opens' => 0, 'games_opens' => 0, 'entertainment_opens' => 0];
            }
        }
        foreach ($byUser as $uid => &$row) {
            $row['trivia_attempts'] = isset($triviaByUser[$uid]) ? (int)$triviaByUser[$uid]['attempts'] : 0;
            $row['trivia_total_score'] = isset($triviaByUser[$uid]) ? (int)$triviaByUser[$uid]['total_score'] : 0;
        }
        unset($row);

        $out = array_values($byUser);
        usort($out, function ($a, $b) {
            $ta = $a['weather_opens'] + $a['news_opens'] + $a['games_opens'] + $a['entertainment_opens'] + $a['trivia_attempts'];
            $tb = $b['weather_opens'] + $b['news_opens'] + $b['games_opens'] + $b['entertainment_opens'] + $b['trivia_attempts'];
            return $tb - $ta;
        });
        respond(['rows' => $out]);
        break;
    }

    // The raw match list behind the summary above — who challenged whom,
    // when, and how it turned out, for the admin's Engagement tab.
    case 'admin_games_matches': {
        $from = $input['from'] ?? '';
        $to = $input['to'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            fail('Invalid date range.');
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT m.id, m.status, m.result, m.created_at, m.updated_at,
                        u1.name AS player1_name, u2.name AS player2_name
                 FROM game_matches m
                 JOIN users u1 ON u1.id = m.player1_id
                 JOIN users u2 ON u2.id = m.player2_id
                 WHERE DATE(m.created_at) BETWEEN ? AND ?
                 ORDER BY m.updated_at DESC
                 LIMIT 200"
            );
            $stmt->execute([$from, $to]);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            // game_matches doesn't exist yet — same "nothing to show" as an
            // empty range.
        }
        respond(['matches' => $rows]);
        break;
    }

    // The group-rooms equivalent of admin_games_matches above — every
    // Trivia Room/Word Chain/Poll room in the date range, host, type,
    // status, and how many invitees actually joined, for the admin's
    // Engagement tab.
    case 'admin_group_rooms': {
        $from = $input['from'] ?? '';
        $to = $input['to'] ?? '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            fail('Invalid date range.');
        }
        $rows = [];
        try {
            $stmt = $pdo->prepare(
                "SELECT r.id, r.room_type, r.status, r.created_at, r.updated_at, h.name AS host_name,
                        (SELECT COUNT(*) FROM game_room_players p WHERE p.room_id = r.id) AS invited_count,
                        (SELECT COUNT(*) FROM game_room_players p WHERE p.room_id = r.id AND p.status = 'joined') AS joined_count
                 FROM game_rooms r
                 JOIN users h ON h.id = r.host_id
                 WHERE DATE(r.created_at) BETWEEN ? AND ?
                 ORDER BY r.updated_at DESC
                 LIMIT 200"
            );
            $stmt->execute([$from, $to]);
            $rows = $stmt->fetchAll();
        } catch (\PDOException $e) {
            // game_rooms doesn't exist yet (migrate_v32.php not run) — same
            // "nothing to show" treatment as an empty range.
        }
        respond(['rooms' => $rows]);
        break;
    }

    default:
        fail('Unknown action.', 404);
}

function getSchedule($pdo, $includeAdminExtras) {
    if ($includeAdminExtras) {
        // Admin sees every day regardless of publish/finalize state.
        $daysRows = $pdo->query('SELECT id, date, kc_time, ck_time, published, roster_finalized, kc_cancelled, ck_cancelled, kc_cancel_reason, ck_cancel_reason FROM days ORDER BY date ASC')->fetchAll();
    } else {
        // Public sees only published days — an unpublished day doesn't
        // exist as far as this response is concerned.
        $daysRows = $pdo->query("SELECT id, date, kc_time, ck_time, roster_finalized, kc_cancelled, ck_cancelled, kc_cancel_reason, ck_cancel_reason FROM days WHERE published = 1 ORDER BY date ASC")->fetchAll();
    }

    // Whether each day/leg's trip has actually been driven and ended — the
    // most recent trip_logs row per (day_id, leg), keyed by started_at, so
    // a leg that was started again after an earlier 'discarded' attempt (or
    // is currently 'active') doesn't get stuck looking "ended" from a stale
    // row. Only 'completed' counts as ended; 'discarded' means the trip
    // never really happened, so that leg should still look like any other
    // upcoming one. Exposed on every day regardless of admin/public, since
    // both the admin's own Board tab and the public board passengers see
    // (index.html) need to grey out a leg once it's done.
    $latestTripStatus = [];
    $tripStatusRows = $pdo->query(
        "SELECT tl.day_id, tl.leg, tl.status
         FROM trip_logs tl
         INNER JOIN (
             SELECT day_id, leg, MAX(started_at) AS max_started
             FROM trip_logs GROUP BY day_id, leg
         ) latest ON latest.day_id = tl.day_id AND latest.leg = tl.leg AND latest.max_started = tl.started_at"
    )->fetchAll();
    foreach ($tripStatusRows as $r) {
        $latestTripStatus[$r['day_id'] . ':' . $r['leg']] = $r['status'];
    }

    $days = [];
    $indexById = [];
    foreach ($daysRows as $row) {
        $day = [
            'id' => (int)$row['id'],
            'date' => $row['date'],
            'kc_time' => $row['kc_time'],
            'ck_time' => $row['ck_time'],
            'finalized' => (bool)$row['roster_finalized'],
            'kc_ended' => ($latestTripStatus[$row['id'] . ':kc'] ?? null) === 'completed',
            'ck_ended' => ($latestTripStatus[$row['id'] . ':ck'] ?? null) === 'completed',
            // Whole-trip cancellation (round 95, cancel_trip) — exposed to
            // both admin and public alike (same as kc_ended/ck_ended above)
            // since a cancelled trip isn't sensitive, it's the whole point
            // of the notice; the public board and every passenger's own
            // "Request a seat" list both need this to keep a cancelled leg
            // from looking bookable.
            'kc_cancelled' => (bool)$row['kc_cancelled'],
            'ck_cancelled' => (bool)$row['ck_cancelled'],
            'kc_cancel_reason' => $row['kc_cancel_reason'],
            'ck_cancel_reason' => $row['ck_cancel_reason'],
        ];
        if ($includeAdminExtras) {
            $day['published'] = (bool)$row['published'];
            $day['kc'] = [];
            $day['ck'] = [];
        } else {
            // Counts only — never names, never ids, never rates — and
            // only populated below for days that are actually finalized.
            $day['kc_count'] = 0;
            $day['ck_count'] = 0;
        }
        $days[] = $day;
        $indexById[$day['id']] = count($days) - 1;
    }

    if ($includeAdminExtras) {
        $passengers = $pdo->query('SELECT id, day_id, leg, name, user_id, rate, paid, status FROM passengers ORDER BY day_id, leg, sort_order')->fetchAll();
        foreach ($passengers as $p) {
            $dayId = (int)$p['day_id'];
            if (!isset($indexById[$dayId])) continue;
            $idx = $indexById[$dayId];
            $days[$idx][$p['leg']][] = [
                'id' => (int)$p['id'],
                'name' => $p['name'],
                'user_id' => $p['user_id'] !== null ? (int)$p['user_id'] : null,
                'rate' => $p['rate'] !== null ? (float)$p['rate'] : null,
                'paid' => (bool)$p['paid'],
                'status' => $p['status'],
            ];
        }
    } else {
        // Interim assignment state (an admin still reviewing requests) is
        // never exposed publicly — this query only looks at passengers
        // belonging to a day that is BOTH published AND finalized.
        // A still-Tentative seat isn't locked in yet (same reasoning round
        // 86 already applied to the admin's own Board/Seats-tab leg-count
        // badges — see legCountText() in admin.html) — extended here so a
        // seat that's only tentatively held doesn't show up as a confirmed
        // seat icon to the public either.
        $counts = $pdo->query(
            "SELECT p.day_id, p.leg, COUNT(*) AS c
             FROM passengers p
             JOIN days d ON d.id = p.day_id
             WHERE d.published = 1 AND d.roster_finalized = 1 AND p.status = 'confirmed'
             GROUP BY p.day_id, p.leg"
        )->fetchAll();
        foreach ($counts as $c) {
            $dayId = (int)$c['day_id'];
            if (!isset($indexById[$dayId])) continue;
            $idx = $indexById[$dayId];
            $days[$idx][$c['leg'] . '_count'] = (int)$c['c'];
        }
    }

    $defaultsRows = $pdo->query('SELECT weekday, active, kc_time, ck_time FROM weekday_defaults')->fetchAll();
    $defaults = [];
    foreach ($defaultsRows as $r) {
        $defaults[$r['weekday']] = ['active' => (bool)$r['active'], 'kc_time' => $r['kc_time'], 'ck_time' => $r['ck_time']];
    }

    // Round 113 — the admin's own configurable seat capacity, exposed at
    // the top level (not nested under admin_profile) so it reaches every
    // caller of this function alike: the public board (schedule),
    // dashboard.html (also calls schedule), and admin.html (admin_schedule)
    // all size their own MAX_SEATS from this one field instead of each
    // hardcoding 4. Same "top-level, not admin_profile" convention
    // app_name already uses for exactly this reason — see admin.html's
    // renderProfile() comment.
    $result = ['days' => $days, 'defaults' => $defaults, 'app_name' => getAppName($pdo), 'announcement' => getAnnouncement($pdo), 'more_for_you_update' => getMoreForYouUpdateForPublic($pdo), 'max_seats' => currentMaxSeats($pdo)];

    if ($includeAdminExtras) {
        // Most-recently-registered passenger first — id is a reliable proxy
        // for registration order (AUTO_INCREMENT, monotonic) since the
        // users table has no created_at column, and it's correct whichever
        // path created the row: admin "add passenger" or a passenger's own
        // self-signup. Feeds the Users & rates tab's accordion list.
        // id > 0 excludes the admin's own "More for you" shadow rows
        // (round 107 — see migrate_v36.php) from the real passenger list.
        $result['users'] = $pdo->query('SELECT id, name, default_rate, boarding_point, drop_point, boarding_lat, boarding_lng, drop_lat, drop_lng, whatsapp_number, gender, active FROM users WHERE id > 0 ORDER BY id DESC')
            ->fetchAll();
        foreach ($result['users'] as &$u) {
            foreach (['boarding_lat', 'boarding_lng', 'drop_lat', 'drop_lng'] as $f) {
                $u[$f] = $u[$f] !== null ? (float)$u[$f] : null;
            }
        }
        unset($u);

        $result['admin_profile'] = $pdo->query('SELECT whatsapp_number, start_point, end_point, gender, upi_vpa, payments_enabled, news_published, entertainment_published FROM admin_profile WHERE id = 1')->fetch() ?: null;
        if ($result['admin_profile']) {
            $result['admin_profile']['payments_enabled'] = (bool)$result['admin_profile']['payments_enabled'];
            $result['admin_profile']['news_published'] = (bool)$result['admin_profile']['news_published'];
            $result['admin_profile']['entertainment_published'] = (bool)$result['admin_profile']['entertainment_published'];
        }

        $result['pending_requests'] = $pdo->query(
            "SELECT r.id, r.user_id, u.name AS user_name, r.date, r.leg, r.type, r.note, r.created_at
             FROM requests r JOIN users u ON u.id = r.user_id
             WHERE r.status = 'pending'
             ORDER BY r.date ASC, r.created_at ASC"
        )->fetchAll();

        // Total unread chat messages across every passenger's thread —
        // folded into this same already-polled response (see admin.html's
        // POLL_MS refresh cycle) rather than a separate poll, so the Chat
        // tab's badge stays live without adding another background request.
        $result['chat_unread_total'] = (int)$pdo->query(
            "SELECT COUNT(*) FROM chat_messages WHERE sender = 'passenger' AND read_at IS NULL"
        )->fetchColumn();

        // Day-wise collection report (every confirmed, rated passenger,
        // grouped by day) and the due-collection report (the same data,
        // just filtered to unpaid on the client) share this one structure —
        // 'paid' per passenger is what a 'Due' view filters on.
        $byDate = [];
        $grand = 0.0;
        $grandPaid = 0.0;
        foreach ($days as $day) {
            $total = 0.0;
            $paidTotal = 0.0;
            $people = [];
            foreach (['kc', 'ck'] as $leg) {
                foreach ($day[$leg] as $p) {
                    if (!isset($p['rate']) || $p['rate'] === null) continue;
                    $total += $p['rate'];
                    if ($p['paid']) $paidTotal += $p['rate'];
                    $people[] = [
                        'id' => $p['id'],
                        // The same passenger across two different days has
                        // two different 'id' values above (one per booking
                        // row) but the same user_id — this is what the
                        // Reports tab's "Passenger trip details" report
                        // groups by, so one person's several trips land in
                        // one row instead of one row apiece. Falls back to
                        // null for the rare legacy booking with no linked
                        // account, which the report itself groups by name
                        // instead when this is null.
                        'user_id' => $p['user_id'] ?? null,
                        'leg' => $leg,
                        'name' => $p['name'],
                        'rate' => $p['rate'],
                        'paid' => $p['paid'],
                    ];
                }
            }
            if ($total > 0) {
                $byDate[] = [
                    'date' => $day['date'],
                    'total' => round($total, 2),
                    'paid' => round($paidTotal, 2),
                    'due' => round($total - $paidTotal, 2),
                    'passengers' => $people,
                ];
                $grand += $total;
                $grandPaid += $paidTotal;
            }
        }
        $result['collection'] = [
            'byDate' => $byDate,
            'grand' => round($grand, 2),
            'grand_paid' => round($grandPaid, 2),
            'grand_due' => round($grand - $grandPaid, 2),
        ];
    }

    return $result;
}
