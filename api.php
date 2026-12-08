<?php
// api.php — backend for SMARTY.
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

// Round 199 — "WhatsApp notification ... time specification fixed
// internally" at Send week's schedule and Publish all drafts. Root cause:
// every kc_time/ck_time (on `days` and on `weekday_defaults`) is supposed
// to be a "H:MM AM/PM" string — admin.html's own time picker always writes
// that shape via readTimePicker()/formatTimeValue() — but migrate_v9.php
// (long before that picker existed) left the column-level SQL default as
// the OLD pre-picker shared-range string, '8.30 - 6.00', and backfilled
// every pre-existing row with whatever single `time_range` string it had
// at the time, in both the new kc_time AND ck_time columns verbatim. Any
// weekday/day whose time was never explicitly re-picked since then still
// holds that literal '8.30 - 6.00' garbage today. admin.html's own
// parseTimeOrDefault() already silently swaps an unrecognized value for a
// sane-looking default when RENDERING a picker (so the dropdowns never
// looked broken to the admin) — but every WhatsApp-message builder
// (collectWeekSchedule()/scheduleLinesFor(), buildBookingOpenMessage())
// reads kc_time/ck_time straight off the day object and drops it into the
// message text verbatim, with no such safety net — so a day carrying the
// old garbage sent "8.30 - 6.00" out to passengers instead of any real
// time. This normalizes every kc_time/ck_time this API ever hands back
// (see its call sites in getSchedule() below) so nothing un-pickable ever
// reaches a passenger-facing message again, using the exact same fallback
// values admin.html's own KC_TIME_DEFAULT/CK_TIME_DEFAULT already show in
// that situation, so server and UI agree. save_defaults/add_day below were
// also fixed to stop ever writing the old literal in the first place, and
// migrate_v67.php cleans up whatever's already sitting in the database.
function normalizeTimeOrDefault($v, $fallback) {
    $v = trim((string)$v);
    // Mirrors admin.html's own parseTimeOrDefault() exactly — same shape
    // AND the same 1-12 / 0-59 range check — so a value this function
    // accepts is guaranteed to be one the admin's own time picker would
    // also accept and display correctly, never a shape-only match that's
    // secretly out of range (e.g. "25:99 AM").
    if (preg_match('/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i', $v, $m)) {
        $hour = (int)$m[1];
        $minute = (int)$m[2];
        if ($hour >= 1 && $hour <= 12 && $minute >= 0 && $minute <= 59) return $v;
    }
    return $fallback;
}

// The admin-settable app name, shown everywhere the app used to hardcode
// "SMARTY" — page titles, headers, the chat widget, WhatsApp message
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
    $cached = ($name !== false && trim((string)$name) !== '') ? $name : 'SMARTY';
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

// Round 144 — the "What's New" splash: a full-screen, admin-*pushed* list
// of update highlights shown once to every unique visitor of the public
// board (index.html only), until they dismiss it — see whats_new_push
// below for the write side, and schema.sql's own admin_profile comment
// for the full design (in particular why this is version-numbered rather
// than just "posted"/"cleared" like announcement_text above: a public
// visitor has no account, so their own browser is the only place
// "already seen this one" can live, and it needs to be seen against a
// specific push, not just against "something exists").
// Returns null whenever nothing has ever been pushed, the admin has since
// cleared it, or migrate_v50.php hasn't been run yet — same "just show
// nothing" fail-safe as getAnnouncement() above.
function getWhatsNewSplash($pdo) {
    try {
        $row = $pdo->query(
            'SELECT whats_new_title, whats_new_points, whats_new_version, whats_new_pushed_at FROM admin_profile WHERE id = 1'
        )->fetch();
    } catch (PDOException $e) {
        return null;
    }
    if (!$row || empty($row['whats_new_points'])) return null;
    $points = json_decode($row['whats_new_points'], true);
    if (!is_array($points) || !count($points)) return null;
    return [
        'title' => $row['whats_new_title'] !== null && trim($row['whats_new_title']) !== '' ? $row['whats_new_title'] : "What's New",
        'points' => array_values($points),
        'version' => (int)$row['whats_new_version'],
        'pushed_at' => $row['whats_new_pushed_at'],
    ];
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
        // Round 134 — same pattern, for the Recipe of the Day card
        // (redesigned round 146 into several state-scoped recipes a day).
        'recipe_published' => '🍳 Recipes of the Day',
        // Round 136 — same pattern, for the new Destination of the Day card.
        'destination_published' => '🗺️ Destination of the Day',
        // Round 147 — same pattern, for the new Trending Reels card.
        'reels_published' => '🎞️ Trending Reels',
        // Round 169 — same pattern, for the new songs card. Round 170 —
        // relabeled to match the card's rename from "Trending Songs" to
        // "Romantic Songs" once its default content became a curated
        // Bengali+Hindi romantic-movie-song playlist.
        'songs_published' => '🎵 Romantic Songs',
        // Round 195 — same pattern, for the new E-Library card.
        'library_published' => '📚 E-Library',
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
// $actorLabel (round 152, auto_resolve_tentative_seats) lets a caller that
// isn't a human admin action say who actually did this — every existing
// call site leaves it at the default, so "by the travel partner" (the
// original, only wording before this param existed) is unchanged anywhere
// but the new automatic-cancellation path.
function cancelPassengerRecord($pdo, $passenger, $reason = null, $sendPush = true, $actorLabel = 'the travel partner') {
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
    $msg = "Your $legLabel ride on {$passenger['date']} was cancelled by $actorLabel.";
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

// Round 156 — the user's own report: "one can [make a] request for a trip
// if that trip is ended already." A passenger couldn't request a *past
// date* (my_request_create's own dayCheck already requires that date's row
// to exist and be published, and the dashboard's own "Request a seat" list
// only ever lists today-or-later dates), but a leg departing EARLIER TODAY
// stayed requestable all the way through the rest of that same calendar
// day, since nothing anywhere compared the clock to the leg's own
// departure time — only to its date.
//
// Same admin-picker time format ("8:30 AM") the three existing
// scheduled actions below (send_departure_reminders/auto_finalize_days/
// auto_resolve_tentative_seats) already each parse inline — pulled out
// here as one shared helper instead of a fourth inline copy, now that a
// live passenger-facing action needs the exact same logic too. Returns
// null (never treated as "departed") when the field isn't in that exact
// format — same "can't schedule against free text" call send_departure_
// reminders already makes for its own purposes — so a day whose time was
// hand-typed some other way is left exactly as requestable as it always
// was, rather than guessed at.
function legDepartureMoment($date, $timeStr) {
    $timeStr = trim((string)$timeStr);
    if ($timeStr === '') return null;
    $dt = DateTime::createFromFormat('Y-m-d g:i A', $date . ' ' . $timeStr);
    return $dt ?: null;
}
function legHasDeparted($date, $timeStr) {
    $moment = legDepartureMoment($date, $timeStr);
    return $moment !== null && $moment <= new DateTime();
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

// Shared by 'request_decline' (one request) and 'request_decline_bulk'
// (many at once, round 138) — one place for the decline itself, the
// in-app notification body, and the audit-log line, so the two can never
// drift out of sync. $reason may be '' — round 131 made a reason
// mandatory ("there should be a small comment box..."), and round 138
// walked that back to optional at the user's own request, so a blank
// reason is a normal, supported case here: the notification simply
// doesn't append a "Reason: ..." sentence, and decline_reason is stored
// as NULL rather than an empty string (consistent with how every other
// nullable text column in this schema represents "nothing typed").
// Returns the declined request's own details (for building a WhatsApp
// apology link client-side, the same way the single-decline flow always
// has) on success, or null if it was already handled by someone else, or
// the id doesn't exist/isn't pending — the caller decides what to do with
// a miss (fail the whole request for a single decline; just skip it and
// keep going for a bulk one).
function declineRequestById($pdo, $id, $reason) {
    $rq = $pdo->prepare("SELECT r.id, r.user_id, r.date, r.leg, r.type, u.name AS user_name FROM requests r JOIN users u ON u.id = r.user_id WHERE r.id = ? AND r.status = 'pending'");
    $rq->execute([$id]);
    $request = $rq->fetch();
    if (!$request) return null;

    $pdo->prepare("UPDATE requests SET status = 'declined', decline_reason = ? WHERE id = ?")
        ->execute([$reason !== '' ? $reason : null, $id]);

    $legLabel = $request['leg'] === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
    $type = $request['type'] ?? 'new';
    $body = $type === 'new'
        ? "Your $legLabel ride request for {$request['date']} couldn't be accommodated this time."
        : "Your requested change to your $legLabel ride on {$request['date']} couldn't be made this time — it's still booked as-is.";
    if ($reason !== '') $body .= " Reason: $reason";
    notifyUser($pdo, (int)$request['user_id'], 'Request update', $body);
    logAdminAction($pdo, 'Decline', "{$request['user_name']} — $legLabel {$request['date']}" . ($reason !== '' ? ": $reason" : ''));

    return [
        'id' => (int)$request['id'],
        'user_id' => (int)$request['user_id'],
        'user_name' => $request['user_name'],
        'date' => $request['date'],
        'leg' => $request['leg'],
        'type' => $type,
    ];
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
    // Round 178 — "all state government essential app and central
    // government essential app... category wise." Widened from just
    // DigiLocker/Aadhaar into a fuller "Government & ID" cluster: UMANG
    // (one single app bundling hundreds of central AND state government
    // services and utility-bill payments — DigiLocker itself is now also
    // reachable from inside UMANG, per PIB's own Oct-2024 press note) and
    // MyGov (the government's own citizen-engagement/announcements
    // platform), alongside the two that were already here. The THIRD
    // government link — each passenger's own state's official services
    // directory — isn't in this static list at all; see case
    // 'my_essentials' below, which appends it dynamically from the
    // passenger's live location, same geo-resolution Recipes/Destination/
    // Reels already share.
    ['name' => 'UMANG (all govt. services, one app)', 'category' => 'Government & ID', 'url' => 'https://web.umang.gov.in/'],
    ['name' => 'DigiLocker', 'category' => 'Government & ID', 'url' => 'https://www.digilocker.gov.in/'],
    ['name' => 'Aadhaar / mAadhaar', 'category' => 'Government & ID', 'url' => 'https://uidai.gov.in/'],
    ['name' => 'MyGov India', 'category' => 'Government & ID', 'url' => 'https://www.mygov.in/'],
    // Round 178 — "daily need... apps" widened with a Food & health
    // cluster, the one everyday-need category round 123's original list
    // didn't cover at all.
    ['name' => 'Zomato', 'category' => 'Food & health', 'url' => 'https://www.zomato.com/'],
    ['name' => 'Swiggy', 'category' => 'Food & health', 'url' => 'https://www.swiggy.com/'],
    ['name' => 'Practo (doctor consultation)', 'category' => 'Food & health', 'url' => 'https://www.practo.com/'],
    ['name' => 'Tata 1mg (medicines)', 'category' => 'Food & health', 'url' => 'https://www.1mg.com/'],
];

// Round 178 — maps each state/UT to its short code on IGOD (the
// "Integrated Government Online Directory," an official, NIC-run,
// category-wise directory of every state/UT's own departments, schemes,
// portals and downloads — igod.gov.in). This is what powers the
// geolocation-based "your state's own government services, category
// wise" link in 'my_essentials' below: a single verified, official,
// always-current directory per state, rather than this app trying to
// individually track/guess 36 separate state-portal homepages the way
// STATE_EPAPERS tracks 36 separate newspaper sites — a directory-of-
// directories is the more honest, lower-maintenance shape for "every
// state government's essential links" specifically. Codes confirmed
// directly against igod.gov.in/sg/states.
const STATE_GOVT_DIRECTORY_CODE = [
    'Andaman and Nicobar Islands' => 'AN', 'Andhra Pradesh' => 'AP', 'Arunachal Pradesh' => 'AR',
    'Assam' => 'AS', 'Bihar' => 'BR', 'Chandigarh' => 'CH', 'Chhattisgarh' => 'CG',
    'Dadra and Nagar Haveli and Daman and Diu' => 'ND', 'Delhi' => 'DL', 'Goa' => 'GA',
    'Gujarat' => 'GJ', 'Haryana' => 'HR', 'Himachal Pradesh' => 'HP', 'Jammu and Kashmir' => 'JK',
    'Jharkhand' => 'JH', 'Karnataka' => 'KA', 'Kerala' => 'KL', 'Ladakh' => 'LA',
    'Lakshadweep' => 'LD', 'Madhya Pradesh' => 'MP', 'Maharashtra' => 'MH', 'Manipur' => 'MN',
    'Meghalaya' => 'ML', 'Mizoram' => 'MZ', 'Nagaland' => 'NL', 'Odisha' => 'OD',
    'Puducherry' => 'PY', 'Punjab' => 'PB', 'Rajasthan' => 'RJ', 'Sikkim' => 'SK',
    'Tamil Nadu' => 'TN', 'Telangana' => 'TS', 'Tripura' => 'TR', 'Uttar Pradesh' => 'UP',
    'Uttarakhand' => 'UK', 'West Bengal' => 'WB',
];
// Falls back to IGOD's own state picker (never a 404) for a resolved name
// this map doesn't recognise — the same "never guess a broken deep link"
// caution ESSENTIAL_APPS' own top comment already documents.
function govtDirectoryUrlForState($stateName) {
    $code = STATE_GOVT_DIRECTORY_CODE[$stateName] ?? null;
    return $code ? "https://igod.gov.in/sg/{$code}/categories" : 'https://igod.gov.in/sg/states';
}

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
// Round 133 — cap on 'movies_search' results (see that case below). This
// one is a live, on-demand TMDB call made while a passenger is actually
// waiting on a response, not an overnight batch job, so it stays small
// enough to answer quickly.
const ENTERTAINMENT_SEARCH_MAX_RESULTS = 8;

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

// Round 133 — one detailed call per title, combining what used to be two
// separate TMDB requests (its own watch/providers call, and for a movie
// its own release_dates call) into a single request via TMDB's
// append_to_response — same free API, just one call doing the work of
// several. Also returns everything round 133 added on top of the
// original poster/platform badge: real genre names (TMDB's own
// /movie or /tv details endpoint returns full {id,name} objects, not
// just the bare category ids discover() returns), a 0-10 rating and its
// vote count, runtime (minutes for a movie; per-episode minutes for a
// show), the official YouTube trailer's video id if TMDB has one on
// file, and the first few names in its cast list. Every field stays
// independently nullable/empty on its own — a title missing one piece
// of data (most commonly: no trailer uploaded yet, or no cast entered)
// never drops the title or the fields TMDB *did* have. Returns null only
// if the whole details call itself failed (network hiccup, bad id) —
// callers already treat that the same as "no enrichment" for this title.
function tmdbEnrichTitle($mediaType, $id, $apiKey) {
    $appends = $mediaType === 'movie' ? 'videos,credits,watch/providers,release_dates' : 'videos,credits,watch/providers';
    $data = tmdbGet("/$mediaType/$id", ['append_to_response' => $appends], $apiKey);
    if (!$data) return null;

    $platformLabel = null;
    $platformType = null;
    if ($mediaType === 'movie' && tmdbInMovieHallFromDetails($data)) {
        $platformType = 'theatrical';
        $platformLabel = 'In Movie Hall';
    } else {
        $in = $data['watch/providers']['results']['IN'] ?? null;
        if ($in) {
            foreach (['flatrate', 'ads', 'free', 'rent', 'buy'] as $tier) {
                if (!empty($in[$tier][0]['provider_name'])) { $platformType = 'ott'; $platformLabel = $in[$tier][0]['provider_name']; break; }
            }
        }
    }

    $genres = array_values(array_filter(array_map(
        function ($g) { return trim((string)($g['name'] ?? '')); },
        $data['genres'] ?? []
    )));

    // Prefers TMDB's own "official" flag when more than one trailer is on
    // file, but keeps the first YouTube trailer found as a fallback rather
    // than requiring the official flag — plenty of legitimately official
    // trailers aren't flagged as such in TMDB's own data.
    $trailerKey = null;
    foreach (($data['videos']['results'] ?? []) as $v) {
        if (($v['site'] ?? '') === 'YouTube' && ($v['type'] ?? '') === 'Trailer') {
            if ($trailerKey === null) $trailerKey = (string)$v['key'];
            if (!empty($v['official'])) { $trailerKey = (string)$v['key']; break; }
        }
    }

    $cast = [];
    foreach (($data['credits']['cast'] ?? []) as $c) {
        if (count($cast) >= 3) break;
        if (!empty($c['name'])) $cast[] = (string)$c['name'];
    }

    $runtimeMinutes = null;
    if ($mediaType === 'movie') {
        $runtimeMinutes = !empty($data['runtime']) ? (int)$data['runtime'] : null;
    } elseif (!empty($data['episode_run_time'][0])) {
        $runtimeMinutes = (int)$data['episode_run_time'][0];
    }

    return [
        'platform_label' => $platformLabel,
        'platform_type' => $platformType,
        'genres' => $genres,
        'rating' => isset($data['vote_average']) && $data['vote_average'] > 0 ? round((float)$data['vote_average'], 1) : null,
        'vote_count' => isset($data['vote_count']) ? (int)$data['vote_count'] : null,
        'runtime_minutes' => $runtimeMinutes,
        'trailer_key' => $trailerKey,
        'cast' => $cast,
    ];
}

// Movies only (a web series is never "in a movie hall") — reads the same
// per-country release-dates data tmdbEnrichTitle() already fetched via
// append_to_response, rather than this making its own separate call the
// way it did before round 133. Type 2/3 are both "Theatrical"
// (limited/wide release). If India has one of those on record within the
// last ~45 days (still plausibly showing) or up to a week ahead (about to
// open), this movie counts as genuinely in cinemas right now rather than
// only ever a streaming title. A deliberately loose window since this app
// has no way to know any specific film's actual theatrical run length.
function tmdbInMovieHallFromDetails($data) {
    $in = null;
    foreach (($data['release_dates']['results'] ?? []) as $r) {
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
            $enrich = tmdbEnrichTitle($mediaType, (int)$r['id'], $apiKey) ?? [];
            $items[] = [
                'tmdb_id' => (int)$r['id'],
                'media_type' => $mediaType,
                'title' => (string)($r[$titleField] ?? ''),
                'language' => $langCode,
                'language_label' => $langLabel,
                'overview' => briefText($r['overview'] ?? ''),
                'poster_url' => !empty($r['poster_path']) ? TMDB_IMAGE_BASE . $r['poster_path'] : null,
                'release_date' => (string)($r[$dateField] ?? ''),
                'platform_label' => $enrich['platform_label'] ?? null,
                'platform_type' => $enrich['platform_type'] ?? null,
                'genres' => $enrich['genres'] ?? [],
                'rating' => $enrich['rating'] ?? null,
                'vote_count' => $enrich['vote_count'] ?? null,
                'runtime_minutes' => $enrich['runtime_minutes'] ?? null,
                'trailer_key' => $enrich['trailer_key'] ?? null,
                'cast' => $enrich['cast'] ?? [],
            ];
        }
    }
    return $items;
}

// Round 133 — "Coming soon" (movies only — a web series doesn't really
// have a theatrical release to look forward to the way a movie does,
// which is also why this never got a webseries equivalent). Same
// per-language discover-and-enrich shape as fetchTmdbCategory() above,
// just windowed to the *next* 30 days instead of the current calendar
// week, and with no "top up with trending" fallback — a language
// genuinely having nothing releasing in the next month is real
// information for a passenger deciding what to look forward to, not a
// thin week that needs papering over the way fetchTmdbCategory() treats
// "this week."
const ENTERTAINMENT_COMING_SOON_PER_LANGUAGE = 4;
function fetchTmdbComingSoonMovies($apiKey) {
    $today = new DateTime('today');
    $from = (clone $today)->modify('+1 day')->format('Y-m-d');
    $to = (clone $today)->modify('+30 days')->format('Y-m-d');
    $items = [];
    foreach (ENTERTAINMENT_LANGUAGES as $langCode => $langLabel) {
        $seen = [];
        $picked = [];
        $upcoming = tmdbGet('/discover/movie', [
            'with_original_language' => $langCode,
            'region' => 'IN',
            'primary_release_date.gte' => $from,
            'primary_release_date.lte' => $to,
            'sort_by' => 'popularity.desc',
            'page' => 1,
        ], $apiKey);
        foreach (($upcoming['results'] ?? []) as $r) {
            if (count($picked) >= ENTERTAINMENT_COMING_SOON_PER_LANGUAGE) break;
            if (empty($r['id']) || isset($seen[$r['id']])) continue;
            $seen[$r['id']] = true;
            $picked[] = $r;
        }
        foreach ($picked as $r) {
            $enrich = tmdbEnrichTitle('movie', (int)$r['id'], $apiKey) ?? [];
            $items[] = [
                'tmdb_id' => (int)$r['id'],
                'media_type' => 'movie',
                'title' => (string)($r['title'] ?? ''),
                'language' => $langCode,
                'language_label' => $langLabel,
                'overview' => briefText($r['overview'] ?? ''),
                'poster_url' => !empty($r['poster_path']) ? TMDB_IMAGE_BASE . $r['poster_path'] : null,
                'release_date' => (string)($r['primary_release_date'] ?? ''),
                'platform_label' => $enrich['platform_label'] ?? null,
                'platform_type' => $enrich['platform_type'] ?? null,
                'genres' => $enrich['genres'] ?? [],
                'rating' => $enrich['rating'] ?? null,
                'vote_count' => $enrich['vote_count'] ?? null,
                'runtime_minutes' => $enrich['runtime_minutes'] ?? null,
                'trailer_key' => $enrich['trailer_key'] ?? null,
                'cast' => $enrich['cast'] ?? [],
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

// Connect 4's own win-check (round 141) — same idea as tictactoeWinner()
// above but on a 6-row x 7-column board (row-major, index = row*7+col,
// row 0 = top) looking for 4 in a row instead of 3, so it can't just reuse
// TICTACTOE_WIN_LINES. Checks every horizontal, vertical, and both
// diagonal 4-in-a-row windows starting from each cell — cheap enough
// (well under a thousand comparisons on a 42-cell board) to just run
// after every move rather than tracking anything incrementally.
const CONNECT4_COLS = 7;
const CONNECT4_ROWS = 6;
// Finds the row a piece dropped into column $col lands on — gravity pulls
// it down to the lowest still-empty row — or null if that column is
// already full (games_move rejects a move there before this is ever
// called with a full column, but kept null-safe rather than assuming).
function connect4DropRow($board, $col) {
    for ($row = CONNECT4_ROWS - 1; $row >= 0; $row--) {
        if ($board[$row * CONNECT4_COLS + $col] === '-') return $row;
    }
    return null;
}
function connect4Winner($board) {
    $get = function ($row, $col) use ($board) {
        if ($row < 0 || $row >= CONNECT4_ROWS || $col < 0 || $col >= CONNECT4_COLS) return null;
        return $board[$row * CONNECT4_COLS + $col];
    };
    $directions = [[0, 1], [1, 0], [1, 1], [1, -1]];
    for ($row = 0; $row < CONNECT4_ROWS; $row++) {
        for ($col = 0; $col < CONNECT4_COLS; $col++) {
            $symbol = $get($row, $col);
            if ($symbol === '-' || $symbol === null) continue;
            foreach ($directions as [$dr, $dc]) {
                $match = true;
                for ($step = 1; $step < 4; $step++) {
                    if ($get($row + $dr * $step, $col + $dc * $step) !== $symbol) { $match = false; break; }
                }
                if ($match) return $symbol;
            }
        }
    }
    return (strpos($board, '-') === false) ? 'draw' : null;
}

// Rock-Paper-Scissors' own round-winner check (round 141) — returns 1 if
// $a beats $b, -1 if $b beats $a, 0 for a tie. Only three choices exist,
// so a plain lookup table is simpler to read (and easier to verify at a
// glance) than a modular-arithmetic trick.
const RPS_BEATS = ['rock' => 'scissors', 'paper' => 'rock', 'scissors' => 'paper'];
function rpsRoundWinner($a, $b) {
    if ($a === $b) return 0;
    return (RPS_BEATS[$a] ?? null) === $b ? 1 : -1;
}

// ---------- Chess (round 148) ----------
// A fourth 1v1 game type, joining Tic-Tac-Toe/Connect 4 on the shared
// game_matches table (see migrate_v53.php / schema.sql's own comment for
// the new game_type enum value and the chess_state column this needs —
// `board` stays unused for chess, same as it already is for rps, since a
// 42-char column can't hold a real chess position). Unlike Tic-Tac-Toe/
// Connect 4 (whose win-check is cheap enough that a wrong client-supplied
// move barely matters), a chess "move" needs REAL rules to mean anything
// at all — this is a genuine, from-scratch legal-move engine, validated
// entirely server-side, exactly the same "never trust the client's board"
// discipline as games_move's existing tictactoe/connect4 branches.
//
// Board representation: a flat 64-character string, index = rank*8+file,
// so index 0 = a1, 7 = h1, 56 = a8, 63 = h8 (i.e. White's back rank comes
// first) — uppercase letters are White, lowercase Black, '.' is empty.
// chess_state itself is one JSON object: {board, turn, castling, ep,
// halfmove, fullmove, last_move} — castling is a string subset of "KQkq"
// (which rights are still available), ep is either null or the square a
// pawn would land on to capture en passant, and last_move ({from,to} or
// null) only exists so the frontend can highlight the move that was just
// played.
//
// What's fully implemented: every piece's real movement rules, capturing,
// castling (both sides, with the actual can't-castle-through/out-of-check
// rules), en passant, pawn promotion (to queen/rook/bishop/knight, chosen
// by the player), check detection, and checkmate/stalemate detection to
// end the match. What's a disclosed simplification, same spirit as this
// app's other honest-approximation features (Recipes/Destination/Reels):
// insufficient-material detection only catches the simplest cases (bare
// kings, or king + one minor piece each side) rather than every technical
// draw position, there's no threefold-repetition draw claim, and the
// 50-move rule is approximated as an automatic draw at 75 moves (150
// half-moves) without progress, purely as a safety net against a
// truly-stuck game rather than a precise implementation of that rule. A
// player who wants out of a dragging game always has the existing
// "Forfeit match" button either way.
const CHESS_INITIAL_BOARD = 'RNBQKBNRPPPPPPPP................................pppppppprnbqkbnr';

function chessInitialState(): array {
    return [
        'board' => CHESS_INITIAL_BOARD,
        'turn' => 'w',
        'castling' => 'KQkq',
        'ep' => null,
        'halfmove' => 0,
        'fullmove' => 1,
        'last_move' => null,
    ];
}

function chessColorOf(string $piece): ?string {
    if ($piece === '.') return null;
    return $piece === strtoupper($piece) ? 'w' : 'b';
}

// Is $idx (0-63) attacked by any piece belonging to $byColor on this board
// string? The one routine every other check/checkmate/castling rule below
// is built on top of — deliberately generated fresh from board content
// rather than tracked incrementally, since a chess position is small
// enough (64 squares) that this is plenty fast for a casual turn-based
// game with seconds between moves, not something needing engine-grade
// performance.
function chessSquareAttacked(string $board, int $idx, string $byColor): bool {
    $file = $idx % 8;
    $rank = intdiv($idx, 8);

    // Pawns: a $byColor pawn standing one rank "behind" (from its own
    // point of view) and one file to either side attacks this square.
    $pawnRank = $rank + ($byColor === 'w' ? -1 : 1);
    if ($pawnRank >= 0 && $pawnRank < 8) {
        foreach ([-1, 1] as $df) {
            $f = $file + $df;
            if ($f < 0 || $f > 7) continue;
            $p = $board[$pawnRank * 8 + $f];
            if ($p !== '.' && chessColorOf($p) === $byColor && strtolower($p) === 'p') return true;
        }
    }

    // Knights
    foreach ([[1, 2], [2, 1], [2, -1], [1, -2], [-1, -2], [-2, -1], [-2, 1], [-1, 2]] as [$df, $dr]) {
        $f = $file + $df; $r = $rank + $dr;
        if ($f < 0 || $f > 7 || $r < 0 || $r > 7) continue;
        $p = $board[$r * 8 + $f];
        if ($p !== '.' && chessColorOf($p) === $byColor && strtolower($p) === 'n') return true;
    }

    // King (the other king can never legally be adjacent in a real game,
    // but this is also used to validate castling doesn't pass through a
    // square the opponent's king itself guards).
    for ($df = -1; $df <= 1; $df++) {
        for ($dr = -1; $dr <= 1; $dr++) {
            if ($df === 0 && $dr === 0) continue;
            $f = $file + $df; $r = $rank + $dr;
            if ($f < 0 || $f > 7 || $r < 0 || $r > 7) continue;
            $p = $board[$r * 8 + $f];
            if ($p !== '.' && chessColorOf($p) === $byColor && strtolower($p) === 'k') return true;
        }
    }

    // Sliding pieces — walk each ray until something blocks it; only the
    // FIRST piece hit on a ray can possibly be attacking through it.
    foreach ([[1, 1], [1, -1], [-1, 1], [-1, -1]] as [$df, $dr]) {
        $f = $file + $df; $r = $rank + $dr;
        while ($f >= 0 && $f < 8 && $r >= 0 && $r < 8) {
            $p = $board[$r * 8 + $f];
            if ($p !== '.') {
                if (chessColorOf($p) === $byColor && in_array(strtolower($p), ['b', 'q'], true)) return true;
                break;
            }
            $f += $df; $r += $dr;
        }
    }
    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$df, $dr]) {
        $f = $file + $df; $r = $rank + $dr;
        while ($f >= 0 && $f < 8 && $r >= 0 && $r < 8) {
            $p = $board[$r * 8 + $f];
            if ($p !== '.') {
                if (chessColorOf($p) === $byColor && in_array(strtolower($p), ['r', 'q'], true)) return true;
                break;
            }
            $f += $df; $r += $dr;
        }
    }

    return false;
}

function chessKingIndex(string $board, string $color): ?int {
    $pos = strpos($board, $color === 'w' ? 'K' : 'k');
    return $pos === false ? null : $pos;
}

function chessInCheck(string $board, string $color): bool {
    $kIdx = chessKingIndex($board, $color);
    if ($kIdx === null) return false; // shouldn't happen in a real game
    return chessSquareAttacked($board, $kIdx, $color === 'w' ? 'b' : 'w');
}

// PSEUDO-legal moves for the piece sitting at $from — every square that
// piece's own movement rules allow it to go to, BEFORE checking whether
// doing so would leave its own king in check (chessLegalMovesForSquare()
// below does that filtering). Each move is ['to' => idx, 'flag' => ...],
// where flag is 'normal', 'double' (two-square pawn opening move, which
// is what sets an en-passant target), 'ep' (en passant capture),
// 'castle_k'/'castle_q', or 'promo' (with an extra 'promo' => 'q'/'r'/
// 'b'/'n' — one entry per possible promotion piece, all sharing the same
// 'to').
function chessPseudoMoves(array $state, int $from): array {
    $board = $state['board'];
    $piece = $board[$from];
    if ($piece === '.') return [];
    $color = chessColorOf($piece);
    $type = strtolower($piece);
    $file = $from % 8; $rank = intdiv($from, 8);
    $moves = [];

    if ($type === 'p') {
        $dir = $color === 'w' ? 1 : -1;
        $startRank = $color === 'w' ? 1 : 6;
        $promoRank = $color === 'w' ? 7 : 0;
        $r1 = $rank + $dir;
        if ($r1 >= 0 && $r1 < 8 && $board[$r1 * 8 + $file] === '.') {
            if ($r1 === $promoRank) {
                foreach (['q', 'r', 'b', 'n'] as $pp) $moves[] = ['to' => $r1 * 8 + $file, 'flag' => 'promo', 'promo' => $pp];
            } else {
                $moves[] = ['to' => $r1 * 8 + $file, 'flag' => 'normal'];
                if ($rank === $startRank) {
                    $r2 = $rank + 2 * $dir;
                    if ($board[$r2 * 8 + $file] === '.') $moves[] = ['to' => $r2 * 8 + $file, 'flag' => 'double'];
                }
            }
        }
        foreach ([-1, 1] as $df) {
            $f = $file + $df;
            if ($f < 0 || $f > 7) continue;
            $r = $rank + $dir;
            if ($r < 0 || $r > 7) continue;
            $t = $r * 8 + $f;
            $tp = $board[$t];
            if ($tp !== '.' && chessColorOf($tp) !== $color) {
                if ($r === $promoRank) {
                    foreach (['q', 'r', 'b', 'n'] as $pp) $moves[] = ['to' => $t, 'flag' => 'promo', 'promo' => $pp];
                } else {
                    $moves[] = ['to' => $t, 'flag' => 'normal'];
                }
            } elseif ($tp === '.' && $state['ep'] !== null && $t === $state['ep']) {
                $moves[] = ['to' => $t, 'flag' => 'ep'];
            }
        }
    } elseif ($type === 'n') {
        foreach ([[1, 2], [2, 1], [2, -1], [1, -2], [-1, -2], [-2, -1], [-2, 1], [-1, 2]] as [$df, $dr]) {
            $f = $file + $df; $r = $rank + $dr;
            if ($f < 0 || $f > 7 || $r < 0 || $r > 7) continue;
            $t = $r * 8 + $f; $tp = $board[$t];
            if ($tp === '.' || chessColorOf($tp) !== $color) $moves[] = ['to' => $t, 'flag' => 'normal'];
        }
    } elseif ($type === 'b' || $type === 'r' || $type === 'q') {
        $dirs = [];
        if ($type !== 'r') $dirs = array_merge($dirs, [[1, 1], [1, -1], [-1, 1], [-1, -1]]);
        if ($type !== 'b') $dirs = array_merge($dirs, [[1, 0], [-1, 0], [0, 1], [0, -1]]);
        foreach ($dirs as [$df, $dr]) {
            $f = $file + $df; $r = $rank + $dr;
            while ($f >= 0 && $f < 8 && $r >= 0 && $r < 8) {
                $t = $r * 8 + $f; $tp = $board[$t];
                if ($tp === '.') {
                    $moves[] = ['to' => $t, 'flag' => 'normal'];
                } else {
                    if (chessColorOf($tp) !== $color) $moves[] = ['to' => $t, 'flag' => 'normal'];
                    break;
                }
                $f += $df; $r += $dr;
            }
        }
    } elseif ($type === 'k') {
        for ($df = -1; $df <= 1; $df++) {
            for ($dr = -1; $dr <= 1; $dr++) {
                if ($df === 0 && $dr === 0) continue;
                $f = $file + $df; $r = $rank + $dr;
                if ($f < 0 || $f > 7 || $r < 0 || $r > 7) continue;
                $t = $r * 8 + $f; $tp = $board[$t];
                if ($tp === '.' || chessColorOf($tp) !== $color) $moves[] = ['to' => $t, 'flag' => 'normal'];
            }
        }
        $homeRank = $color === 'w' ? 0 : 7;
        if ($rank === $homeRank && $file === 4) {
            $oppColor = $color === 'w' ? 'b' : 'w';
            if (!chessSquareAttacked($board, $from, $oppColor)) {
                $kRight = $color === 'w' ? 'K' : 'k';
                $qRight = $color === 'w' ? 'Q' : 'q';
                if (strpos($state['castling'], $kRight) !== false) {
                    $f5 = $homeRank * 8 + 5; $f6 = $homeRank * 8 + 6; $rookSq = $homeRank * 8 + 7;
                    if ($board[$f5] === '.' && $board[$f6] === '.' && $board[$rookSq] === ($color === 'w' ? 'R' : 'r')
                        && !chessSquareAttacked($board, $f5, $oppColor) && !chessSquareAttacked($board, $f6, $oppColor)) {
                        $moves[] = ['to' => $f6, 'flag' => 'castle_k'];
                    }
                }
                if (strpos($state['castling'], $qRight) !== false) {
                    $f3 = $homeRank * 8 + 3; $f2 = $homeRank * 8 + 2; $f1 = $homeRank * 8 + 1; $rookSq = $homeRank * 8 + 0;
                    if ($board[$f3] === '.' && $board[$f2] === '.' && $board[$f1] === '.' && $board[$rookSq] === ($color === 'w' ? 'R' : 'r')
                        && !chessSquareAttacked($board, $f3, $oppColor) && !chessSquareAttacked($board, $f2, $oppColor)) {
                        $moves[] = ['to' => $f2, 'flag' => 'castle_q'];
                    }
                }
            }
        }
    }
    return $moves;
}

// Applies one pseudo-move to a board STRING (not the full state — no
// castling-rights/en-passant/turn bookkeeping here, just the piece
// placement itself) and returns the resulting board. Used both by the
// legality filter below (on a throwaway copy, to test "does this leave my
// own king in check") and by the real move-application code in
// games_move (on the actual board that gets saved).
function chessApplyMoveToBoard(string $board, int $from, int $to, array $move, string $color): string {
    $piece = $board[$from];
    $flag = $move['flag'] ?? 'normal';
    $board[$from] = '.';
    if ($flag === 'ep') {
        $capRank = $color === 'w' ? intdiv($to, 8) - 1 : intdiv($to, 8) + 1;
        $board[$capRank * 8 + ($to % 8)] = '.';
        $board[$to] = $piece;
    } elseif ($flag === 'castle_k' || $flag === 'castle_q') {
        $homeRank = intdiv($from, 8);
        $board[$to] = $piece;
        if ($flag === 'castle_k') { $rookFrom = $homeRank * 8 + 7; $rookTo = $homeRank * 8 + 5; }
        else { $rookFrom = $homeRank * 8 + 0; $rookTo = $homeRank * 8 + 3; }
        $board[$rookTo] = $board[$rookFrom];
        $board[$rookFrom] = '.';
    } elseif ($flag === 'promo') {
        $p = $move['promo'] ?? 'q';
        $board[$to] = $color === 'w' ? strtoupper($p) : strtolower($p);
    } else {
        $board[$to] = $piece;
    }
    return $board;
}

// Real (fully filtered) legal moves for the piece at $from — every
// pseudo-move that doesn't leave that piece's own king in check once
// played. This is the ONE function games_move actually trusts: a
// submitted move is legal if and only if its destination square shows up
// here (matching promotion piece too, when relevant).
function chessLegalMovesForSquare(array $state, int $from): array {
    $board = $state['board'];
    $piece = $board[$from];
    if ($piece === '.') return [];
    $color = chessColorOf($piece);
    $legal = [];
    foreach (chessPseudoMoves($state, $from) as $mv) {
        $after = chessApplyMoveToBoard($board, $from, $mv['to'], $mv, $color);
        if (!chessInCheck($after, $color)) $legal[] = $mv;
    }
    return $legal;
}

// Every legal move for every one of $color's own pieces — only ever
// needed to answer "does this side have ANY legal move at all", which is
// exactly checkmate/stalemate detection, so games_move only calls this
// once, on the side about to move next, right after applying a move.
function chessAllLegalMoves(array $state, string $color): array {
    $board = $state['board'];
    $all = [];
    for ($i = 0; $i < 64; $i++) {
        if ($board[$i] === '.' || chessColorOf($board[$i]) !== $color) continue;
        foreach (chessLegalMovesForSquare($state, $i) as $mv) $all[] = ['from' => $i] + $mv;
    }
    return $all;
}

// Deliberately simple, disclosed approximation (see this section's own
// top comment) — catches bare kings and king-plus-one-minor-piece, not
// every technically-drawn material combination (e.g. same-colour-square
// bishops on both sides).
function chessInsufficientMaterial(string $board): bool {
    $nonKing = [];
    for ($i = 0; $i < 64; $i++) {
        $p = $board[$i];
        if ($p === '.' || strtolower($p) === 'k') continue;
        $nonKing[] = strtolower($p);
    }
    if (count($nonKing) === 0) return true;
    if (count($nonKing) === 1 && in_array($nonKing[0], ['n', 'b'], true)) return true;
    return false;
}

// Applies one already-LEGAL move (the caller is responsible for having
// verified that — either a human's submitted from/to/promotion checked
// against chessLegalMovesForSquare, or a bot move picked straight out of
// chessAllLegalMoves, which by construction only ever returns legal ones)
// and computes everything that follows from it: the new board/castling/
// en-passant/halfmove-clock state, and whether the game just ended. Factored
// out of games_move's chess branch (round 154) so the "Play vs Computer"
// bot's own reply move — see chessPickBotMove() below — goes through the
// exact same rules as a human move, rather than a second, easily-diverging
// copy of this logic. $result is 'win' (meaning $movingColor just won),
// 'draw', or null (game continues) — deliberately colour-relative rather
// than player1/player2-relative, since only the caller knows which side of
// this particular match is which player.
function chessApplyLegalMove(array $state, int $from, int $to, array $chosen, string $movingColor): array {
    $piece = $state['board'][$from];
    $wasCapture = $state['board'][$to] !== '.' || ($chosen['flag'] ?? '') === 'ep';
    $newState = $state;
    $newState['board'] = chessApplyMoveToBoard($state['board'], $from, $to, $chosen, $movingColor);

    $castling = $state['castling'];
    if (strtolower($piece) === 'k') $castling = str_replace($movingColor === 'w' ? ['K', 'Q'] : ['k', 'q'], '', $castling);
    $homeRank = $movingColor === 'w' ? 0 : 7;
    if ($from === $homeRank * 8 + 0) $castling = str_replace($movingColor === 'w' ? 'Q' : 'q', '', $castling);
    if ($from === $homeRank * 8 + 7) $castling = str_replace($movingColor === 'w' ? 'K' : 'k', '', $castling);
    // A captured rook on its own home square also permanently forfeits
    // that side's castling right on that flank, even though it was the
    // OPPONENT's rook that just got taken.
    if ($to === 0) $castling = str_replace('Q', '', $castling);
    if ($to === 7) $castling = str_replace('K', '', $castling);
    if ($to === 56) $castling = str_replace('q', '', $castling);
    if ($to === 63) $castling = str_replace('k', '', $castling);
    $newState['castling'] = $castling;

    $newState['ep'] = (($chosen['flag'] ?? '') === 'double') ? intdiv($from + $to, 2) : null;
    $newState['halfmove'] = (strtolower($piece) === 'p' || $wasCapture) ? 0 : ((int)$state['halfmove'] + 1);
    $newState['fullmove'] = (int)$state['fullmove'] + ($movingColor === 'b' ? 1 : 0);
    $newState['turn'] = $movingColor === 'w' ? 'b' : 'w';
    $newState['last_move'] = ['from' => $from, 'to' => $to];

    $oppColor = $newState['turn'];
    $oppHasMoves = !empty(chessAllLegalMoves($newState, $oppColor));
    $oppInCheck = chessInCheck($newState['board'], $oppColor);
    $result = null; $endNote = null;
    if (!$oppHasMoves) {
        $result = $oppInCheck ? 'win' : 'draw';
        $endNote = $oppInCheck ? 'checkmate' : 'stalemate';
    } elseif (chessInsufficientMaterial($newState['board'])) {
        $result = 'draw'; $endNote = 'insufficient material';
    } elseif ($newState['halfmove'] >= 150) {
        $result = 'draw'; $endNote = '75 moves with no capture or pawn move';
    }
    return ['state' => $newState, 'result' => $result, 'end_note' => $endNote, 'opp_in_check' => $oppInCheck];
}

function chessPieceValue(string $piece): int {
    switch (strtolower($piece)) {
        case 'p': return 1;
        case 'n': case 'b': return 3;
        case 'r': return 5;
        case 'q': return 9;
        default: return 0;
    }
}

// The "Play vs Computer" bot's own move picker (round 154). Deliberately
// simple and disclosed as such — this is a casual carpool app's practice
// opponent, not a real chess engine: no look-ahead, no positional
// evaluation, just "take the single most valuable capture on the board
// right now if one exists (ties broken at random), otherwise move
// uniformly at random among every legal move." Beatable on purpose, and
// cheap enough to run synchronously inside the same request as the
// human's own move (see games_move's chess branch) so a passenger never
// has to wait on or separately poll for the bot's reply.
function chessPickBotMove(array $state, string $color): ?array {
    $moves = chessAllLegalMoves($state, $color);
    if (!$moves) return null;
    $board = $state['board'];
    $best = [];
    $bestValue = -1;
    foreach ($moves as $mv) {
        $capturedPiece = ($mv['flag'] ?? '') === 'ep' ? 'p' : $board[$mv['to']];
        $value = $capturedPiece === '.' ? 0 : chessPieceValue($capturedPiece);
        if (($mv['flag'] ?? '') === 'promo' && ($mv['promo'] ?? 'q') === 'q') $value += 8;
        if ($value > $bestValue) { $bestValue = $value; $best = [$mv]; }
        elseif ($value === $bestValue) { $best[] = $mv; }
    }
    return $best[array_rand($best)];
}

// Ludo's own track length (round 141) — see game_room_players's own
// ludo_position schema comment for the full simplified-rules writeup
// (private per-player lane, no shared board or captures).
const LUDO_HOME_POSITION = 50;

// Reserved negative user ids for the built-in "Play vs Computer" bots
// (round 154 — "ludo and chess can be played with registered players and
// automated machine also"). Same convention as the admin's own -1/-2
// "More for you" shadow rows from round 107 (see migrate_v36.php's own
// comment and currentMoreForYouUserId() in auth.php): a real passenger's
// id is always positive (AUTO_INCREMENT starting at 1), so a negative id
// is a permanent, schema-column-free way to mark a users row as "not a
// real passenger" — every passenger-facing roster/list/booking query in
// this file already excludes id <= 0 for that exact reason, so these bot
// rows need no per-feature exclusion of their own anywhere: they simply
// never show up as a real passenger, only as an opponent inside the two
// game features that know about them. Uses the -90x range specifically so
// these can never collide with the admin's own -1/-2 (or a hypothetical
// future third admin slot). See migrate_v56.php for where these rows are
// actually inserted.
const CHESS_BOT_USER_ID = -901;
const LUDO_BOT_USER_IDS = [-902, -903, -904];

function isBotUserId(int $id): bool {
    return $id === CHESS_BOT_USER_ID || in_array($id, LUDO_BOT_USER_IDS, true);
}

// Shared 1v1-match display names (round 141; Chess added round 148) —
// used anywhere a push notification or error message needs to name which
// of the four game types a game_matches row actually is.
const GAME_TYPE_LABELS = ['tictactoe' => 'Tic-Tac-Toe', 'connect4' => 'Connect 4', 'rps' => 'Rock-Paper-Scissors', 'chess' => 'Chess'];

// Shared group-room display names (round 141 — Poll replaced by Ludo in
// this same slot; see game_rooms.room_type's own schema comment).
const GROUP_ROOM_TYPE_LABELS = ['trivia' => 'Trivia Room', 'word_chain' => 'Word Chain', 'ludo' => 'Ludo'];

// "Who's online right now" for the Games section (round 143 — "at the
// time of playing can you show who is online in this app now"). Rather
// than build a whole new presence system, this reuses the heartbeat
// log_session_heartbeat already writes roughly every 30 seconds while a
// passenger's tab is open and visible (see that action's own comment) —
// a user counts as online if their most recent heartbeat is within
// ONLINE_THRESHOLD_SECONDS, the same 90-second cap log_session_heartbeat
// already uses for a single heartbeat gap, so "online" here means the
// exact same window that heartbeat treats as one continuous visit rather
// than a fresh one. Closing the tab, backgrounding it, or a dead
// connection all just stop new heartbeats from arriving, so a passenger
// reads online for up to that same ~90 seconds after they actually
// leave, then quietly drops to offline on its own — no explicit
// "went offline" event needed. Returns a lookup set (id => true), not a
// plain list, since every caller below just needs an isset() check per
// user. Wrapped in try/catch like every other app_sessions-touching query
// in this file — the table may not exist yet on an install that hasn't
// run migrate_v37.php, in which case everyone simply reads offline.
const ONLINE_THRESHOLD_SECONDS = 90;
function onlineUserIds(PDO $pdo): array {
    try {
        $rows = $pdo->query(
            'SELECT DISTINCT user_id FROM app_sessions WHERE last_heartbeat_at >= (NOW() - INTERVAL ' . ONLINE_THRESHOLD_SECONDS . ' SECOND)'
        )->fetchAll(PDO::FETCH_COLUMN);
        return array_flip(array_map('intval', $rows));
    } catch (\Throwable $e) {
        return [];
    }
}

// Small shared helpers for the group games below (Trivia Room, Word
// Chain, Ludo) — every group-room action starts by loading the room and
// checking the caller is actually part of it, so this is factored out
// once rather than repeated in every case.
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

// Resolves every consecutive bot turn in a "Play vs Computer" Ludo room
// (round 154 — see grouproom_create_vs_bots and LUDO_BOT_USER_IDS above),
// starting from whatever turn_user_id the room is on right now. A Ludo
// bot needs no actual decision-making at all — this app's own simplified
// "private lane" Ludo (see game_room_players.ludo_position's schema
// comment) has exactly one token per player and a roll always applies
// itself, so a bot's turn is just the same random dice roll a human would
// make, run automatically. Deliberately mirrors grouproom_ludo_roll's own
// roll/advance/turn-passing logic line for line rather than sharing it
// outright, since that action's own version is written from "the current
// $uid just rolled" — a human, authenticated, single-roll request — while
// this one loops over however many consecutive bot turns are due (a bot
// rolling a 6 goes again, exactly like a human) and stops the moment
// either the room ends or the next turn belongs to a real passenger.
// Called right after a human's own roll (grouproom_ludo_roll) and right
// after a vs-bots room is created (grouproom_create_vs_bots, in case a bot
// drew the very first turn), and defensively at the top of grouproom_state
// for a ludo room — cheap (returns immediately once nothing's due) and
// covers any edge case where a bot turn was somehow left unresolved.
function resolveLudoBotTurns($pdo, $roomId) {
    for ($guard = 0; $guard < 60; $guard++) { // hard cap — a bot can never get this app stuck in an infinite loop
        $roomStmt = $pdo->prepare('SELECT * FROM game_rooms WHERE id = ?');
        $roomStmt->execute([$roomId]);
        $room = $roomStmt->fetch();
        if (!$room || $room['status'] !== 'active' || $room['room_type'] !== 'ludo') return;
        $turnId = $room['turn_user_id'] !== null ? (int)$room['turn_user_id'] : null;
        if ($turnId === null || !in_array($turnId, LUDO_BOT_USER_IDS, true)) return;

        $playerStmt = $pdo->prepare('SELECT * FROM game_room_players WHERE room_id = ? AND user_id = ?');
        $playerStmt->execute([$roomId, $turnId]);
        $player = $playerStmt->fetch();
        if (!$player) return;

        $roll = random_int(1, 6);
        $position = (int)$player['ludo_position'];
        $finished = false;
        if ($position < 0) {
            if ($roll === 6) $position = 0;
        } else {
            $target = $position + $roll;
            if ($target === LUDO_HOME_POSITION) { $position = $target; $finished = true; }
            elseif ($target < LUDO_HOME_POSITION) { $position = $target; }
        }
        $pdo->prepare('UPDATE game_room_players SET ludo_position = ? WHERE id = ?')->execute([$position, $player['id']]);
        $pdo->prepare('UPDATE game_rooms SET ludo_last_roll = ?, ludo_last_roller_id = ? WHERE id = ?')->execute([$roll, $turnId, $roomId]);

        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        $extraTurn = ($roll === 6) && !$finished;

        if ($finished) {
            $pdo->prepare("UPDATE game_rooms SET status = 'completed', completed_at = NOW(), turn_user_id = NULL WHERE id = ?")->execute([$roomId]);
            $pdo->prepare('UPDATE game_room_players SET score = 1 WHERE id = ?')->execute([$player['id']]);
            foreach ($joined as $p) {
                if ((int)$p['user_id'] === $turnId) continue;
                // sendPushToUser is a safe no-op for a bot id (no push
                // subscription row can ever exist for one) — no need to
                // filter LUDO_BOT_USER_IDS out here separately.
                sendPushToUser($pdo, (int)$p['user_id'], '🎲 Ludo', 'The race is over — someone made it home!');
            }
            return;
        }
        if (!$extraTurn) {
            $order = array_values(array_map(function ($p) { return (int)$p['user_id']; }, $joined));
            $idx = array_search($turnId, $order, true);
            $nextUserId = $order[($idx + 1) % count($order)];
            $pdo->prepare('UPDATE game_rooms SET turn_user_id = ? WHERE id = ?')->execute([$nextUserId, $roomId]);
            if (!in_array($nextUserId, LUDO_BOT_USER_IDS, true)) {
                sendPushToUser($pdo, $nextUserId, '🎲 Your turn', "It's your turn to roll in Ludo.");
                return; // next turn is a real passenger's — stop and let them roll
            }
            // else: next turn is ALSO a bot — loop continues.
        }
        // else: this bot rolled a 6 without finishing — it goes again,
        // turn_user_id untouched, loop continues.
    }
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
// Round 150 — the user's own words: "in Daily Puzzle add word suduku
// also." A Word Sudoku is the exact same 9x9 Sudoku rules/grid, just with
// 9 unique letters standing in for the digits 1-9 instead of the digits
// themselves. This app's version, in the same "honest simplification"
// spirit as its other disclosed approximations: the 9 letters come from
// one themed 9-letter word (chosen deterministically per date, same
// spirit as todaysTriviaQuestionIds()), each letter mapped to a fixed
// digit 1-9 by its position in the word — but the word is NOT specially
// engineered to actually spell itself out along any row/column/diagonal
// of the solved grid (that would need a real constraint solver, not just
// a digit shuffle, to guarantee); it only supplies which 9 letters are in
// play, exactly the common, casual "Word Sudoku" design used by most
// mobile puzzle apps, revealed as a fun little payoff once the grid is
// actually solved rather than functioning as a geometric answer key.
// Every word below was hand-checked to have exactly 9 letters with zero
// repeats (a real requirement — Sudoku's row/column/box rules only work
// if there are exactly 9 distinct symbols to place at all).
const WORD_SUDOKU_WORDS = [
    'COMPUTERS', 'SOMETHING', 'BIRTHDAYS', 'SUBMARINE', 'KEYBOARDS',
    'NORTHSIDE', 'SOUTHLAND', 'WORKPLACE', 'FORMULATE', 'TEACHINGS',
    'BLUEPRINT', 'CHAMPIONS', 'DIPLOMATS', 'IMPACTFUL', 'THUMBNAIL',
    'BACKSTORY', 'ADJUSTING', 'FUNDRAISE', 'HYDRAULIC', 'NUMERICAL',
    'PODCASTER', 'STORYLINE', 'WATCHDOGS',
];
// Same generator as generateDailySudoku() (reuses sudokuFill() as-is —
// the underlying grid-filling logic doesn't care whether the 9 symbols
// end up displayed as digits or letters), seeded from a DIFFERENT string
// than plain generateDailySudoku($date) so the two puzzle types don't
// happen to produce the same underlying layout on the same date, then the
// finished digit grid/solution are mapped through today's word's own 9
// letters (word[0] stands in for digit 1, word[1] for digit 2, and so
// on) — a blank cell (digit 0) maps to '' rather than a letter.
function generateDailyWordSudoku($date) {
    $seed = crc32($date . '-word_sudoku');
    $word = WORD_SUDOKU_WORDS[$seed % count(WORD_SUDOKU_WORDS)];
    $letters = str_split($word);
    mt_srand($seed);
    $solution = array_fill(0, 9, array_fill(0, 9, 0));
    sudokuFill($solution);
    $puzzle = $solution;
    $cellsToBlank = 40; // same difficulty as the number version
    $positions = range(0, 80);
    shuffle($positions);
    for ($i = 0; $i < $cellsToBlank; $i++) {
        $pos = $positions[$i];
        $puzzle[intdiv($pos, 9)][$pos % 9] = 0;
    }
    mt_srand();
    $toLetters = function ($digitGrid) use ($letters) {
        return array_map(
            fn($row) => array_map(fn($d) => $d === 0 ? '' : $letters[$d - 1], $row),
            $digitGrid
        );
    };
    return ['grid' => $toLetters($puzzle), 'solution' => $toLetters($solution), 'word' => $word];
}

// Round 150 — true once migrate_v54.php has added puzzle_type/word to
// daily_puzzles (and puzzle_type to puzzle_progress); cached per-request
// via a static so this doesn't re-hit information_schema on every single
// Daily Puzzle call. Lets the ORIGINAL number Sudoku keep working,
// unmigrated, in the gap between this code deploying and the admin
// running that migration — only actually requesting the new
// 'word_sudoku' type requires it (checked where this is called).
function puzzleTypeColumnExists($pdo) {
    static $exists = null;
    if ($exists === null) {
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_puzzles' AND COLUMN_NAME = 'puzzle_type'"
        );
        $exists = (int)$stmt->fetchColumn() > 0;
    }
    return $exists;
}

// Reads today's cached puzzle, generating and caching it on first request
// for that date — exactly the "compute/fetch once, everyone reads the
// cache" shape news_cache/movies_cache already use, just computed locally
// instead of fetched from an outside source. $type is 'sudoku' (default,
// pre-round-150 behavior) or 'word_sudoku' (round 150) — see
// puzzleTypeColumnExists()'s own comment for why 'sudoku' still works
// even before migrate_v54.php has run, while 'word_sudoku' genuinely needs
// it (there's no pre-migration column to fall back to for a puzzle type
// that didn't exist before this round).
function getOrCreateDailyPuzzle($pdo, $date, $type = 'sudoku') {
    $migrated = puzzleTypeColumnExists($pdo);
    if (!$migrated && $type !== 'sudoku') {
        fail('Word Sudoku needs one more setup step — run migrate_v54.php once from the admin, then reload.', 400);
    }
    if ($migrated) {
        $stmt = $pdo->prepare('SELECT grid_json, solution_json, word FROM daily_puzzles WHERE puzzle_date = ? AND puzzle_type = ?');
        $stmt->execute([$date, $type]);
    } else {
        $stmt = $pdo->prepare('SELECT grid_json, solution_json FROM daily_puzzles WHERE puzzle_date = ?');
        $stmt->execute([$date]);
    }
    $row = $stmt->fetch();
    if ($row) {
        return ['grid' => json_decode($row['grid_json'], true), 'solution' => json_decode($row['solution_json'], true), 'word' => $row['word'] ?? null];
    }
    $puzzle = $type === 'word_sudoku' ? generateDailyWordSudoku($date) : generateDailySudoku($date);
    try {
        if ($migrated) {
            $pdo->prepare('INSERT INTO daily_puzzles (puzzle_date, puzzle_type, grid_json, solution_json, word) VALUES (?, ?, ?, ?, ?)')
                ->execute([$date, $type, json_encode($puzzle['grid']), json_encode($puzzle['solution']), $puzzle['word'] ?? null]);
        } else {
            $pdo->prepare('INSERT INTO daily_puzzles (puzzle_date, grid_json, solution_json) VALUES (?, ?, ?)')
                ->execute([$date, json_encode($puzzle['grid']), json_encode($puzzle['solution'])]);
        }
    } catch (\Throwable $e) {
        // Two requests racing to generate the same date's first puzzle —
        // whichever lost the INSERT just uses the grid it already built in
        // memory; both are the same puzzle anyway since both generators
        // are seeded deterministically from the date.
    }
    return $puzzle;
}

// ---------- Recipe of the Day (round 134, redesigned round 146) ----------
// Pulled from TheMealDB (https://www.themealdb.com/api.php) — no signup
// needed for reasonable use (the shared test key '1' below is TheMealDB's
// own publicly documented one, same spirit as Open-Meteo needing no key
// at all), so this app's own "no paid API" rule stays intact. Same
// "compute/fetch once per date, everyone reads the cache" shape
// getOrCreateDailyPuzzle() just above already uses — chosen over
// movies_cache's "an external scheduler refreshes it" shape because
// there's no need for a fifth secret-gated cron URL when a live fetch
// this cheap (at most a handful of calls, once a day per state, only on
// the first request for that date+state) is no riskier than
// my_weather/my_aqi already making a live Open-Meteo call on every single
// dashboard load — the admin has nothing new to set up in
// cron_config.php for this card.
//
// Round 146 is the user's own follow-up: "add multiple food recipes daily
// in Today's Dish considering the area by geo location" — read as the
// exact same two-part redesign round 140 gave Destination of the Day
// (several picks a day, not one; scoped to the passenger's own current
// state) applied to this card instead. "Current state (as per geo
// location)" reuses resolveNewsRegion() the same way that redesign did —
// see my_recipe_today's own comment below.
//
// The one real wrinkle recipes have that destinations didn't: Wikipedia
// has an article for nearly any place name, but TheMealDB's entire
// "Indian" cuisine dataset is small (a couple dozen dishes total, mostly
// well-known North-Indian/Mughlai names), and it has no "dishes from this
// Indian state" filter at all — so unlike offbeatCandidatesForState()'s
// titles (which almost always resolve on Wikipedia), a genuinely
// region-specific dish name like "Shorshe Ilish" or "Litti Chokha" often
// simply isn't in TheMealDB's library and a name search for it comes back
// empty. That's disclosed here rather than papered over: this app has no
// authority of its own to claim a manually-written recipe is TheMealDB's,
// so fetchDailyRecipesFromMealDb() below tries each of that state's own
// signature dishes by name first (real recipes when TheMealDB actually
// has them, tagged 'matched_region' => true so the UI can say so), then
// tops up whatever's still missing from TheMealDB's general Indian pool
// (tagged 'matched_region' => false) — so every passenger reliably still
// sees RECIPES_PER_DAY real, fully-detailed recipes each day, just not
// always all of them specific to their own state, exactly the same
// "a fallback beats an empty screen" spirit fetchTmdbCategory()'s own
// popular-titles top-up already uses.
const MEALDB_BASE_URL = 'https://www.themealdb.com/api/json/v1/1';
const RECIPES_PER_DAY = 4;

// Hand-curated, well-known signature dishes per state — the closest
// equivalent this card has to STATE_OFFBEAT_DESTINATIONS's own list,
// except these are picked for being recognisably regional, not for being
// obscure (a "food of the day" card is meant to look appetising, not
// hidden). NATIONAL_DISH_FALLBACK pads a short state list and is the
// whole candidate pool for any state not covered below — same
// STATE_EPAPERS/NATIONAL_EPAPERS-shaped fallback every other geo-scoped
// card on this app already uses.
const NATIONAL_DISH_FALLBACK = [
    'Butter Chicken', 'Chicken Tikka Masala', 'Biryani', 'Dal Makhani', 'Palak Paneer',
    'Chana Masala', 'Rogan Josh', 'Vindaloo', 'Chapati', 'Naan', 'Samosa', 'Gulab Jamun',
];
const STATE_SIGNATURE_DISHES = [
    'West Bengal' => ['Shorshe Ilish', 'Cholar Dal', 'Chingri Malai Curry', 'Kosha Mangsho', 'Luchi Alur Dom', 'Mishti Doi'],
    'Sikkim' => ['Sikkimese Momo', 'Gundruk', 'Phagshapa', 'Sael Roti'],
    'Maharashtra' => ['Puran Poli', 'Misal Pav', 'Vada Pav', 'Sabudana Khichdi', 'Solkadhi'],
    'Karnataka' => ['Bisi Bele Bath', 'Ragi Mudde', 'Neer Dosa', 'Mangalorean Fish Curry', 'Mysore Pak'],
    'Kerala' => ['Appam with Stew', 'Kerala Fish Curry', 'Puttu and Kadala Curry', 'Avial', 'Malabar Biryani'],
    'Tamil Nadu' => ['Chettinad Chicken Curry', 'Pongal', 'Kothu Parotta', 'Rasam', 'Idiyappam'],
    'Rajasthan' => ['Dal Baati Churma', 'Laal Maas', 'Gatte ki Sabzi', 'Ker Sangri', 'Pyaaz Kachori'],
    'Himachal Pradesh' => ['Dham', 'Siddu', 'Chana Madra', 'Babru'],
    'Uttarakhand' => ['Kafuli', 'Bhatt ki Churkani', 'Aloo ke Gutke', 'Bal Mithai'],
    'Uttar Pradesh' => ['Lucknowi Biryani', 'Tunday Kebab', 'Kachori Sabzi', 'Petha'],
    'Gujarat' => ['Undhiyu', 'Dhokla', 'Thepla', 'Khandvi', 'Fafda Jalebi'],
    'Madhya Pradesh' => ['Bhutte ka Kees', 'Poha Jalebi', 'Dal Bafla', 'Bhopali Gosht Korma'],
    'Odisha' => ['Dalma', 'Pakhala Bhata', 'Chhena Poda', 'Macha Ghanta'],
    'Assam' => ['Assamese Fish Tenga', 'Khar', 'Assamese Duck Curry', 'Pitha'],
    'Meghalaya' => ['Jadoh', 'Dohneiiong', 'Nakham Bitchi'],
    'Goa' => ['Goan Fish Curry', 'Goan Vindaloo', 'Goan Xacuti', 'Bebinca', 'Sorpotel'],
    'Punjab' => ['Sarson da Saag', 'Makki di Roti', 'Amritsari Kulcha', 'Chole Bhature', 'Punjabi Kadhi'],
    'Andhra Pradesh' => ['Andhra Chicken Curry', 'Gongura Pachadi', 'Pesarattu', 'Pulihora'],
    'Telangana' => ['Hyderabadi Biryani', 'Mirchi ka Salan', 'Sarva Pindi', 'Double ka Meetha'],
    'Ladakh' => ['Skyu', 'Ladakhi Thukpa', 'Chutagi'],
    'Jammu and Kashmir' => ['Rogan Josh', 'Kashmiri Yakhni', 'Modur Pulav', 'Kashmiri Dum Aloo'],
    'Bihar' => ['Litti Chokha', 'Sattu Paratha', 'Thekua', 'Chana Ghugni'],
    'Chhattisgarh' => ['Chila', 'Bafauri', 'Chhattisgarhi Muthia', 'Faraa'],
    'Jharkhand' => ['Dhuska', 'Rugra', 'Chilka Roti', 'Handia'],
    'Delhi' => ['Delhi Chole Bhature', 'Butter Chicken', 'Nihari', 'Daulat ki Chaat'],
    'Haryana' => ['Bajra Khichdi', 'Hara Dhania Cholia', 'Kachri ki Sabzi'],
    'Tripura' => ['Mui Borok', 'Bangui', 'Chakhwi'],
    'Manipur' => ['Eromba', 'Chak-hao Kheer', 'Singju'],
    'Nagaland' => ['Naga Smoked Pork with Bamboo Shoot', 'Axone', 'Naga Thali'],
    'Mizoram' => ['Bai', 'Vawksa Rep', 'Zu Chiar'],
    'Arunachal Pradesh' => ['Arunachali Thukpa', 'Zan', 'Apong Rice Beer Snacks'],
    'Andaman and Nicobar Islands' => ['Grilled Andaman Lobster', 'Coconut Prawn Curry', 'Tapioca Fish Curry'],
    'Puducherry' => ['Pondicherry Fish Curry', 'French-Tamil Creole Curry', 'Kadambam'],
    'Chandigarh' => ['Chandigarh Chole Kulche', 'Amritsari Fish'],
    'Lakshadweep' => ['Lakshadweep Tuna Curry', 'Coconut Fish Fry'],
    'Dadra and Nagar Haveli and Daman and Diu' => ['Daman Prawn Curry', 'Chikhaana'],
];

// Returns {own, padding} rather than one merged list — unlike
// offbeatCandidatesForState() (where every candidate is equally "off-beat"
// regardless of which list it came from), a recipe found under the
// national padding is NOT that state's own signature dish, so
// fetchDailyRecipesFromMealDb() below needs to know which tier a name
// came from to tag matched_region honestly.
function dishCandidatesForState($stateName) {
    $own = ($stateName && isset(STATE_SIGNATURE_DISHES[$stateName])) ? STATE_SIGNATURE_DISHES[$stateName] : [];
    $padding = array_values(array_diff(NATIONAL_DISH_FALLBACK, $own));
    return ['own' => $own, 'padding' => $padding];
}

function mealdbGet($path) {
    return httpGetJson(MEALDB_BASE_URL . $path, 8);
}

// TheMealDB returns ingredients/measures as twenty numbered
// strIngredientN/strMeasureN fields, most blank for any given recipe —
// this collapses that into a plain ordered list, skipping any pair whose
// ingredient name is blank.
function mealdbShapeRecipe($meal) {
    $ingredients = [];
    for ($i = 1; $i <= 20; $i++) {
        $name = trim((string)($meal["strIngredient$i"] ?? ''));
        if ($name === '') continue;
        $ingredients[] = ['name' => $name, 'measure' => trim((string)($meal["strMeasure$i"] ?? ''))];
    }
    return [
        'mealdb_id' => (string)($meal['idMeal'] ?? ''),
        'title' => (string)($meal['strMeal'] ?? ''),
        'category' => (string)($meal['strCategory'] ?? ''),
        'area' => (string)($meal['strArea'] ?? ''),
        'image_url' => !empty($meal['strMealThumb']) ? $meal['strMealThumb'] : null,
        'instructions' => trim((string)($meal['strInstructions'] ?? '')),
        'video_url' => !empty($meal['strYoutube']) ? $meal['strYoutube'] : null,
        'source_url' => !empty($meal['strSource']) ? $meal['strSource'] : null,
        'ingredients' => $ingredients,
    ];
}

// Picks up to RECIPES_PER_DAY recipes for $date+$stateName in three
// tiers, each only run if the previous one didn't already fill the day:
// (1) that state's own signature dishes by name search — real TheMealDB
// data whenever it actually has that exact dish, tagged
// matched_region=true, since this is genuinely that state's own food;
// (2) the national fallback pool by name search — also real TheMealDB
// data when found, but tagged matched_region=false, because a dish like
// "Butter Chicken" isn't specific to this passenger's state just because
// TheMealDB happens to have it (an earlier version of this function
// searched both pools together and mislabeled a national-pool hit as a
// state favorite — caught in testing, fixed by keeping the two searches
// separate); (3) TheMealDB's general "Indian" cuisine filter, topping up
// anything still missing (also matched_region=false) so the card is never
// sparse just because a genuinely regional dish name isn't in TheMealDB's
// small library — see this section's own top-of-file comment for the
// full reasoning. Deterministic per date+state — mt_srand()+shuffle()
// seeded from both, the same trick fetchDailyDestinationsFromWikipedia()
// uses — so two requests racing to generate the same date+state's first
// list land on the same picks. A genuine network failure (TheMealDB
// unreachable) stops immediately rather than burning through every
// remaining name/lookup with the same timeout; whatever's already been
// collected (possibly nothing) is returned as-is, and every later tier is
// skipped too since it would fail identically.
function fetchDailyRecipesFromMealDb($date, $stateName) {
    $candidates = dishCandidatesForState($stateName);
    $own = $candidates['own'];
    $padding = $candidates['padding'];
    mt_srand(crc32($date . '_' . $stateName));
    shuffle($own);
    mt_srand();
    mt_srand(crc32($date . '_' . $stateName . '_padding'));
    shuffle($padding);
    mt_srand();

    $results = [];
    $usedIds = [];
    $attempts = 0;
    $maxAttempts = max(RECIPES_PER_DAY * 3, 12);
    $networkDown = false;

    // Tier 1: this state's own signature dishes — the only tier allowed
    // to tag matched_region=true.
    foreach ($own as $name) {
        if ($networkDown || count($results) >= RECIPES_PER_DAY || $attempts >= $maxAttempts) break;
        $data = mealdbGet('/search.php?s=' . urlencode($name));
        $attempts++;
        if ($data === null) { $networkDown = true; break; }
        $meal = $data['meals'][0] ?? null;
        if ($meal && !in_array((string)$meal['idMeal'], $usedIds, true)) {
            $recipe = mealdbShapeRecipe($meal);
            $recipe['matched_region'] = true;
            $results[] = $recipe;
            $usedIds[] = (string)$meal['idMeal'];
        }
    }

    // Tier 2: the national fallback pool by name — real dishes, but never
    // this state's own, so matched_region=false even on a hit.
    if (!$networkDown && count($results) < RECIPES_PER_DAY) {
        foreach ($padding as $name) {
            if (count($results) >= RECIPES_PER_DAY || $attempts >= $maxAttempts) break;
            $data = mealdbGet('/search.php?s=' . urlencode($name));
            $attempts++;
            if ($data === null) { $networkDown = true; break; }
            $meal = $data['meals'][0] ?? null;
            if ($meal && !in_array((string)$meal['idMeal'], $usedIds, true)) {
                $recipe = mealdbShapeRecipe($meal);
                $recipe['matched_region'] = false;
                $results[] = $recipe;
                $usedIds[] = (string)$meal['idMeal'];
            }
        }
    }

    // Tier 3: whatever TheMealDB's general Indian filter still has that
    // isn't already in this list.
    if (!$networkDown && count($results) < RECIPES_PER_DAY) {
        $indian = mealdbGet('/filter.php?a=Indian');
        $list = $indian['meals'] ?? null;
        if (is_array($list) && count($list) > 0) {
            mt_srand(crc32($date . '_' . $stateName . '_topup'));
            shuffle($list);
            mt_srand();
            foreach ($list as $item) {
                if (count($results) >= RECIPES_PER_DAY) break;
                if (in_array((string)$item['idMeal'], $usedIds, true)) continue;
                $detail = mealdbGet('/lookup.php?i=' . urlencode($item['idMeal']));
                $meal = $detail['meals'][0] ?? null;
                if ($meal) {
                    $recipe = mealdbShapeRecipe($meal);
                    $recipe['matched_region'] = false;
                    $results[] = $recipe;
                    $usedIds[] = (string)$meal['idMeal'];
                }
            }
        }
    }

    // Absolute last resort, same as round 134's own original fallback —
    // if even the general Indian filter came back empty (but the network
    // itself is fine), a single random meal of any cuisine still beats
    // showing nothing at all.
    if (!$networkDown && empty($results)) {
        $random = mealdbGet('/random.php');
        $meal = $random['meals'][0] ?? null;
        if ($meal) {
            $recipe = mealdbShapeRecipe($meal);
            $recipe['matched_region'] = false;
            $results[] = $recipe;
        }
    }

    return $results;
}

// Reads today's cached list for this state, fetching and caching it (via
// TheMealDB) on first request for that date+state pair. Returns an empty
// array — never throws — if TheMealDB couldn't be reached at all on that
// first request; nothing gets cached in that case, so the very next
// request for that date+state simply tries again rather than caching a
// permanent "nothing today."
function getOrCreateDailyRecipes($pdo, $date, $stateName) {
    $stmt = $pdo->prepare('SELECT recipes_json FROM daily_recipes WHERE recipe_date = ? AND state_key = ?');
    $stmt->execute([$date, $stateName]);
    $row = $stmt->fetch();
    if ($row) return json_decode($row['recipes_json'], true);

    $recipes = fetchDailyRecipesFromMealDb($date, $stateName);
    if (empty($recipes)) return [];
    try {
        $pdo->prepare('INSERT INTO daily_recipes (recipe_date, state_key, recipes_json, fetched_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE recipes_json = VALUES(recipes_json)')
            ->execute([$date, $stateName, json_encode($recipes)]);
    } catch (\Throwable $e) {
        // Two requests racing to generate the same date+state's first list
        // — whichever lost the INSERT just shows the one it already
        // fetched itself; both are the same picks anyway per the
        // deterministic pick above, so nothing is actually inconsistent.
    }
    return $recipes;
}

// ---------- Destination of the Day (round 136, redesigned round 140) ----------
// Round 136 built this as one same-for-everyone, pan-India pick — mostly
// already-famous places (Taj Mahal, Jaipur, Goa...), the same way a first
// pass at "travel card" naturally reaches for recognizable names. Round
// 140 is the user's own explicit correction: "Destination of the Day will
// provide the off beat multiple lucrative tourist locations of current
// state (as per geo location)." Three changes bundled into one redesign:
// (a) several picks a day, not one; (b) genuinely off-the-beaten-path
// spots, not the postcard-famous ones already in round 136's list; (c)
// scoped to the passenger's own current state rather than pan-India.
//
// "Current state (as per geo location)" reuses resolveNewsRegion() —
// built for the Daily news card (round 120) to answer exactly this
// question — rather than adding a second geocoding path; the client sends
// the same live-GPS coordinates via getCurrentLocationBestEffort() (also
// shared with Weather/Daily news), and this falls back to 'West Bengal' on
// the identical "no location, or Nominatim couldn't resolve one" terms
// my_news already uses, since that's this app's own home state anyway.
//
// Pulled from Wikipedia's free REST API (en.wikipedia.org/api/rest_v1/
// page/summary/<title>) — no signup, no key, a documented 200-requests-
// per-second rate limit (Wikimedia_APIs/Rate_limits) that a once-a-day-
// per-state fetch never gets remotely close to, so this keeps the app's
// standing "no paid API" rule intact the same way TheMealDB/Open-Meteo/
// Nominatim already do. Wikipedia's own content is CC BY-SA — showing the
// extract with a "Read more on Wikipedia" link back to the source page
// (built into every card below) is exactly the attribution that license
// asks for, so nothing extra is needed there.
//
// There's still no "off-beat destinations near this state" endpoint to
// call, so — same as round 136 — a hand-curated list IS the relevance
// (and, this round, the "off-beat") filter: every title below was picked
// by hand specifically to skip the postcard-famous spot for that state in
// favor of a genuinely lesser-known one. NATIONAL_OFFBEAT_FALLBACK pads
// out a state whose own list runs short of a full day's picks, and is the
// whole candidate pool for any state not explicitly covered — mirroring
// STATE_EPAPERS/NATIONAL_EPAPERS's own fallback shape for the Daily news
// card above, rather than inventing a different convention for the same
// kind of problem.
const WIKIPEDIA_SUMMARY_BASE_URL = 'https://en.wikipedia.org/api/rest_v1/page/summary/';
const DESTINATIONS_PER_DAY = 5;
const NATIONAL_OFFBEAT_FALLBACK = [
    'Majuli', 'Spiti Valley', 'Chettinad', 'Gokarna, Karnataka', 'Bishnupur, West Bengal',
    'Diu', 'Chikmagalur', 'Ziro Valley', 'Bundi', 'Chopta',
];
// Round 146 — the user's own follow-up: "modify Destination of the Day
// considering the area by geo location, give me lucrative off-beat
// locations." This card already does exactly that (round 140: several
// picks a day, genuinely off-the-beaten-path, scoped to the passenger's
// own current state) — so this round doesn't change the architecture,
// only widens the raw material: every state list that had fewer than 4
// entries got 1-3 more genuine off-beat picks (so a passenger who opens
// the card daily sees fresh variety for longer before names repeat), and
// three union territories with no entries at all (Chandigarh, Lakshadweep,
// Dadra and Nagar Haveli and Daman and Diu) were added.
const STATE_OFFBEAT_DESTINATIONS = [
    'West Bengal' => ['Bishnupur, West Bengal', 'Jhargram', 'Mukutmanipur', 'Bakkhali', 'Gorumara National Park', 'Purulia district'],
    'Sikkim' => ['Yumthang Valley', 'Zuluk', 'Lachung', 'Ravangla', 'Pelling'],
    'Maharashtra' => ['Lonar Lake', 'Chikhaldara', 'Tarkarli', 'Harishchandragad', 'Panhala'],
    'Karnataka' => ['Chikmagalur', 'Jog Falls', 'Badami', 'Gokarna, Karnataka', 'Sakleshpur'],
    'Kerala' => ['Wayanad', 'Vagamon', 'Bekal', 'Athirappilly Falls', 'Silent Valley National Park'],
    'Tamil Nadu' => ['Yercaud', 'Chettinad', 'Hogenakkal Falls', 'Point Calimere', 'Kolli Hills'],
    'Rajasthan' => ['Bundi', 'Alwar', 'Nagaur', 'Ranakpur', 'Mandawa'],
    'Himachal Pradesh' => ['Spiti Valley', 'Kasol', 'Chitkul', 'Tirthan Valley', 'Bir, Himachal Pradesh'],
    'Uttarakhand' => ['Chopta', 'Munsyari', 'Kausani', 'Binsar', 'Valley of Flowers National Park'],
    'Uttar Pradesh' => ['Chitrakoot', 'Sarnath', 'Bithoor', 'Jhansi', 'Kalinjar Fort'],
    'Gujarat' => ['Diu', 'Champaner-Pavagadh Archaeological Park', 'Gir Forest National Park', 'Modhera Sun Temple', 'Poshina'],
    'Madhya Pradesh' => ['Orchha', 'Mandu', 'Pachmarhi', 'Bandhavgarh National Park', 'Chanderi'],
    'Odisha' => ['Chilika Lake', 'Gopalpur-on-Sea', 'Similipal National Park', 'Ratnagiri, Odisha', 'Daringbadi'],
    'Assam' => ['Majuli', 'Sivasagar', 'Manas National Park', 'Hajo', 'Jatinga'],
    'Meghalaya' => ['Mawlynnong', 'Dawki', 'Jowai', 'Nongriat', 'Krang Suri Falls'],
    'Goa' => ['Divar', 'Chorao', 'Cotigao Wildlife Sanctuary', 'Arambol', 'Tambdi Surla'],
    'Punjab' => ['Anandpur Sahib', 'Patiala', 'Kapurthala', 'Fatehgarh Sahib', 'Ropar'],
    'Andhra Pradesh' => ['Araku Valley', 'Lepakshi', 'Horsley Hills', 'Papikonda National Park'],
    'Telangana' => ['Warangal', 'Nagarjunakonda', 'Bhongir Fort', 'Laknavaram Lake'],
    'Ladakh' => ['Nubra Valley', 'Turtuk', 'Zanskar', 'Tso Moriri'],
    'Jammu and Kashmir' => ['Pahalgam', 'Gulmarg', 'Yusmarg', 'Aru Valley'],
    'Bihar' => ['Rajgir', 'Nalanda', 'Vaishali (ancient city)', 'Munger'],
    'Chhattisgarh' => ['Chitrakote Falls', 'Bastar district', 'Kanger Valley National Park', 'Sirpur, Chhattisgarh'],
    'Jharkhand' => ['Netarhat', 'Betla National Park', 'Parasnath', 'Patratu Valley'],
    'Delhi' => ['Hauz Khas Village', 'Mehrauli Archaeological Park', 'Nizamuddin Dargah', 'Yamuna Biodiversity Park'],
    'Haryana' => ['Kurukshetra', 'Sultanpur National Park', 'Damdama Lake', 'Morni Hills'],
    'Tripura' => ['Unakoti', 'Neermahal', 'Jampui Hills'],
    'Manipur' => ['Loktak Lake', 'Kangla Fort', 'Ukhrul'],
    'Nagaland' => ['Dzükou Valley', 'Kohima', 'Khonoma'],
    'Mizoram' => ['Reiek', 'Vantawng Falls', 'Phawngpui'],
    'Arunachal Pradesh' => ['Ziro Valley', 'Tawang', 'Mechuka'],
    'Andaman and Nicobar Islands' => ['Neil Island', 'Havelock Island', 'Baratang Island'],
    'Puducherry' => ['Auroville', 'Chunnambar', 'Yanam'],
    'Chandigarh' => ['Pinjore Gardens', 'Sukhna Wildlife Sanctuary'],
    'Lakshadweep' => ['Agatti Island', 'Kavaratti', 'Bangaram Island'],
    'Dadra and Nagar Haveli and Daman and Diu' => ['Silvassa', 'Dudhni Lake'],
];

// Same shape as epapersForRegion() above: a state's own curated list
// comes first, then the national fallback pads it out (deduped) for a
// short list or fills the whole pool for a state with no entries at all.
function offbeatCandidatesForState($stateName) {
    $own = ($stateName && isset(STATE_OFFBEAT_DESTINATIONS[$stateName])) ? STATE_OFFBEAT_DESTINATIONS[$stateName] : [];
    $padding = array_values(array_diff(NATIONAL_OFFBEAT_FALLBACK, $own));
    return array_merge($own, $padding);
}

function wikipediaSummaryGet($title) {
    $url = WIKIPEDIA_SUMMARY_BASE_URL . rawurlencode(str_replace(' ', '_', $title));
    return httpGetJson($url, 8, NOMINATIM_USER_AGENT);
}

function wikipediaShapeDestination($title, $data) {
    return [
        'title' => strip_tags((string)($data['displaytitle'] ?? $data['title'] ?? $title)),
        'tagline' => !empty($data['description']) ? (string)$data['description'] : null,
        'extract' => trim((string)($data['extract'] ?? '')),
        'image_url' => $data['thumbnail']['source'] ?? ($data['originalimage']['source'] ?? null),
        'source_url' => $data['content_urls']['desktop']['page']
            ?? ('https://en.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title))),
    ];
}

// Picks up to DESTINATIONS_PER_DAY destinations for $date+$stateName from
// that state's own candidate pool (see offbeatCandidatesForState() above),
// using the exact same mt_srand()+shuffle() date-seeded trick
// generateDailySudoku()/fetchDailyRecipesFromMealDb() already use — seeded
// by date AND state now, so two different states don't happen to shuffle
// identically, but still deterministic enough that two requests racing to
// generate the same date+state's first list land on the same picks. A
// genuine fetch failure (Wikipedia unreachable) stops immediately rather
// than retrying every other title with the same timeout — the rest of the
// list would fail identically, so there's no point paying for a dozen more
// timeouts on a request that isn't going anywhere; whatever's already been
// collected (possibly nothing) is returned as-is. A single bad title
// (renamed page, disambiguation, empty extract) is a data problem, not a
// network one, so that case just tries the next title — the attempt cap
// (twice the daily count, floor of 10) keeps a candidate pool with several
// stale entries from cascading into dozens of live calls on one request.
function fetchDailyDestinationsFromWikipedia($date, $stateName) {
    $titles = offbeatCandidatesForState($stateName);
    mt_srand(crc32($date . '_' . $stateName));
    shuffle($titles);
    mt_srand();
    $results = [];
    $attempts = 0;
    $maxAttempts = max(DESTINATIONS_PER_DAY * 2, 10);
    foreach ($titles as $title) {
        if (count($results) >= DESTINATIONS_PER_DAY || $attempts >= $maxAttempts) break;
        $data = wikipediaSummaryGet($title);
        $attempts++;
        if ($data === null) break; // genuine network failure — stop, don't burn through the rest
        if (!empty($data['extract']) && ($data['type'] ?? '') !== 'disambiguation') {
            $results[] = wikipediaShapeDestination($title, $data);
        }
    }
    return $results;
}

// Reads today's cached list for this state, fetching and caching it (via
// Wikipedia) on first request for that date+state pair. Returns an empty
// array — never throws — if Wikipedia couldn't be reached at all, or
// every attempted title came back unusable, on that first request;
// nothing gets cached in that case, so the very next request for that
// date+state simply tries again rather than caching a permanent "nothing
// today."
function getOrCreateDailyDestinations($pdo, $date, $stateName) {
    $stmt = $pdo->prepare('SELECT destinations_json FROM daily_destinations WHERE destination_date = ? AND state_key = ?');
    $stmt->execute([$date, $stateName]);
    $row = $stmt->fetch();
    if ($row) return json_decode($row['destinations_json'], true);

    $destinations = fetchDailyDestinationsFromWikipedia($date, $stateName);
    if (empty($destinations)) return [];
    try {
        $pdo->prepare('INSERT INTO daily_destinations (destination_date, state_key, destinations_json, fetched_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE destinations_json = VALUES(destinations_json)')
            ->execute([$date, $stateName, json_encode($destinations)]);
    } catch (\Throwable $e) {
        // Two requests racing to generate the same date+state's first list
        // — whichever lost the INSERT just shows the one it already
        // fetched itself; both are the same picks anyway per the
        // deterministic shuffle above, so nothing is actually inconsistent.
    }
    return $destinations;
}

// ---------- Trending Reels (round 147, language/geo redesign same round) ----------
// The user's own words: "can you add some daily based trending reels in a
// new subfolder of More for you," then, once it was live, a follow-up:
// "this youtube reels will not show any adult content . and content with
// regional language(as per geo location) and Hindi and English language
// content only which is popular." Pulled from the YouTube Data API v3 —
// unlike Open-Meteo/Wikipedia/TheMealDB, YouTube's API needs a
// self-obtained free API key (see youtube_config.php.example for the
// sign-up steps), same situation Entertainment's TMDB integration is
// already in — so this whole feature simply does nothing (my_reels_today
// returns an empty list, refresh_reels replies "not configured") until
// that one-time setup is done, the exact same "safe by default, not
// silently broken" shape movies_config.php/cron_config.php's own
// placeholders already use.
//
// The language/geo follow-up changed the architecture from "one shared
// cache, same for everyone" (this feature's first version, and still how
// Entertainment works) into a hybrid: refresh_reels still runs once a day
// off an external scheduler and does all the actual API calls (exactly
// like Entertainment/the first version — a passenger's own dashboard load
// never talks to YouTube directly), but now caches one bucket PER
// LANGUAGE rather than one flat list, and my_reels_today resolves the
// passenger's own state from their live location (the same
// resolveNewsRegion() GPS→state resolution Recipes/Destinations/News
// already share, defaulting to West Bengal with no live fix) and picks
// that state's own regional language's bucket first, filling out the rest
// of the count from Hindi then English — the same "own region first,
// broader fallback after" shape Recipes' own/national-padding tiers
// already use, just keyed by language instead of dish name.
//
// "No adult content": YouTube's own community guidelines already keep
// genuinely explicit material off the platform entirely, but this
// feature's actual, checkable control is safeSearch=strict on every
// search call below, plus a defense-in-depth skip of anything YouTube
// itself has flagged age-restricted (contentDetails.contentRating.
// ytRating === 'ytAgeRestricted') — search.list is the only endpoint that
// supports safeSearch at all, which is one of the two reasons this
// redesign moved off the "first version, second draft" mostPopular chart
// (videos.list has no safeSearch, no relevanceLanguage, no way to ask for
// a specific language at all — only a whole-country regionCode).
//
// "Reels" originally meant short-form vertical video only, which
// YouTube's Data API has no dedicated "Shorts chart" endpoint for — a
// duration check (iso8601DurationToSeconds(), 180s cutoff) was the actual
// "keep only the short-form ones" filter; a small number of results may
// turn out to be a short-but-not-technically-a-Short clip, a disclosed
// limitation rather than a bug. Round 150 ("also add with the informative
// video also") widened this on purpose: the same duration check now also
// admits regular-length videos up to 20 minutes, tagged 'video' instead
// of 'short' (see REELS_SHORT_MAX_SECONDS/REELS_MAX_DURATION_SECONDS
// below), mixed into the same ranked-by-popularity list rather than a
// separate section — this card's name ("Trending Reels") is now a slight
// misnomer for the longer items it also carries, kept as-is since renaming
// the whole feature wasn't asked for.
//
// This is the SECOND rebuild of the fetch itself, each one correcting a
// real, disclosed limitation of the one before it:
//   1. search.list, type=video/videoDuration=short/order=viewCount/
//      regionCode=IN/publishedAfter=last 48h, deliberately no `q` term
//      (meant to "browse" rather than search) — confirmed live, against a
//      real API key, to reliably come back with zero results: that
//      endpoint isn't designed to be browsed without an actual search
//      query.
//   2. videos.list?chart=mostPopular — YouTube's real Trending chart,
//      needs no `q` term by design, fixed the zero-results problem, but
//      has no language or safeSearch parameter at all, making it
//      unusable once "regional language per geo location" and "no adult
//      content" became explicit requirements.
//   3. search.list again, but with a real, generic `q` ('shorts' — a
//      language-agnostic hashtag convention, and directly on-topic)
//      alongside relevanceLanguage/safeSearch/videoDuration — an actual
//      search rather than a browse, which is exactly the documented,
//      supported way to use this endpoint, unlike attempt 1.
//
// Round 149 follow-up — the user's own words: "as we are into Information
// technology , AI, Development , Corporate , Upcoming trends, Programming
// Language, AI Future Jobs opportunity,. Youtube reels should on that
// only." This keeps the exact same fetch/cache/language-bucket
// architecture above (still per-language buckets, still safeSearch=strict
// plus the ytAgeRestricted check, still Hindi/English filling out a
// passenger's own regional-language bucket) — the only actual change is
// what REELS_SEARCH_QUERY (below) searches FOR: a real topic query
// instead of the generic 'shorts' catch-all, so every language's bucket
// is now tech/IT/AI/programming/career content specifically, not
// "whatever's popular today regardless of subject." A disclosed
// consequence of narrowing the topic this way: several of the smaller
// regional languages, which already came back thinner than Hindi/English
// under the old generic query, will realistically come back thinner
// still (or empty on a given day) now that it's topic-specific too — the
// existing own-state-language → Hindi → English fallback in
// my_reels_today already absorbs that, unchanged, exactly as it already
// did before this follow-up.
const YOUTUBE_API_BASE_URL = 'https://www.googleapis.com/youtube/v3';
// Round 178 — "by default in a screen 20 to 30 videos will be there in a
// attractive scroll manner" (was 12).
const REELS_COUNT = 24;
// A week-wide candidate pool per language, not just the last 48h —
// several of the smaller regional-language buckets below would otherwise
// come back thin or empty most days. The once-a-day refresh, not this
// window, is what keeps "trending" actually current; a week of headroom
// just gives a smaller language enough to rank from.
const REELS_LOOKBACK_HOURS = 24 * 7;
// Round 149 — narrowed from the original generic, language-agnostic
// 'shorts' catch-all to an actual topic query covering every theme from
// this round's follow-up request (IT/technology, AI, software
// development, programming languages, corporate/career content, tech
// trends, and AI-driven future job opportunities). YouTube's search.list
// `q` parameter documents Boolean OR support via `|`, so this still costs
// exactly one search.list call per language (same quota use as before —
// see allReelsLanguageCodes()' own comment on why that matters) while
// covering every topic at once; order=viewCount then ranks whichever of
// these topics is genuinely most-watched that day to the top either way,
// same as the old query did across "any topic." Deliberately "corporate
// tech"/"tech career" rather than a bare "corporate" term — plain
// "corporate" is itself a huge, unrelated viral Shorts genre (office
// comedy/relatable-worker skits with nothing to do with IT/AI), and since
// order=viewCount ranks the whole combined OR pool by raw views, one
// wildly-viral unrelated "corporate" clip could otherwise crowd out the
// genuinely tech-relevant results this follow-up actually asked for.
const REELS_SEARCH_QUERY = 'information technology|artificial intelligence|AI|software development|programming languages|corporate tech|tech career|tech trends|AI jobs';

// Round 178 follow-up — the user's own words: "reels will be related to
// knowledge based podcast, motivation podcast like sandeep maheswari,
// khan sir etc and also new bengali, hindi, movie trailers should be
// added." Rather than folding more terms into REELS_SEARCH_QUERY's own
// single OR query (which round 149's own comment already flagged as
// risky — one viral, unrelated term can crowd out the rest once
// order=viewCount ranks the whole combined pool by raw views, and a
// movie trailer or a motivational clip can each rack up far bigger view
// counts than a tech explainer), this keeps round 149's tech query
// exactly as-is and adds two more independent categories, each with its
// own search.list call per language — fetchTrendingReelsByLanguage()
// below now balances the three evenly (round-robin, not a flat
// view-count sort) rather than letting one crowd the others out. Video
// IDs, not channel IDs: several different YouTube channels use "Sandeep
// Maheshwari"/"Khan Sir"/"Khan GS Research Centre" in their name (this
// round's research turned up at least half a dozen candidates for each,
// with no single obviously-official one confirmable from search results
// alone), so this deliberately searches BY NAME via the same relevance-
// ranked search.list this feature already uses everywhere else, rather
// than risking hardcoding the wrong channel ID.
const REELS_CATEGORIES = [
    'tech' => REELS_SEARCH_QUERY,
    'knowledge' => 'Sandeep Maheshwari|Khan Sir|Khan GS Research Centre|motivational speech India|success mindset advice|life lessons India|self improvement tips|inspirational speech Hindi',
    'trailers' => 'official trailer|Bollywood movie trailer|Bengali movie trailer|Hindi movie trailer|Tollywood Bengali film trailer|new movie trailer',
];
const REELS_CATEGORY_LABELS = [
    'tech' => 'Tech & AI',
    'knowledge' => 'Knowledge & Motivation',
    'trailers' => 'Movie Trailers',
];

// Round 150 follow-up — the user's own words: "also add with the
// informative video also." Asked to clarify what should change: the user
// picked BOTH "add longer tutorial/explainer videos too" AND "add more
// detail per card" (a description snippet), mixed into the same feed
// rather than a separate section, each card tagged Short vs Video. Before
// this round, `videoDuration=short` was passed straight to search.list and
// REELS_SHORT_MAX_SECONDS below was the ONLY accept/reject line (reject
// anything longer). Now search.list is called with no videoDuration
// filter at all (any length comes back as a candidate), and two separate
// thresholds do the actual classification after enrichment: a video at or
// under REELS_SHORT_MAX_SECONDS is tagged 'short' (unchanged definition —
// this is still the same cutoff a "Reel"/Short always used), anything
// longer, up to REELS_MAX_DURATION_SECONDS, is tagged 'video' (the new
// "informative video" tier), and anything past THAT is still rejected
// exactly like the old design rejected everything past 180s — a
// disclosed line drawn to keep out full-length lectures/multi-hour live
// streams while still admitting genuine tutorial/explainer-length content,
// same "honest simplification" spirit as this feature's other
// disclosed approximations.
const REELS_SHORT_MAX_SECONDS = 180;
const REELS_MAX_DURATION_SECONDS = 1200; // 20 minutes — the new upper bound for "informative video"

// Round 147 (language/geo redesign) — maps each state/UT to its dominant
// regional language's ISO 639-1 code + a display label, driving Trending
// Reels' "regional language per geo location" tier. Reuses STATE_EPAPERS'
// own per-state language codes where that map already has one (so this
// app's regional-news and regional-reels features agree on what counts as
// "West Bengal's language," etc.) and fills in the rest. Not every
// state/UT has one obvious regional language with real YouTube
// relevanceLanguage support (several smaller north-eastern states, in
// particular) — those pragmatically fall back to Hindi or English rather
// than guess at an unsupported code, a disclosed simplification in the
// same spirit as this app's other per-state maps (STATE_SIGNATURE_DISHES,
// STATE_OFFBEAT_DESTINATIONS).
const STATE_LANGUAGE_CODE = [
    'West Bengal' => ['bn', 'Bengali'],
    'Tripura' => ['bn', 'Bengali'],
    'Maharashtra' => ['mr', 'Marathi'],
    'Tamil Nadu' => ['ta', 'Tamil'],
    'Puducherry' => ['ta', 'Tamil'],
    'Karnataka' => ['kn', 'Kannada'],
    'Kerala' => ['ml', 'Malayalam'],
    'Lakshadweep' => ['ml', 'Malayalam'],
    'Andhra Pradesh' => ['te', 'Telugu'],
    'Telangana' => ['te', 'Telugu'],
    'Gujarat' => ['gu', 'Gujarati'],
    'Dadra and Nagar Haveli and Daman and Diu' => ['gu', 'Gujarati'],
    'Punjab' => ['pa', 'Punjabi'],
    'Odisha' => ['or', 'Odia'],
    'Assam' => ['as', 'Assamese'],
    'Jammu and Kashmir' => ['ur', 'Urdu'],
    'Sikkim' => ['ne', 'Nepali'],
    'Goa' => ['kok', 'Konkani'],
    // Hindi-belt states/UTs — Hindi doubles as "the regional language"
    // here, since there's no separate widely-YouTube-targetable one.
    'Delhi' => ['hi', 'Hindi'],
    'Uttar Pradesh' => ['hi', 'Hindi'],
    'Bihar' => ['hi', 'Hindi'],
    'Madhya Pradesh' => ['hi', 'Hindi'],
    'Chhattisgarh' => ['hi', 'Hindi'],
    'Jharkhand' => ['hi', 'Hindi'],
    'Haryana' => ['hi', 'Hindi'],
    'Himachal Pradesh' => ['hi', 'Hindi'],
    'Uttarakhand' => ['hi', 'Hindi'],
    'Rajasthan' => ['hi', 'Hindi'],
    'Chandigarh' => ['hi', 'Hindi'],
    'Andaman and Nicobar Islands' => ['hi', 'Hindi'],
    // No clean, widely-supported regional code — pragmatic English default.
    'Arunachal Pradesh' => ['en', 'English'],
    'Manipur' => ['en', 'English'],
    'Meghalaya' => ['en', 'English'],
    'Mizoram' => ['en', 'English'],
    'Nagaland' => ['en', 'English'],
    'Ladakh' => ['en', 'English'],
];
const LANGUAGE_LABELS = [
    'hi' => 'Hindi', 'en' => 'English', 'bn' => 'Bengali', 'mr' => 'Marathi',
    'ta' => 'Tamil', 'kn' => 'Kannada', 'ml' => 'Malayalam', 'te' => 'Telugu',
    'gu' => 'Gujarati', 'pa' => 'Punjabi', 'or' => 'Odia', 'as' => 'Assamese',
    'ur' => 'Urdu', 'ne' => 'Nepali', 'kok' => 'Konkani',
];
function reelsLanguageForState($stateName) {
    return STATE_LANGUAGE_CODE[$stateName] ?? ['hi', 'Hindi'];
}
// Every unique language Trending Reels will ever need a bucket for: Hindi
// and English always (the user's own explicit ask), plus every distinct
// regional code in STATE_LANGUAGE_CODE — so one daily refresh covers
// every passenger's own state at once rather than fetching per visitor.
// Cheap to cover all of them: each language costs one 100-unit
// search.list call, so even this full list plus one shared enrichment
// call stays well under YouTube's free 10,000-unit/day quota.
function allReelsLanguageCodes() {
    $codes = ['hi', 'en'];
    foreach (STATE_LANGUAGE_CODE as $pair) {
        if (!in_array($pair[0], $codes, true)) $codes[] = $pair[0];
    }
    return $codes;
}

function youtubeGet($path, $params, $apiKey) {
    $params['key'] = $apiKey;
    return httpGetJson(YOUTUBE_API_BASE_URL . $path . '?' . http_build_query($params), 8);
}

// Formats a raw view count into the same short form YouTube's own UI
// uses ("1.2M views", "48K views") — a bare seven-digit number reads as
// noise on a small card, and passengers are used to seeing it this way.
function formatViewCount($count) {
    $count = (int)$count;
    if ($count >= 1000000) return round($count / 1000000, 1) . 'M views';
    if ($count >= 1000) return round($count / 1000, 1) . 'K views';
    return $count . ' views';
}

// ISO 8601 duration (YouTube's contentDetails.duration, e.g. "PT47S",
// "PT1M30S") into whole seconds — this is fetchTrendingReelsByLanguage()'s
// actual "is this genuinely short-form" filter.
function iso8601DurationToSeconds($duration) {
    if (!preg_match('/^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', (string)$duration, $m)) return null;
    $h = isset($m[1]) ? (int)$m[1] : 0;
    $min = isset($m[2]) ? (int)$m[2] : 0;
    $s = isset($m[3]) ? (int)$m[3] : 0;
    return $h * 3600 + $min * 60 + $s;
}

// One language's candidate videos, ranked by view count. Uses search.list
// — the only YouTube Data API v3 endpoint that supports relevanceLanguage,
// safeSearch, and videoDuration together (see this section's own top
// comment for why videos.list's mostPopular chart, this feature's
// previous design, can't do any of the three). Passes a real, generic `q`
// (see REELS_SEARCH_QUERY's own comment) — attempt 1's mistake was
// searching with none at all. Round 150 ("also add with the informative
// video also") dropped the `videoDuration => 'short'` filter that used to
// sit here — candidates of ANY length now come back, and it's
// fetchTrendingReelsByLanguage()'s own duration check below (against
// REELS_SHORT_MAX_SECONDS/REELS_MAX_DURATION_SECONDS) that actually
// classifies and caps them, the same "search broad, filter precisely
// after enrichment" split this function already used for safeSearch's
// defense-in-depth check. Returns a video-id list (may be empty — a
// smaller regional language can genuinely have nothing matching all these
// filters on a given day) or null on a genuine network/API failure.
function youtubeSearchReelCandidates($apiKey, $langCode, $query) {
    $publishedAfter = gmdate('Y-m-d\TH:i:s\Z', time() - REELS_LOOKBACK_HOURS * 3600);
    $search = youtubeGet('/search', [
        'part' => 'snippet',
        'type' => 'video',
        'q' => $query,
        'order' => 'viewCount',
        'regionCode' => 'IN',
        'relevanceLanguage' => $langCode,
        'safeSearch' => 'strict',
        'publishedAfter' => $publishedAfter,
        'maxResults' => 25,
    ], $apiKey);
    if ($search === null) return null;
    $ids = [];
    foreach (($search['items'] ?? []) as $item) {
        $id = $item['id']['videoId'] ?? null;
        if ($id) $ids[] = $id;
    }
    return $ids;
}

// Loosely checks a video's own declared language (when it bothered to set
// one) against the language its search came from — relevanceLanguage is
// a ranking bias, not a hard filter, so a search for one language can
// still surface a highly-relevant result in another. A video with no
// defaultAudioLanguage/defaultLanguage at all (common — many creators
// never set this) is NOT excluded for lacking it; this only rejects a
// confident, declared mismatch.
function reelLanguageLooksRight($snippet, $langCode) {
    $declared = $snippet['defaultAudioLanguage'] ?? $snippet['defaultLanguage'] ?? null;
    if ($declared === null) return true;
    return strtolower(substr((string)$declared, 0, 2)) === $langCode;
}

// Round 150 ("also add with the informative video also") — a video's raw
// snippet.description is often messy for exactly the "informative video"
// case this round is aimed at (multi-line timestamp lists, link dumps,
// hashtag walls at the end), so this keeps only the first real line of
// actual prose and caps it to a card-sized length rather than dumping the
// whole thing under every title. Collapses all whitespace/newlines to
// single spaces first (so a timestamp-list video doesn't just show its
// first "00:00 Intro" line), then truncates on a word boundary with an
// ellipsis — never mid-word.
function reelDescriptionSnippet($description) {
    $flat = trim(preg_replace('/\s+/', ' ', (string)$description));
    if ($flat === '') return '';
    $maxLen = 140;
    if (mb_strlen($flat) <= $maxLen) return $flat;
    $cut = mb_substr($flat, 0, $maxLen);
    $lastSpace = mb_strrpos($cut, ' ');
    if ($lastSpace !== false && $lastSpace >= 40) $cut = mb_substr($cut, 0, $lastSpace);
    return rtrim($cut) . '…';
}

// Refreshes every language bucket Trending Reels needs in one run: one
// search.list call per unique language PER CATEGORY (round 178 — see
// REELS_CATEGORIES' own comment for why this is three separate calls
// rather than one combined query), then a single shared videos.list pass
// enriches every candidate video found across all of them at once
// (batched by id, the same pattern Entertainment's own TMDB enrichment
// already uses), rather than re-fetching statistics/duration per
// language/category. Returns [$langCode => [...items, balanced across
// categories, capped at REELS_COUNT]] — or null only if every single
// call failed outright (a genuine total connectivity/API failure). A
// language/category combination whose search succeeded but simply found
// nothing (a real, everyday outcome for a smaller regional language,
// especially combined with safeSearch=strict) contributes nothing rather
// than failing the whole refresh — the same distinction every other
// geo-scoped card in this app already draws between "the API works but
// found nothing" and "the API call itself failed."
function fetchTrendingReelsByLanguage($apiKey, array $langCodes) {
    $ownerLanguage = [];
    $ownerCategory = [];
    $anySucceeded = false;
    foreach ($langCodes as $lang) {
        foreach (REELS_CATEGORIES as $category => $query) {
            $ids = youtubeSearchReelCandidates($apiKey, $lang, $query);
            if ($ids === null) continue; // this one language+category call failed — skip it, not a total failure
            $anySucceeded = true;
            foreach ($ids as $id) {
                // First language+category to surface a video "owns" it —
                // same convention the old single-query version used for
                // language alone, just extended to category too.
                if (!isset($ownerLanguage[$id])) { $ownerLanguage[$id] = $lang; $ownerCategory[$id] = $category; }
            }
        }
    }
    if (!$anySucceeded) return null; // every call failed — a genuine total failure

    $byLanguage = array_fill_keys($langCodes, []);
    $allIds = array_keys($ownerLanguage);
    if (empty($allIds)) return $byLanguage; // every search succeeded but found literally nothing — rare, but a real "found nothing," not a failure

    // videos.list allows up to 50 ids per call; with up to ~15 languages
    // × 3 categories × up to 25 candidates each, this comfortably exceeds
    // that — chunk defensively.
    foreach (array_chunk($allIds, 50) as $chunk) {
        $details = youtubeGet('/videos', [
            'part' => 'snippet,statistics,contentDetails',
            'id' => implode(',', $chunk),
        ], $apiKey);
        if ($details === null) continue; // this chunk's enrichment failed — those videos are simply left out, the rest of the refresh still proceeds
        foreach (($details['items'] ?? []) as $v) {
            $id = (string)($v['id'] ?? '');
            $lang = $ownerLanguage[$id] ?? null;
            if ($lang === null) continue;
            // Round 150 — was a single "reject anything over 180s" line;
            // now a video up to REELS_MAX_DURATION_SECONDS is kept and
            // tagged by which tier it falls in, rather than only ever
            // accepting Shorts. See this section's own REELS_SHORT_MAX_
            // SECONDS/REELS_MAX_DURATION_SECONDS comment for why 20
            // minutes is where "informative video" stops and gets
            // excluded (full lectures/live streams).
            $durationSeconds = iso8601DurationToSeconds($v['contentDetails']['duration'] ?? '');
            if ($durationSeconds === null || $durationSeconds > REELS_MAX_DURATION_SECONDS) continue;
            $videoType = $durationSeconds <= REELS_SHORT_MAX_SECONDS ? 'short' : 'video';
            // "No adult content" defense-in-depth — see this section's
            // own top comment; safeSearch=strict above is the primary
            // control, this is a second check against anything YouTube
            // itself has already flagged.
            $ytRating = $v['contentDetails']['contentRating']['ytRating'] ?? null;
            if ($ytRating === 'ytAgeRestricted') continue;
            if (!reelLanguageLooksRight($v['snippet'] ?? [], $lang)) continue;
            $viewCount = (int)($v['statistics']['viewCount'] ?? 0);
            $byLanguage[$lang][] = [
                'video_id' => $id,
                'title' => (string)($v['snippet']['title'] ?? ''),
                'channel_title' => (string)($v['snippet']['channelTitle'] ?? ''),
                // Round 150 — the description snippet backing each card's
                // new "more detail" line (see reelDescriptionSnippet()'s
                // own comment for why it's cleaned up first).
                'description' => reelDescriptionSnippet($v['snippet']['description'] ?? ''),
                'thumbnail_url' => $v['snippet']['thumbnails']['high']['url']
                    ?? $v['snippet']['thumbnails']['medium']['url']
                    ?? $v['snippet']['thumbnails']['default']['url']
                    ?? null,
                'view_count' => $viewCount,
                'view_count_label' => formatViewCount($viewCount),
                'published_at' => (string)($v['snippet']['publishedAt'] ?? ''),
                'watch_url' => 'https://www.youtube.com/watch?v=' . rawurlencode($id),
                'language' => $lang,
                // Round 150 — 'short' or 'video', drives the Short/Video
                // badge dashboard.html renders on each card.
                'video_type' => $videoType,
                // Round 178 — which of REELS_CATEGORIES this came from;
                // drives the Tech/Knowledge/Trailer badge on each card.
                'category' => $ownerCategory[$id] ?? array_key_first(REELS_CATEGORIES),
                'category_label' => REELS_CATEGORY_LABELS[$ownerCategory[$id] ?? ''] ?? 'Trending',
            ];
        }
    }
    // Round 178 — balance the three categories within each language
    // bucket instead of one flat view-count sort, which would let
    // whichever category YouTube simply has the most raw views for
    // (movie trailers routinely dwarf a tech explainer's view count)
    // crowd the other two out of the list entirely — the same
    // deliberately-balanced-not-just-ranked reasoning this feature's own
    // language tiering (own state's language, then Hindi, then English)
    // and Recipes' own/national-padding tiers already use, just applied
    // to category instead of language/dish. Each category is still
    // internally ranked by view count — only the MIX across categories
    // is forced even, via a round-robin merge.
    $categoryKeys = array_keys(REELS_CATEGORIES);
    $perCategory = (int)ceil(REELS_COUNT / count($categoryKeys));
    foreach ($byLanguage as $lang => $items) {
        $byCategory = array_fill_keys($categoryKeys, []);
        foreach ($items as $item) {
            $cat = in_array($item['category'], $categoryKeys, true) ? $item['category'] : $categoryKeys[0];
            $byCategory[$cat][] = $item;
        }
        foreach ($byCategory as $cat => $catItems) {
            usort($catItems, fn($a, $b) => $b['view_count'] <=> $a['view_count']);
            $byCategory[$cat] = array_slice($catItems, 0, $perCategory);
        }
        $merged = [];
        $maxPerCat = $perCategory;
        for ($i = 0; $i < $maxPerCat; $i++) {
            foreach ($categoryKeys as $cat) {
                if (isset($byCategory[$cat][$i])) $merged[] = $byCategory[$cat][$i];
            }
        }
        $byLanguage[$lang] = array_slice($merged, 0, REELS_COUNT);
    }
    return $byLanguage;
}

// ---------- Trending Songs (round 169, redesigned round 170) ----------
// The user's own words (round 169): "can you add free songs api to add in
// more for you." Pulled from Apple's own free Search API — no signup, no
// API key, nothing to configure — which is what keeps this feature as
// simple as Recipe/Destination of the Day (fetch once per date, cache,
// everyone reads the same cached row) rather than needing Entertainment/
// Reels' cron-refresh-plus-config-file shape the way a key-gated service
// (TMDB, YouTube) does.
//
// Round 170 — two follow-up requests, bundled into one redesign: "I need
// to search for songs to play and the default long playlist will be
// bengali and hindi romantic movie songs." This replaced round 169's
// original approach entirely:
//   - round 169 pulled a generic India "most-played" chart (a same-for-
//     everyone Top 20, whatever's popular this week — chart genre unknown/
//     unfiltered) from Apple's chart-feed endpoint (rss.marketingtools.
//     apple.com) plus a separate itunes.apple.com/lookup call to enrich
//     each with a preview URL, since the chart feed alone has no audio.
//   - round 170's default is no longer "trending" at all — it's a
//     specifically Bengali-and-Hindi, specifically romantic-movie-song
//     playlist, and there's no chart/filter endpoint for "romantic songs
//     from Bengali/Hindi movies" the way there's no "off-beat destinations
//     near this state" endpoint either — so this uses the exact same
//     answer Destination of the Day already settled on: a hand-curated
//     list (this time of well-known romantic Bengali and Hindi films,
//     BENGALI_ROMANTIC_MOVIES/HINDI_ROMANTIC_MOVIES below) IS the
//     relevance filter, searched one movie at a time via Apple's Search
//     API (which conveniently returns previewUrl directly per result, so
//     the old separate lookup-enrichment call is gone — one call per movie
//     now does the whole job).
// Same admin "preview it, then publish it" gate and same fetch-once-per-
// date-then-cache shape as before (see getOrCreateDailySongs() below,
// unchanged) — only what gets fetched on a cache miss changed.
//
// Apple's own Search API terms require a preview to be streamed only
// (never downloaded/cached/synced) and shown only alongside something
// that links back to the real store page — every song-card in
// dashboard.html does both: the <audio> tag streams straight from Apple's
// own URL rather than this server proxying/saving it, and every card
// carries an "Open in Apple Music" link out to the track's own page.
const APPLE_MUSIC_STOREFRONT = 'in';
// Round 171 raised this to 150 for a genuinely full first pagination page
// (see SONGS_PAGE_SIZE in dashboard.html). Round 174 — "50 hindi and
// bengali popular songs which will change daily basis" — brought it back
// down to 50 on purpose: the point of the round-174 rework below
// (BENGALI_ROMANTIC_MOVIES/HINDI_ROMANTIC_MOVIES + fetchRomanticPlaylistFromApple())
// is that the playlist actually rotates day to day now, and 50 fresh songs
// a day reads as "today's list," while 150 mostly repeating songs the very
// same movies always produced didn't. One visible side effect: 50 is below
// SONGS_PAGE_SIZE (100), so the songs screen's pagination controls won't
// have a second page to show anymore — everything fits on page one.
// Round 192 — "segmentaize the songs... with Language (Hindi, Bengali,
// English)": raised from 50 to 75 now that a third language pool
// (ENGLISH_ROMANTIC_SONGS below) joins Bengali/Hindi in the daily rotation
// — keeping the old 50 would have meant English mostly crowded out
// whichever of the other two lost the interleave order that day. 75 keeps
// the same "changes day to day, doesn't overwhelm the page" feel round 174
// established, just sized for three pools instead of two.
const SONGS_PLAYLIST_TARGET = 75;
// How many songs one movie search contributes at most, before moving to
// the next movie — keeps one very song-heavy soundtrack from crowding out
// every other movie in the final playlist. Round 171 — raised from 6 to
// 10 alongside SONGS_PLAYLIST_TARGET's own increase above; this is purely
// a "how many results to ask for" parameter on the SAME single call per
// movie (see appleSearchSongs()), not an extra request, so it gives more
// raw candidates per movie without adding to fetch time at all — the
// movie list below still makes exactly one call each.
const SONGS_PER_MOVIE = 10;
// Round 192 — English entries in ENGLISH_ROMANTIC_SONGS are individual
// SONGS, not movies (Western pop isn't soundtrack-driven the way Bollywood/
// Tollywood is — there's no one film whose search reliably surfaces its
// love theme), so each search only needs a handful of results to catch
// title variants/covers/remasters of the one real target, not a whole
// soundtrack's worth like a movie search needs.
const SONGS_PER_ENGLISH_TITLE = 3;
// Live "Search any song" (round 170) caps its own result count separately
// — see 'songs_search' below — since that's a single on-demand call a
// passenger is actively waiting on, not an overnight-cached list.
const SONGS_SEARCH_MAX_RESULTS = 25;

// Round 173 — "add YouTube free API for full length songs." Apple's own
// Search API never returns more than a 30-second preview, so this is a
// second, separate lookup — given a song's name/artist, find the YouTube
// video id that plays the whole thing, searched once per song ever and
// cached forever afterward (see song_youtube_links in schema.sql). Kept
// as its own small function, same shape as appleSearchSongs(), so the
// null/empty-array-equivalent distinction is just as sharp here: null
// means a genuine network/timeout failure (the caller should NOT cache
// this as "no match," since it isn't one — just try again next time), an
// empty string means the search genuinely reached YouTube and found
// nothing suitable (safe, and worth caching, so the same song isn't
// re-searched — and re-billed against the free daily quota — every time
// it's tapped).
function youtubeSearchVideoId($query, $apiKey) {
    $url = 'https://www.googleapis.com/youtube/v3/search?' . http_build_query([
        'part' => 'snippet',
        'q' => $query,
        'type' => 'video',
        'videoCategoryId' => '10', // "Music" — keeps a generic title search from surfacing an unrelated talk/vlog upload
        'maxResults' => 1,
        'safeSearch' => 'none',
        'key' => $apiKey,
    ]);
    $data = httpGetJson($url, 8);
    if ($data === null) return null;
    if (empty($data['items'][0]['id']['videoId'])) return '';
    return (string)$data['items'][0]['id']['videoId'];
}

// Hand-picked specifically for well-known ROMANTIC songs (not just any
// song from the movie) — mixing classic Uttam Kumar–Suchitra Sen-era
// Bengali cinema (Saptapadi's "Ei Path Jodi Na Shesh Hoy" is one of
// Bengali film music's most iconic romantic duets) with newer Tollywood
// romances, so the playlist isn't all one era.
//
// Round 174 — "50 hindi and bengali popular songs which will change daily
// basis": both lists below were substantially expanded (12 -> 21 Bengali,
// 12 -> 24 Hindi) specifically so the pool is well bigger than one day's
// 50-song target, then fetchRomanticPlaylistFromApple() shuffles a copy of
// each list with a seed derived from the date being fetched before
// iterating — so a new calendar date genuinely draws a different slice of
// movies (and therefore different songs) than the day before, while a
// re-fetch for the SAME date (a cache miss regenerating it) always lands
// on the same slice, since getOrCreateDailySongs() caches per date anyway.
// The new titles were verified via web search rather than assumed from
// memory (classic Uttam Kumar–Suchitra Sen pairings, and well-known
// Bollywood romances spanning the 1950s-2020s) — same "hand-curated movie
// list IS the relevance filter" approach as round 170, just a bigger list.
// A title that turns out to have thin results on Apple's catalog simply
// contributes fewer/no songs that day and costs nothing else, exactly as
// fetchRomanticPlaylistFromApple()'s own comment already describes.
// Round 192 — "segmentaize... by 80's, 90's 2000' Latest hits popular
// songs and trending songs": each movie is now a {title, tags} pair
// instead of a bare string. 'tags' is the SAME kind of hand-curation this
// whole list already is (there's no chart API, so a human picking real
// well-known/well-loved titles IS the relevance filter — same reasoning
// as fetchRomanticPlaylistFromApple()'s own header comment) — 'popular'
// marks a genuinely major, enduringly loved hit; 'trending' marks a
// newer (roughly 2010s+) title people are still actively talking about/
// searching for right now. Neither is measured by any API — both are a
// judgment call, verified against real film/soundtrack knowledge rather
// than guessed, exactly like the movie titles themselves always were.
// Decade/"Latest Hits" tags are NOT hand-picked at all — see
// deriveSongEraTags() below, which reads them straight off Apple's own
// releaseDate per song, automatically, with zero maintenance.
const BENGALI_ROMANTIC_MOVIES = [
    ['title' => 'Saptapadi', 'tags' => ['popular']],
    ['title' => 'Harano Sur', 'tags' => []],
    ['title' => 'Deep Jwele Jai', 'tags' => []],
    ['title' => 'Shesher Kobita', 'tags' => ['popular']],
    ['title' => 'Saathi', 'tags' => []],
    ['title' => 'Chirodini Tumi Je Amar', 'tags' => ['popular', 'trending']],
    ['title' => 'Bojhena Se Bojhena', 'tags' => ['popular', 'trending']],
    ['title' => 'Praktan', 'tags' => ['popular', 'trending']],
    ['title' => 'Belaseshe', 'tags' => ['popular', 'trending']],
    ['title' => 'Shudhu Tomari Jonno', 'tags' => ['trending']],
    ['title' => 'Autograph', 'tags' => ['popular']],
    ['title' => 'Icche', 'tags' => []],
    ['title' => 'Sharey Chuattor', 'tags' => ['popular']],
    ['title' => 'Agnipariksha', 'tags' => ['popular']],
    ['title' => 'Shapmochan', 'tags' => []],
    ['title' => 'Teen Bhuboner Paare', 'tags' => ['popular']],
    ['title' => 'Amar Sangi', 'tags' => ['popular']],
    ['title' => 'Bela Shuru', 'tags' => ['trending']],
    ['title' => 'Mem Saheb', 'tags' => []],
    ['title' => 'Jiban Trishna', 'tags' => []],
    ['title' => 'Bipasha', 'tags' => []],
];
// Same idea for Hindi — a mix of Bollywood eras, all chosen specifically
// for a signature romantic song (title track or otherwise), not just any
// hit from the film.
const HINDI_ROMANTIC_MOVIES = [
    ['title' => 'Aashiqui 2', 'tags' => ['popular', 'trending']],
    ['title' => 'Jab We Met', 'tags' => ['popular']],
    ['title' => 'Rockstar', 'tags' => ['popular']],
    ['title' => 'Yeh Jawaani Hai Deewani', 'tags' => ['popular', 'trending']],
    ['title' => 'Barfi', 'tags' => ['popular']],
    ['title' => 'Kal Ho Naa Ho', 'tags' => ['popular']],
    ['title' => 'Veer-Zaara', 'tags' => ['popular']],
    ['title' => 'Tamasha', 'tags' => []],
    ['title' => 'Ae Dil Hai Mushkil', 'tags' => ['popular', 'trending']],
    ['title' => 'Kabir Singh', 'tags' => ['popular', 'trending']],
    ['title' => 'Shershaah', 'tags' => ['popular', 'trending']],
    ['title' => 'Sanam Teri Kasam', 'tags' => ['popular']],
    ['title' => 'Hum Dono', 'tags' => []],
    ['title' => 'Chandni', 'tags' => ['popular']],
    ['title' => 'Silsila', 'tags' => ['popular']],
    ['title' => 'Dilwale Dulhania Le Jayenge', 'tags' => ['popular']],
    ['title' => 'Maine Pyar Kiya', 'tags' => ['popular']],
    ['title' => 'Hum Dil De Chuke Sanam', 'tags' => ['popular']],
    ['title' => 'Devdas', 'tags' => ['popular']],
    ['title' => 'Guide', 'tags' => []],
    ['title' => 'Kabhi Kabhie', 'tags' => ['popular']],
    ['title' => 'Lamhe', 'tags' => []],
    ['title' => 'Kuch Kuch Hota Hai', 'tags' => ['popular']],
    ['title' => 'Kabhi Khushi Kabhie Gham', 'tags' => ['popular']],
];
// Round 192 — the new third "For You" language, per the user's explicit
// ask ("Language (like Hindi, Bengali, English)") — English previously had
// zero presence in the default playlist at all. Unlike Bollywood/
// Tollywood, Western pop isn't soundtrack-driven — there's no single movie
// whose search reliably surfaces its love theme — so this list is built at
// the SONG level (title + performing artist, searched by name) rather than
// the movie level the two lists above use. Spans five decades of
// well-known romantic/love songs; the classics are long-established
// knowledge, and the newest entries (2024-2025) were verified via web
// search (a wedding/chart-song roundup current as of this round) rather
// than assumed from memory, so "Latest Hits"/"Trending" has genuinely
// current material instead of stale picks.
const ENGLISH_ROMANTIC_SONGS = [
    ['title' => "Can't Help Falling in Love Elvis Presley", 'tags' => ['popular']],
    ['title' => 'Unchained Melody Righteous Brothers', 'tags' => ['popular']],
    ['title' => 'Endless Love Lionel Richie Diana Ross', 'tags' => ['popular']],
    ['title' => 'Wonderful Tonight Eric Clapton', 'tags' => ['popular']],
    ['title' => 'At Last Etta James', 'tags' => ['popular']],
    ['title' => 'I Will Always Love You Whitney Houston', 'tags' => ['popular']],
    ['title' => 'My Heart Will Go On Celine Dion', 'tags' => ['popular']],
    ['title' => 'Because You Loved Me Celine Dion', 'tags' => []],
    ['title' => 'Right Here Waiting Richard Marx', 'tags' => []],
    ['title' => 'Faithfully Journey', 'tags' => []],
    ['title' => 'Truly Madly Deeply Savage Garden', 'tags' => ['popular']],
    ['title' => 'Kiss From a Rose Seal', 'tags' => []],
    ['title' => 'Un-break My Heart Toni Braxton', 'tags' => []],
    ['title' => 'A Thousand Years Christina Perri', 'tags' => ['popular']],
    ['title' => 'Love Story Taylor Swift', 'tags' => ['popular']],
    ['title' => 'Just the Way You Are Bruno Mars', 'tags' => ['popular']],
    ['title' => 'When I Was Your Man Bruno Mars', 'tags' => []],
    ['title' => 'Thinking Out Loud Ed Sheeran', 'tags' => ['popular']],
    ['title' => 'Perfect Ed Sheeran', 'tags' => ['popular']],
    ['title' => 'Photograph Ed Sheeran', 'tags' => []],
    ['title' => 'All of Me John Legend', 'tags' => ['popular']],
    ['title' => 'Stay With Me Sam Smith', 'tags' => []],
    ['title' => 'Someone Like You Adele', 'tags' => ['popular']],
    ["title" => "Say You Won't Let Go James Arthur", 'tags' => []],
    ['title' => 'All I Want Kodaline', 'tags' => []],
    ['title' => 'Lover Taylor Swift', 'tags' => []],
    // Verified via web search (weddingforward.com's "Modern Love Songs
    // 2025/2026" roundup) rather than assumed — real 2024-2025 titles so
    // Latest Hits/Trending isn't stuck showing only old classics.
    ['title' => 'Die With A Smile Lady Gaga Bruno Mars', 'tags' => ['popular', 'trending']],
    ['title' => 'Beautiful Things Benson Boone', 'tags' => ['trending']],
    ['title' => 'Love Somebody Morgan Wallen', 'tags' => ['trending']],
    ['title' => 'Birds of a Feather Billie Eilish', 'tags' => ['trending']],
    ['title' => 'Too Sweet Hozier', 'tags' => ['trending']],
    ['title' => 'Sailor Song Gigi Perez', 'tags' => ['trending']],
    ['title' => 'Suzanne Mark Ronson RAYE', 'tags' => ['trending']],
];

// Round 192 — reads decade/"Latest Hits" tags straight off Apple's own
// releaseDate field (e.g. "1997-11-18T12:00:00Z"), fully automatically —
// unlike the hand-picked 'popular'/'trending' tags above, this needs no
// human curation and never goes stale: a movie/song added to the lists
// above years from now still gets the right decade tag the moment it's
// fetched. "Latest" covers the current and previous calendar year, so a
// brand-new release surfaces under "Latest Hits" the moment it's fetched
// and ages out on its own a year or two later — no maintenance needed.
function deriveSongEraTags($releaseDate) {
    $tags = [];
    if (empty($releaseDate)) return $tags;
    $year = (int)substr((string)$releaseDate, 0, 4);
    if ($year < 1900 || $year > 2100) return $tags;
    if ($year >= 1980 && $year <= 1989) $tags[] = '80s';
    elseif ($year >= 1990 && $year <= 1999) $tags[] = '90s';
    elseif ($year >= 2000 && $year <= 2009) $tags[] = '2000s';
    $currentYear = (int)date('Y');
    if ($year >= $currentYear - 1) $tags[] = 'latest';
    return $tags;
}

// Round 192 — live 'songs_search' below has no curated source to read a
// language from (it's a free-text query against Apple's whole catalog),
// and Apple's Search API returns no language field at all — so this is a
// best-effort GUESS from script alone: Bengali/Devanagari unicode ranges
// catch most native-script film-song metadata on the India storefront;
// anything else (including Latin-transliterated Hindi/Bengali titles)
// defaults to English. Good enough to power a filter chip; never claimed
// as authoritative the way the "For You" playlist's real curated language
// is.
function guessSongLanguage($name, $artist) {
    $text = (string)$name . ' ' . (string)$artist;
    if (preg_match('/[\x{0980}-\x{09FF}]/u', $text)) return 'bengali';
    if (preg_match('/[\x{0900}-\x{097F}]/u', $text)) return 'hindi';
    return 'english';
}

// Shapes one Search API "song" result — used identically by both the
// curated-playlist fetch and the live 'songs_search' action below, so a
// searched-up song and a playlist song are indistinguishable card shapes
// client-side. Round 192 adds $language (known for certain from the
// curated list that requested this search; guessed for live search — see
// guessSongLanguage()) and $extraTags (the curated movie's/song's own
// hand-picked 'popular'/'trending' tags, merged with the automatic
// decade/"Latest Hits" tags from deriveSongEraTags()).
function appleShapeSongResult($r, $language = null, $extraTags = []) {
    if (empty($r['trackId'])) return null;
    $releaseDate = isset($r['releaseDate']) ? (string)$r['releaseDate'] : null;
    $tags = array_values(array_unique(array_merge(deriveSongEraTags($releaseDate), $extraTags)));
    return [
        'id' => (string)$r['trackId'],
        'name' => (string)($r['trackName'] ?? ''),
        'artist_name' => (string)($r['artistName'] ?? ''),
        // Apple's search artwork is 100x100 by default — this well-known
        // trick (swap the baked-in size segment) asks for a sharper image
        // without a second request, same idea as Entertainment's own TMDB
        // poster-size selection.
        'artwork_url' => isset($r['artworkUrl100'])
            ? str_replace('100x100bb', '300x300bb', (string)$r['artworkUrl100'])
            : null,
        'apple_music_url' => (string)($r['trackViewUrl'] ?? ''),
        'preview_url' => !empty($r['previewUrl']) ? (string)$r['previewUrl'] : null,
        'language' => $language,
        'release_year' => $releaseDate !== null && $releaseDate !== '' ? (int)substr($releaseDate, 0, 4) : null,
        'tags' => $tags,
    ];
}

// One itunes.apple.com/search call, entity=song, scoped to the India
// storefront — used both per-movie (curated playlist) and per free-text
// query (live search). Returns null only on a genuine failure to reach
// Apple at all (a network/timeout problem, distinguished on purpose from
// "reached Apple, got zero matches," which returns an empty array) so a
// caller looping over several searches knows whether to keep trying the
// next one or give up entirely — same distinction
// fetchDailyDestinationsFromWikipedia() already draws for the same reason.
// Round 192 — $language/$extraTags pass straight through to
// appleShapeSongResult() for every result this call returns.
function appleSearchSongs($term, $limit = SONGS_PER_MOVIE, $language = null, $extraTags = []) {
    $url = 'https://itunes.apple.com/search?' . http_build_query([
        'term' => $term,
        'media' => 'music',
        'entity' => 'song',
        'country' => strtoupper(APPLE_MUSIC_STOREFRONT),
        'limit' => $limit,
    ]);
    $data = httpGetJson($url, 8);
    if ($data === null) return null;
    if (empty($data['results'])) return [];
    $items = [];
    foreach ($data['results'] as $r) {
        $shaped = appleShapeSongResult($r, $language, $extraTags);
        if ($shaped !== null) $items[] = $shaped;
    }
    return $items;
}

// Builds the default playlist: one Search API call per curated movie,
// Bengali and Hindi interleaved one at a time (rather than all of one
// language first) so a passenger scrolling the list gets variety early —
// same reasoning Reels' own tiered-language merge uses for the same
// problem. Deduplicated by track id (a song could plausibly surface from
// more than one movie's search). A genuine network failure on any one
// movie's search stops the whole loop immediately, exactly like
// fetchDailyDestinationsFromWikipedia() above — the rest would fail
// identically, so there's no point paying for a dozen more timeouts on a
// request that isn't going anywhere; a movie that searches fine but
// simply has thin/no results on Apple's catalog just contributes nothing
// and the loop moves on to the next one. A light pause between calls is
// courteous pacing against Apple's own undocumented Search API guidance
// ("approximately 20 calls per minute").
//
// Round 174 — takes $date now and shuffles its own COPY of each movie
// list (the constants themselves are never touched) with a seed derived
// from that date, before interleaving/iterating — this, combined with the
// movie pools above now being well bigger than SONGS_PLAYLIST_TARGET (50),
// is what makes the "50 songs" genuinely change day to day rather than
// the same first ~5 movies' songs getting refetched every single day.
// Seeding from the date (rather than true randomness) is deliberate: if
// this ever re-runs for a date that's already cached (see
// getOrCreateDailySongs() below), it reproduces the exact same list for
// that date instead of a different one, which is the only sane behavior
// for something keyed by date in the first place.
// Round 192 — generalized from a two-way (Bengali/Hindi) interleave to a
// three-way one (+ English), each entry now carrying its own language and
// hand-picked tags through to the shaped song objects (see
// appleShapeSongResult()) instead of the old bare-string movie list.
function fetchRomanticPlaylistFromApple($date) {
    $bengali = BENGALI_ROMANTIC_MOVIES;
    $hindi = HINDI_ROMANTIC_MOVIES;
    $english = ENGLISH_ROMANTIC_SONGS;
    $seed = (int)sprintf('%u', crc32($date . '|romantic-songs-v3'));
    mt_srand($seed);
    shuffle($bengali);
    shuffle($hindi);
    shuffle($english);
    mt_srand(); // reseed from system entropy so nothing else this request touches is affected

    $pools = [
        ['lang' => 'bengali', 'items' => $bengali, 'perItem' => SONGS_PER_MOVIE],
        ['lang' => 'hindi', 'items' => $hindi, 'perItem' => SONGS_PER_MOVIE],
        ['lang' => 'english', 'items' => $english, 'perItem' => SONGS_PER_ENGLISH_TITLE],
    ];
    $queue = [];
    $maxLen = max(count($bengali), count($hindi), count($english));
    for ($i = 0; $i < $maxLen; $i++) {
        foreach ($pools as $p) {
            if (isset($p['items'][$i])) {
                $queue[] = ['lang' => $p['lang'], 'entry' => $p['items'][$i], 'perItem' => $p['perItem']];
            }
        }
    }

    $songs = [];
    $seenIds = [];
    foreach ($queue as $q) {
        if (count($songs) >= SONGS_PLAYLIST_TARGET) break;
        $results = appleSearchSongs($q['entry']['title'], $q['perItem'], $q['lang'], $q['entry']['tags']);
        if ($results === null) break; // genuine network failure — stop, don't burn through the rest
        foreach ($results as $song) {
            if (isset($seenIds[$song['id']])) continue;
            $seenIds[$song['id']] = true;
            $songs[] = $song;
        }
        usleep(150000);
    }
    return array_slice($songs, 0, SONGS_PLAYLIST_TARGET);
}

// Same "read today's cached row, fetch-and-cache on first miss" shape as
// getOrCreateDailyRecipes()/getOrCreateDailyDestinations() above — just
// with no state_key column, since the default playlist is one same-for-
// everyone list, not scoped per passenger's region.
function getOrCreateDailySongs($pdo, $date) {
    $stmt = $pdo->prepare('SELECT songs_json FROM daily_songs WHERE song_date = ?');
    $stmt->execute([$date]);
    $row = $stmt->fetch();
    if ($row) return json_decode($row['songs_json'], true);

    $songs = fetchRomanticPlaylistFromApple($date);
    if (empty($songs)) return [];
    try {
        $pdo->prepare('INSERT INTO daily_songs (song_date, songs_json, fetched_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE songs_json = VALUES(songs_json)')
            ->execute([$date, json_encode($songs)]);
    } catch (\Throwable $e) {
        // Two requests racing to generate today's first list — whichever
        // lost the INSERT just shows the one it already fetched itself;
        // both came from the same curated movie list moments apart, so
        // nothing is actually inconsistent.
    }
    return $songs;
}

// ---------- Round 193: "Daily Hits" — 100 Hindi + Bengali Popular/Trending
// songs a day, auto-published, pre-resolved to full length every morning ----------
//
// The user's explicit ask: a 100-song Hindi+Bengali "Popular"/"Trending"
// list, refreshed automatically every day, published to passengers with no
// extra admin action, and genuinely full-length — not just full-length
// once someone happens to tap it. That last part is a real trade-off,
// walked through with the user before building this: resolving all 100
// songs' YouTube links every morning uses the ENTIRE free YouTube Data API
// daily quota in one shot (10,000 units/day ÷ 100 units per search = 100
// searches) — the user chose this anyway, understanding it leaves nothing
// for Trending Reels' own daily refresh (~1,500 units) or any organic
// "tap a song" YouTube lookup elsewhere in the app for the rest of that
// same day. See resolveDailyHitsYoutubeLinks() below for how the cron job
// that does this actually runs.
const DAILY_HITS_TARGET = 100;
// A little higher than SONGS_PER_MOVIE (10) — this pool is deliberately
// smaller (only movies already tagged 'popular'/'trending' below, not the
// full Bengali/Hindi lists), so each movie needs to contribute a bit more
// to comfortably reach 100 after dedup.
const DAILY_HITS_PER_MOVIE = 12;

// Filters BENGALI_ROMANTIC_MOVIES/HINDI_ROMANTIC_MOVIES down to only the
// entries already hand-tagged 'popular' or 'trending' (see those constants'
// own comments) — Daily Hits is explicitly a "best of" cut of the same
// curation this app already trusts, not a new list to maintain separately.
// English is deliberately excluded here — the user asked for "Hindi
// Bengali" specifically, unlike the 3-language "For You" mix.
function dailyHitsSourceMovies() {
    $filterTag = fn($m) => !empty(array_intersect($m['tags'], ['popular', 'trending']));
    return [
        'bengali' => array_values(array_filter(BENGALI_ROMANTIC_MOVIES, $filterTag)),
        'hindi' => array_values(array_filter(HINDI_ROMANTIC_MOVIES, $filterTag)),
    ];
}

// Same shuffle-by-date-seed, interleave-and-dedup shape as
// fetchRomanticPlaylistFromApple() above, narrowed to the two languages
// and the popular/trending-only movie subset. A different seed suffix
// ('daily-hits-v1' vs. 'romantic-songs-v3') means today's Daily Hits draw
// and today's For You draw are independent shuffles, not mirrors of each
// other, even though they can and often will overlap in which songs show
// up (the same movie can appear in both lists).
function fetchDailyHitsFromApple($date) {
    $source = dailyHitsSourceMovies();
    $bengali = $source['bengali'];
    $hindi = $source['hindi'];
    $seed = (int)sprintf('%u', crc32($date . '|daily-hits-v1'));
    mt_srand($seed);
    shuffle($bengali);
    shuffle($hindi);
    mt_srand();

    $queue = [];
    $maxLen = max(count($bengali), count($hindi));
    for ($i = 0; $i < $maxLen; $i++) {
        if (isset($bengali[$i])) $queue[] = ['lang' => 'bengali', 'entry' => $bengali[$i]];
        if (isset($hindi[$i])) $queue[] = ['lang' => 'hindi', 'entry' => $hindi[$i]];
    }

    $songs = [];
    $seenIds = [];
    foreach ($queue as $q) {
        if (count($songs) >= DAILY_HITS_TARGET) break;
        $results = appleSearchSongs($q['entry']['title'], DAILY_HITS_PER_MOVIE, $q['lang'], $q['entry']['tags']);
        if ($results === null) break;
        foreach ($results as $song) {
            if (isset($seenIds[$song['id']])) continue;
            $seenIds[$song['id']] = true;
            $songs[] = $song;
        }
        usleep(150000);
    }
    return array_slice($songs, 0, DAILY_HITS_TARGET);
}

// Same lazy cache-by-date shape as getOrCreateDailySongs() above, against
// its own daily_hits table (see migrate_v62.php) so this list's cache
// never collides with or depends on the main "For You" cache. This only
// ever costs a free Apple Search API call (metadata/artwork/preview —
// never a YouTube lookup), so the list itself is always ready the moment
// anyone (admin preview or a passenger) first asks for it, even before
// the morning cron below has run.
function getOrCreateDailyHits($pdo, $date) {
    $stmt = $pdo->prepare('SELECT songs_json FROM daily_hits WHERE song_date = ?');
    $stmt->execute([$date]);
    $row = $stmt->fetch();
    if ($row) return json_decode($row['songs_json'], true);

    $songs = fetchDailyHitsFromApple($date);
    if (empty($songs)) return [];
    try {
        $pdo->prepare('INSERT INTO daily_hits (song_date, songs_json, fetched_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE songs_json = VALUES(songs_json)')
            ->execute([$date, json_encode($songs)]);
    } catch (\Throwable $e) {
        // Same benign race as getOrCreateDailySongs() above.
    }
    return $songs;
}

// The morning cron job's actual work: for today's Daily Hits list, resolve
// every song that isn't ALREADY cached in song_youtube_links (shared with
// every other part of the app — a song someone already tapped organically
// elsewhere costs nothing here) into a real YouTube video id, exactly like
// a passenger tapping it would trigger, just done for all of them up
// front. Stops at the first genuine failure (youtubeSearchVideoId()
// returning null — a network error or, far more likely at this volume, the
// day's quota running out) rather than continuing to burn through calls
// that are certain to keep failing identically — same "one failure means
// they'll all fail" reasoning fetchRomanticPlaylistFromApple() already
// uses. Whatever's left unresolved just stays "Not checked yet" and either
// resolves organically if a passenger taps it (once quota frees up) or
// gets picked up by tomorrow's run for whichever song ids persist.
function resolveDailyHitsYoutubeLinks($pdo, $songs, $apiKey) {
    $resolved = 0;
    $alreadyCached = 0;
    $stoppedEarly = false;
    foreach ($songs as $song) {
        $trackId = (string)$song['id'];
        $cached = $pdo->prepare('SELECT 1 FROM song_youtube_links WHERE apple_track_id = ?');
        $cached->execute([$trackId]);
        if ($cached->fetch()) { $alreadyCached++; continue; }

        $videoId = youtubeSearchVideoId(trim($song['name'] . ' ' . ($song['artist_name'] ?? '')), $apiKey);
        if ($videoId === null) { $stoppedEarly = true; break; } // genuine failure/likely quota exhaustion — stop, don't cache, try again tomorrow

        try {
            $pdo->prepare(
                'INSERT INTO song_youtube_links (apple_track_id, video_id, not_found) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE video_id = VALUES(video_id), not_found = VALUES(not_found)'
            )->execute([$trackId, $videoId !== '' ? $videoId : null, $videoId === '' ? 1 : 0]);
            $resolved++;
        } catch (\Throwable $e) {}
        usleep(120000); // same courteous pacing convention as every other loop over an external API in this file
    }
    return ['resolved' => $resolved, 'already_cached' => $alreadyCached, 'stopped_early' => $stoppedEarly, 'total' => count($songs)];
}

// Round 194 — "Daily Hits should be Full length songs only": narrows a
// list down to just the songs already confirmed resolvable to a real
// YouTube video (a cached row with not_found = 0 and a real video_id) —
// used by 'my_daily_hits' above so passengers only ever see songs that
// will actually play in full, never one that's still "Not checked yet" or
// that YouTube genuinely has no match for. This is a live, per-request
// filter against song_youtube_links (not baked into daily_hits' own
// cached list), so the count shown naturally grows through the day as
// more songs resolve — via the optional refresh_daily_hits cron, or via
// any passenger organically tapping an overlapping song anywhere else in
// the app — with nothing here needing to change or re-fetch anything.
function filterSongsToFullLengthOnly($pdo, $songs) {
    if (empty($songs)) return [];
    $ids = array_values(array_unique(array_map(fn($s) => (string)$s['id'], $songs)));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare(
        "SELECT apple_track_id FROM song_youtube_links
         WHERE apple_track_id IN ($placeholders) AND not_found = 0 AND video_id IS NOT NULL"
    );
    $stmt->execute($ids);
    $fullLengthIds = array_flip(array_column($stmt->fetchAll(), 'apple_track_id'));
    return array_values(array_filter($songs, fn($s) => isset($fullLengthIds[(string)$s['id']])));
}

// ---------- Round 195: E-Library ("More for you" > E-Library) ----------
// The user's own words: "Can I add e library on my app in more for you" —
// a brand-new "More for you" card, alongside Songs/Movies/etc., following
// three explicit choices made up front: (1) free public-domain classic
// books only, sourced from Project Gutenberg's own free, keyless catalog
// API (Gutendex, https://gutendex.com — no signup, no API key at all,
// unlike Movies/Songs' TMDB/YouTube keys); (2) the same "curated For You
// picks + search" shape as Songs/Movies; (3) — the one place this feature
// departs from the "recommended" option offered for it — read the actual
// book INSIDE the app (a paginated text reader), not a link out to
// gutenberg.org.
//
// Legal note: Gutendex's own `copyright` field is `false` only for books
// its metadata positively confirms are out of copyright everywhere
// (checked against real publication-date/author-death-date records);
// `null` means "unknown," not "safe." Every query this app makes to
// Gutendex explicitly filters `copyright=false` (see
// LIBRARY_COPYRIGHT_FILTER below), so nothing with unresolved copyright
// status is ever shown, searched, cached, or read in full by this app —
// the one thing worth being conservative about here.

const LIBRARY_BASE_URL = 'https://gutendex.com/books/';
const LIBRARY_COPYRIGHT_FILTER = 'false'; // never relaxed — see legal note above
const LIBRARY_TARGET = 24; // "For You" shelf size — a shelf, not an endless feed
const LIBRARY_SEARCH_MAX_RESULTS = 20;
// Round 197 — how many books 'my_library_today' hands back per page. Once
// the permanent collection is growing by a minimum of 100/day (see
// LIBRARY_MIN_GROWTH_PER_DAY below) the merged shelf can reach the
// thousands within weeks, so it's server-paged instead of returned whole.
const LIBRARY_SHELF_PAGE_SIZE = 24;
const LIBRARY_PAGE_CHARS = 2400; // ~1 comfortable phone-screen page of reading

// A small, fixed set of real, well-known Indian classic authors (round
// 195) interleaved into the otherwise-generic "popular on Gutenberg" pool
// below, so "For You" doesn't skew entirely English/Western the way a
// plain sort=popular query alone would. Both confirmed real Gutendex
// catalog entries by name search — Gutendex has no separate "browse by
// author" endpoint, an author's name is just another `search` term.
const LIBRARY_FEATURED_AUTHOR_QUERIES = ['Rabindranath Tagore', 'Swami Vivekananda'];

// Finds the best plain-text download URL on a Gutendex book's `formats`
// map — the one format this app's in-app reader can actually paginate and
// display (Gutendex also lists epub/html/image/audio formats this app has
// no use for). Prefers an explicit UTF-8 text format, falls back to
// whatever "text/plain*" key Gutendex happens to have used for this
// particular book (its exact key varies slightly, e.g. with or without a
// trailing charset).
function gutendexTextUrl($formats) {
    if (!is_array($formats)) return null;
    foreach ($formats as $mime => $url) {
        if (stripos((string)$mime, 'text/plain; charset=utf-8') === 0) return $url;
    }
    foreach ($formats as $mime => $url) {
        if (stripos((string)$mime, 'text/plain') === 0) return $url;
    }
    return null;
}

// Normalizes one Gutendex book object into this app's own shape — same
// idea as tmdbEnrichTitle() for Movies. `has_text` tells the UI whether
// tapping this book can actually open the in-app reader (a small number
// of Gutendex entries are audio/image-only, with no plain-text format at
// all).
function gutendexShapeBook($b) {
    $authors = array_map(fn($a) => $a['name'] ?? '', $b['authors'] ?? []);
    $authors = array_values(array_filter($authors, fn($n) => $n !== ''));
    $summary = '';
    foreach (($b['summaries'] ?? []) as $s) { if (trim((string)$s) !== '') { $summary = $s; break; } }
    return [
        'id' => (int)($b['id'] ?? 0),
        'title' => trim((string)($b['title'] ?? 'Untitled')),
        'author' => $authors ? implode(', ', $authors) : 'Unknown author',
        'subjects' => array_slice(array_values($b['subjects'] ?? []), 0, 3),
        'summary' => briefText($summary, 220),
        'cover_url' => $b['formats']['image/jpeg'] ?? null,
        'download_count' => (int)($b['download_count'] ?? 0),
        'has_text' => gutendexTextUrl($b['formats'] ?? null) !== null,
    ];
}

// Thin wrapper over Gutendex's one and only /books endpoint — see this
// feature's project-doc writeup for the full field reference. Always adds
// the copyright=false safety filter (see the legal note above) on top of
// whatever params the caller passes, so there is no code path in this app
// that can ever query Gutendex without it, plus mime_type=text/plain so
// Gutendex itself does most of the "can this even be read in-app"
// filtering server-side. `has_text` is still re-checked client-side as a
// belt-and-braces safety net — a book this app's reader could never open
// is worse than useless in a list.
// Round 197 — split out of gutendexSearchBooks() below so the general-
// catalog sweep in growLibraryCollection() can also see the raw envelope's
// `next` field (Gutendex's own "is there another page" signal), not just
// the shaped/limited book list every other caller wants.
function gutendexFetchPage($params) {
    $params = array_filter($params, fn($v) => $v !== null && $v !== '');
    $params['copyright'] = LIBRARY_COPYRIGHT_FILTER;
    $params['mime_type'] = 'text/plain';
    return httpGetJson(LIBRARY_BASE_URL . '?' . http_build_query($params), 8);
}

function gutendexSearchBooks($params, $limit = LIBRARY_TARGET) {
    $data = gutendexFetchPage($params);
    if ($data === null || !isset($data['results']) || !is_array($data['results'])) return null;
    $items = [];
    foreach ($data['results'] as $b) {
        $shaped = gutendexShapeBook($b);
        if (!$shaped['has_text'] || $shaped['id'] === 0) continue;
        $items[] = $shaped;
        if (count($items) >= $limit) break;
    }
    return $items;
}

// Same shuffle-by-date-seed shape as fetchDailyHitsFromApple() above:
// deterministic per calendar date (everyone who opens the app the same
// day sees the same shelf), interleaving one general "popular on
// Gutendex" query with the two featured-author queries so
// Tagore/Vivekananda titles are reliably represented rather than left to
// chance against Gutendex's own (English/Western-heavy) global popularity
// ranking. Unlike fetchRomanticPlaylistFromApple()'s "one failure means
// they'll all fail" reasoning, these are independent calls to the same
// free public API — one query coming back empty just means a smaller
// shelf today, not nothing at all.
function fetchDailyLibraryPicks($date) {
    $seed = (int)sprintf('%u', crc32($date . '|library-v1'));

    $queries = array_merge(
        [['search' => null, 'sort' => 'popular']],
        array_map(fn($name) => ['search' => $name, 'sort' => 'popular'], LIBRARY_FEATURED_AUTHOR_QUERIES)
    );

    $books = [];
    $seenIds = [];
    foreach ($queries as $q) {
        $results = gutendexSearchBooks(['search' => $q['search'], 'sort' => $q['sort'], 'languages' => 'en'], LIBRARY_TARGET);
        if ($results === null) continue;
        foreach ($results as $book) {
            if (isset($seenIds[$book['id']])) continue;
            $seenIds[$book['id']] = true;
            $books[] = $book;
        }
    }
    if (empty($books)) return [];

    mt_srand($seed);
    shuffle($books);
    mt_srand();
    return array_slice($books, 0, LIBRARY_TARGET);
}

// Same lazy cache-by-date shape as getOrCreateDailyHits() above, against
// its own library_daily table (see migrate_v63.php). Only ever costs
// Gutendex's own free, keyless catalog lookups — never touches a book's
// full text — so this is always cheap and safe to compute fresh on the
// first request of a new day.
function getOrCreateDailyLibrary($pdo, $date) {
    $stmt = $pdo->prepare('SELECT books_json FROM library_daily WHERE pick_date = ?');
    $stmt->execute([$date]);
    $row = $stmt->fetch();
    if ($row) return json_decode($row['books_json'], true);

    $books = fetchDailyLibraryPicks($date);
    if (empty($books)) return [];
    try {
        $pdo->prepare('INSERT INTO library_daily (pick_date, books_json, fetched_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE books_json = VALUES(books_json)')
            ->execute([$date, json_encode($books)]);
    } catch (\Throwable $e) {
        // Same benign race as getOrCreateDailyHits() above.
    }
    return $books;
}

// ---------- Round 196: an ever-growing Bengali + English novels shelf ----------
// The user's own words: "Add all popular Ebooks on Novels in Bengali,
// English and will append daily basis." Two explicit choices confirmed
// before writing this: (1) this is a PERMANENT, ever-expanding collection
// — a title added to it stays forever, distinct from the round-195 "For
// You" shelf above, which only ever rotates a fixed pool day to day and
// never grows; (2) it sits ALONGSIDE that existing shelf (merged into the
// same 'my_library_today' response, see the updated case below), not a
// replacement for it.
//
// A curated title list is used here for the same reason the Hindi/Bengali
// romantic-movie lists elsewhere in this app are hand-picked rather than
// pulled from a chart API: Gutendex's own `sort=popular` skews almost
// entirely English/Western (Frankenstein, Alice in Wonderland, and the
// like) and has no "popular Bengali novels" ranking to query at all — a
// human naming real, well-known titles IS the relevance filter. Every
// title named here is a real, widely documented classic; whether it
// actually SHOWS UP in this app still depends entirely on Gutendex
// actually having it AND confirming copyright=false (see
// resolveNovelToBook()/gutendexSearchBooks() above) — nothing here
// bypasses that safety filter.
const BENGALI_NOVELS = [
    ['title' => 'Anandamath', 'author' => 'Bankim Chandra Chattopadhyay'],
    ['title' => 'Kapalkundala', 'author' => 'Bankim Chandra Chattopadhyay'],
    ['title' => 'Durgesh Nandini', 'author' => 'Bankim Chandra Chattopadhyay'],
    ['title' => "Rajmohan's Wife", 'author' => 'Bankim Chandra Chattopadhyay'],
    ['title' => "Krishnakanta's Will", 'author' => 'Bankim Chandra Chattopadhyay'],
    ['title' => 'Gora', 'author' => 'Rabindranath Tagore'],
    ['title' => 'The Home and the World', 'author' => 'Rabindranath Tagore'],
    ['title' => 'Chokher Bali', 'author' => 'Rabindranath Tagore'],
    ['title' => 'The Wreck', 'author' => 'Rabindranath Tagore'],
    ['title' => 'Srikanta', 'author' => 'Sarat Chandra Chattopadhyay'],
];
const ENGLISH_NOVELS = [
    ['title' => 'Pride and Prejudice', 'author' => 'Jane Austen'],
    ['title' => 'Sense and Sensibility', 'author' => 'Jane Austen'],
    ['title' => 'Emma', 'author' => 'Jane Austen'],
    ['title' => 'Great Expectations', 'author' => 'Charles Dickens'],
    ['title' => 'A Tale of Two Cities', 'author' => 'Charles Dickens'],
    ['title' => 'Oliver Twist', 'author' => 'Charles Dickens'],
    ['title' => 'Frankenstein', 'author' => 'Mary Shelley'],
    ['title' => 'Dracula', 'author' => 'Bram Stoker'],
    ['title' => 'Jane Eyre', 'author' => 'Charlotte Bronte'],
    ['title' => 'Wuthering Heights', 'author' => 'Emily Bronte'],
    ['title' => 'Anna Karenina', 'author' => 'Leo Tolstoy'],
    ['title' => 'Crime and Punishment', 'author' => 'Fyodor Dostoevsky'],
    ['title' => 'The Adventures of Huckleberry Finn', 'author' => 'Mark Twain'],
    ['title' => 'Moby Dick', 'author' => 'Herman Melville'],
    ['title' => "Alice's Adventures in Wonderland", 'author' => 'Lewis Carroll'],
    ['title' => 'The Adventures of Sherlock Holmes', 'author' => 'Arthur Conan Doyle'],
    ['title' => 'The Picture of Dorian Gray', 'author' => 'Oscar Wilde'],
    ['title' => 'The War of the Worlds', 'author' => 'H. G. Wells'],
    ['title' => 'Twenty Thousand Leagues Under the Sea', 'author' => 'Jules Verne'],
    ['title' => 'Les Miserables', 'author' => 'Victor Hugo'],
];
// Round 197 — "Add ebooks minimum 100 per day as pagination and only the
// available ebooks." How many NEW books the permanent collection tries to
// add per calendar date, AT MINIMUM. The ~30 curated titles above
// (BENGALI_NOVELS/ENGLISH_NOVELS) are resolved FIRST each day — same as
// round 196, so Tagore/Austen/etc. keep surfacing early — but once that
// short list is fully attempted, growth continues from Gutendex's own
// general English + Bengali catalog, walked forward a page at a time via
// library_catalog_progress (see migrate_v65.php) using Gutendex's own
// page-based pagination. "Only the available ebooks": copyright=false and a
// real text format are still enforced on every single book via
// gutendexSearchBooks()/gutendexFetchPage() (unchanged since round 195 —
// nothing here loosens that filter), and once a language's own `next` link
// comes back empty, that language's WHOLE catalog has been walked — it's
// marked exhausted and simply stops contributing rather than ever being
// re-asked or having anything invented to hit the 100 target artificially.
const LIBRARY_MIN_GROWTH_PER_DAY = 100;
// Real ISO 639-1 codes, exactly what Gutendex's own `languages` filter
// expects.
const LIBRARY_CATALOG_LANGUAGES = ['en', 'bn'];
// A ceiling on how many catalog PAGES this app will fetch per language in a
// single request — not per day. growLibraryCollection() is safe to call
// again on the very next request if a day's target isn't fully hit in one
// go (same resumable, lazy shape as every other daily job in this file),
// so this just keeps one request from turning into dozens of outbound
// Gutendex calls.
const LIBRARY_CATALOG_PAGE_FETCH_CAP = 8;

// One curated {title, author} entry -> a single best-match shaped book (or
// null if Gutendex has nothing for it, or nothing that passes the same
// copyright=false/has_text filters every other Library code path already
// enforces via gutendexSearchBooks()). Free-text search on "title author"
// together, same as a passenger's own Search tab — this app has no way to
// ask Gutendex for a specific edition, just whatever it ranks first.
function resolveNovelToBook($title, $author) {
    $results = gutendexSearchBooks(['search' => trim("$title $author")], 1);
    if ($results === null || empty($results)) return null;
    return $results[0];
}

// One language's walk-forward position through Gutendex's general catalog
// (see migrate_v65.php's library_catalog_progress). A missing row just
// means "never started" — page 1, not exhausted — so this also works the
// first time it's ever called, before the migration has seeded anything.
function getLibraryCatalogProgress($pdo, $language) {
    $stmt = $pdo->prepare('SELECT next_page, exhausted FROM library_catalog_progress WHERE language = ?');
    $stmt->execute([$language]);
    $row = $stmt->fetch();
    return $row
        ? ['next_page' => (int)$row['next_page'], 'exhausted' => (bool)$row['exhausted']]
        : ['next_page' => 1, 'exhausted' => false];
}
function saveLibraryCatalogProgress($pdo, $language, $nextPage, $exhausted) {
    $pdo->prepare(
        'INSERT INTO library_catalog_progress (language, next_page, exhausted) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE next_page = VALUES(next_page), exhausted = VALUES(exhausted)'
    )->execute([$language, $nextPage, $exhausted ? 1 : 0]);
}

// Inserts one already-shaped Gutendex book into the permanent collection,
// but only if it isn't already in there. $existingIds is the caller's own
// running set of every gutenberg_id already in library_collection, kept in
// memory for the life of one growLibraryCollection() call, so a book that
// resurfaces (a curated title that also happens to appear later in the
// general catalog sweep, or the same page reprocessed after a duplicate
// page-fetch) is never double-counted against the day's target — the
// INSERT itself is a harmless no-op either way (ON DUPLICATE KEY UPDATE),
// but counting it as "added" a second time would let the collection stop
// growing early while still short of the real per-day minimum.
function addToLibraryCollection($pdo, $book, $date, &$existingIds) {
    if (isset($existingIds[$book['id']])) return false;
    try {
        $pdo->prepare(
            'INSERT INTO library_collection (gutenberg_id, title, author, subjects_json, summary, cover_url, download_count, added_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE title = VALUES(title), author = VALUES(author)'
        )->execute([
            $book['id'], $book['title'], $book['author'], json_encode($book['subjects']),
            $book['summary'], $book['cover_url'], $book['download_count'], $date,
        ]);
    } catch (\Throwable $e) {
        return false;
    }
    $existingIds[$book['id']] = true;
    return true;
}

// The actual "append daily basis," now "minimum 100 per day," mechanic.
// Pass 1: same as round 196 — work through BENGALI_NOVELS/ENGLISH_NOVELS
// (interleaved), skipping any entry already recorded in
// library_novel_progress, successful or not (see migrate_v64.php). Pass 2:
// once that short list is exhausted (or if it alone can't reach the day's
// remaining target — it never can, by design, at 100/day), keep going
// against Gutendex's own general English + Bengali catalog, alternating
// languages and walking forward a page at a time, stopping a language for
// good the moment its own `next` link comes back empty (its whole catalog
// has been read — see the const block above for why nothing is invented to
// paper over that). Safe to call on every request the way every other lazy
// daily job in this file works: a cheap no-op (one COUNT query) once
// today's target is already met, and safe to resume mid-way if a request
// gets interrupted, since every success is written to the database as it
// happens rather than in one all-or-nothing batch.
function growLibraryCollection($pdo, $date) {
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM library_collection WHERE added_date = ?');
    $countStmt->execute([$date]);
    $remaining = LIBRARY_MIN_GROWTH_PER_DAY - (int)$countStmt->fetchColumn();
    if ($remaining <= 0) return 0;

    $existingIds = [];
    foreach ($pdo->query('SELECT gutenberg_id FROM library_collection')->fetchAll() as $row) {
        $existingIds[(int)$row['gutenberg_id']] = true;
    }

    $addedTotal = 0;

    // ---- Pass 1: the round-196 curated list ----
    $done = [];
    foreach ($pdo->query('SELECT source_title, source_author FROM library_novel_progress')->fetchAll() as $row) {
        $done[$row['source_title'] . '|' . $row['source_author']] = true;
    }
    $queue = [];
    $maxLen = max(count(BENGALI_NOVELS), count(ENGLISH_NOVELS));
    for ($i = 0; $i < $maxLen; $i++) {
        if (isset(BENGALI_NOVELS[$i])) $queue[] = BENGALI_NOVELS[$i];
        if (isset(ENGLISH_NOVELS[$i])) $queue[] = ENGLISH_NOVELS[$i];
    }
    $attempted = 0;
    foreach ($queue as $entry) {
        if ($attempted >= $remaining) break;
        $key = $entry['title'] . '|' . $entry['author'];
        if (isset($done[$key])) continue;
        $attempted++;
        $book = resolveNovelToBook($entry['title'], $entry['author']);
        try {
            $pdo->prepare(
                'INSERT INTO library_novel_progress (source_title, source_author, attempted_date, gutenberg_id) VALUES (?, ?, ?, ?)'
            )->execute([$entry['title'], $entry['author'], $date, $book ? $book['id'] : null]);
        } catch (\Throwable $e) {
            // Already recorded (a concurrent request resolved this exact
            // title first) — harmless, the other request's outcome stands.
            continue;
        }
        if ($book !== null && addToLibraryCollection($pdo, $book, $date, $existingIds)) {
            $addedTotal++;
        }
        usleep(100000); // courteous pacing, same convention as every other loop over an external API in this file
    }
    // ---- Pass 2: Gutendex's own general catalog, once the curated list is
    // exhausted (or simply not enough on its own to reach the target) ----
    $remaining = LIBRARY_MIN_GROWTH_PER_DAY - $addedTotal;
    if ($remaining > 0) {
        $activeLanguages = LIBRARY_CATALOG_LANGUAGES;
        $pagesFetched = array_fill_keys($activeLanguages, 0);
        $langIndex = 0;
        while ($remaining > 0 && !empty($activeLanguages)) {
            $lang = $activeLanguages[$langIndex % count($activeLanguages)];
            $progress = getLibraryCatalogProgress($pdo, $lang);
            if ($progress['exhausted'] || $pagesFetched[$lang] >= LIBRARY_CATALOG_PAGE_FETCH_CAP) {
                $activeLanguages = array_values(array_diff($activeLanguages, [$lang]));
                continue;
            }
            $data = gutendexFetchPage(['languages' => $lang, 'page' => $progress['next_page']]);
            $pagesFetched[$lang]++;
            if ($data === null || !isset($data['results']) || !is_array($data['results'])) {
                // Transient failure (or 'next_page' somehow out of range) —
                // leave this language's saved cursor untouched so the next
                // call retries the same page, just drop it for the rest of
                // THIS run.
                $activeLanguages = array_values(array_diff($activeLanguages, [$lang]));
                continue;
            }
            // Whether every item Gutendex sent back on THIS page got looked
            // at. If the day's overall target is hit partway through a page,
            // the rest of that page is deliberately left unlooked-at rather
            // than skipped forever — the cursor stays put so a later call
            // re-fetches this exact page and finishes it (already-added
            // books on it are cheap no-ops via $existingIds) before ever
            // moving on to the next one. Advancing the cursor unconditionally
            // here would silently drop whatever this page had left.
            $fullyConsumed = true;
            foreach ($data['results'] as $raw) {
                if ($remaining <= 0) { $fullyConsumed = false; break; }
                $shaped = gutendexShapeBook($raw);
                // "Only the available ebooks" re-checked client-side too,
                // same belt-and-braces reasoning gutendexSearchBooks() above
                // already documents (Gutendex's own mime_type=text/plain
                // filter should already guarantee this server-side).
                if (!$shaped['has_text'] || $shaped['id'] === 0) continue;
                if (addToLibraryCollection($pdo, $shaped, $date, $existingIds)) {
                    $addedTotal++;
                    $remaining--;
                }
            }
            if (!$fullyConsumed) break; // today's target is met — stop for the day, cursor untouched
            // Gutendex's own `next` link is the authoritative "is there
            // another page" signal — an empty/absent one means this
            // language's ENTIRE catalog has now been read, not just that
            // this particular page happened to be short.
            $hasMore = !empty($data['next']);
            saveLibraryCatalogProgress($pdo, $lang, $progress['next_page'] + 1, !$hasMore);
            if (!$hasMore) {
                $activeLanguages = array_values(array_diff($activeLanguages, [$lang]));
            }
            usleep(100000);
            $langIndex++;
        }
    }

    return $addedTotal;
}

// The permanent collection grown by growLibraryCollection() above, newest
// first — read fresh on every 'my_library_today' call (a plain indexed
// SELECT against a table that only ever grows by a handful of rows a day,
// no caching needed) and shaped to look exactly like any other book object
// this app already hands the client, so libraryItemHtml() on the
// dashboard.html side needs no special-casing for it at all.
function fetchLibraryCollection($pdo) {
    $rows = $pdo->query(
        'SELECT gutenberg_id, title, author, subjects_json, summary, cover_url, download_count
         FROM library_collection ORDER BY added_date DESC, gutenberg_id DESC'
    )->fetchAll();
    return array_map(function ($r) {
        return [
            'id' => (int)$r['gutenberg_id'],
            'title' => $r['title'],
            'author' => $r['author'],
            'subjects' => json_decode($r['subjects_json'], true) ?: [],
            'summary' => $r['summary'],
            'cover_url' => $r['cover_url'],
            'download_count' => (int)$r['download_count'],
            'has_text' => true, // only ever inserted after resolveNovelToBook() confirmed a readable format
        ];
    }, $rows);
}

// Round 197 — pure page-slicing helper for 'my_library_today', pulled out
// as its own function (rather than living inline in the big switch below)
// purely so it's directly unit-testable. Clamps an out-of-range page to the
// last real page rather than returning an empty result for it.
function paginateLibraryShelf($books, $page, $pageSize = LIBRARY_SHELF_PAGE_SIZE) {
    $page = max(1, (int)$page);
    $total = count($books);
    $totalPages = max(1, (int)ceil($total / $pageSize));
    $page = min($page, $totalPages);
    return [
        'items' => array_slice($books, ($page - 1) * $pageSize, $pageSize),
        'page' => $page,
        'total_pages' => $totalPages,
        'total_books' => $total,
    ];
}

// Same shape as httpGetJson() above, for the one case in this app that
// needs a raw text body rather than JSON — a Gutenberg book's plain-text
// download. Unlike httpGetJson, follows redirects (Gutenberg's own file
// URLs commonly redirect to a mirror) and enforces $maxBytes as a real
// ceiling via an HTTP Range request — a normal novel's plain-text file is
// well under 1MB, so 5MB comfortably covers even a long one without ever
// pulling an unbounded file into memory/the database.
function httpGetText($url, $timeoutSec = 10, $maxBytes = 5242880) {
    try {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_CONNECTTIMEOUT => $timeoutSec,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_RANGE => '0-' . ($maxBytes - 1),
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false || !in_array($code, [200, 206], true)) return null;
        } else {
            $context = stream_context_create(['http' => ['timeout' => $timeoutSec, 'follow_location' => 1]]);
            $body = @file_get_contents($url, false, $context, 0, $maxBytes);
            if ($body === false) return null;
        }
        if ($body === '') return null;
        return substr($body, 0, $maxBytes);
    } catch (\Throwable $e) {
        return null;
    }
}

// Strips Project Gutenberg's own standard license header/footer
// boilerplate — its wording is fixed and publicly documented by Gutenberg
// itself, not part of the book's own copyrighted content, so detecting it
// via these well-known marker phrases is safe. Falls back to returning
// the text unchanged if the markers aren't found (a handful of very old
// Gutenberg texts predate this exact boilerplate wording) rather than
// guessing and risking cutting off real content.
function cleanGutenbergText($raw) {
    $text = str_replace(["\r\n", "\r"], "\n", (string)$raw);
    if (preg_match('/\*\*\*\s*START OF (THE|THIS) PROJECT GUTENBERG EBOOK[^\n]*\n/i', $text, $m, PREG_OFFSET_CAPTURE)) {
        $text = substr($text, $m[0][1] + strlen($m[0][0]));
    }
    if (preg_match('/\*\*\*\s*END OF (THE|THIS) PROJECT GUTENBERG EBOOK/i', $text, $m, PREG_OFFSET_CAPTURE)) {
        $text = substr($text, 0, $m[0][1]);
    }
    return trim($text);
}

// Paragraph-aware pagination for the in-app reader: packs whole
// paragraphs onto a page up to $maxCharsPerPage, so a page break never
// lands mid-sentence except for the rare single paragraph that's already
// longer than a whole page on its own (falls back to a word-boundary cut
// for just that one paragraph, so even a book written as one giant block
// of text still paginates instead of becoming a single unreadable page).
function splitTextIntoPages($text, $maxCharsPerPage = LIBRARY_PAGE_CHARS) {
    $text = trim((string)$text);
    if ($text === '') return [];
    $paragraphs = preg_split('/\n{2,}/', $text);
    $pages = [];
    $current = '';
    foreach ($paragraphs as $para) {
        $para = trim($para);
        if ($para === '') continue;
        if (mb_strlen($para) > $maxCharsPerPage) {
            if ($current !== '') { $pages[] = $current; $current = ''; }
            while (mb_strlen($para) > $maxCharsPerPage) {
                $cut = mb_substr($para, 0, $maxCharsPerPage);
                $lastSpace = mb_strrpos($cut, ' ');
                if ($lastSpace !== false && $lastSpace > $maxCharsPerPage * 0.5) $cut = mb_substr($cut, 0, $lastSpace);
                $pages[] = trim($cut);
                $para = trim(mb_substr($para, mb_strlen($cut)));
            }
            if ($para !== '') $current = $para;
            continue;
        }
        $candidate = $current === '' ? $para : $current . "\n\n" . $para;
        if (mb_strlen($candidate) > $maxCharsPerPage) {
            $pages[] = $current;
            $current = $para;
        } else {
            $current = $candidate;
        }
    }
    if ($current !== '') $pages[] = $current;
    return $pages;
}

// Fetches a book's metadata + full plain text from Gutendex/Gutenberg
// exactly ONCE, ever, then serves every future page-turn (by any
// passenger, forever) from library_book_cache with zero external calls —
// unlike library_daily above, a book's text never changes once published,
// so there's no per-date key here at all, just the Gutenberg id itself.
function getOrCreateLibraryBookText($pdo, $gutenbergId) {
    $stmt = $pdo->prepare('SELECT title, author, full_text FROM library_book_cache WHERE gutenberg_id = ?');
    $stmt->execute([$gutenbergId]);
    $row = $stmt->fetch();
    if ($row) return $row;

    $meta = httpGetJson(LIBRARY_BASE_URL . $gutenbergId . '/', 8);
    if ($meta === null) return null;
    $shaped = gutendexShapeBook($meta);
    $textUrl = gutendexTextUrl($meta['formats'] ?? null);
    if ($textUrl === null) return null;

    $raw = httpGetText($textUrl);
    if ($raw === null) return null;
    $cleaned = cleanGutenbergText($raw);
    if ($cleaned === '') return null;

    $result = ['title' => $shaped['title'], 'author' => $shaped['author'], 'full_text' => $cleaned];
    try {
        $pdo->prepare(
            'INSERT INTO library_book_cache (gutenberg_id, title, author, full_text, fetched_at) VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE title = VALUES(title), author = VALUES(author), full_text = VALUES(full_text)'
        )->execute([$gutenbergId, $result['title'], $result['author'], $cleaned]);
    } catch (\Throwable $e) {
        // Same benign race as getOrCreateDailyHits()/getOrCreateDailyLibrary()
        // above — another concurrent request already cached this same
        // book; either row is fine to serve from here on.
    }
    return $result;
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
    // Round 203 — "remove recurring trip book option from passenger." The
    // passenger-side Recurring bookings card is gone from dashboard.html, so
    // a passenger can no longer see or untick a standing rule. Any rules
    // already saved in recurring_requests must therefore stop turning into
    // automatic seat requests, or they'd keep firing invisibly with no way
    // for the passenger to cancel them. The rows are left in the table
    // untouched (nothing is deleted) — delete this early return to bring
    // the feature back.
    return;
    try {
        $weekday = $GLOBALS['WEEKDAY_KEYS'][(int)(new DateTime($date))->format('w')];
        // Round 187 — account_type = 'full' added here as a second,
        // independent stop (recurring_set already refuses to create a new
        // rule for an Entertainment-only account, but this join guards
        // against any rule that already existed from before an account
        // was ever classified, or any other way one could have ended up
        // in this table) — this is the one place a stale rule would
        // otherwise silently turn into a real seat request with no
        // passenger action at all, the moment the admin publishes a
        // matching day.
        $rules = $pdo->prepare(
            "SELECT rr.user_id, rr.leg FROM recurring_requests rr
             JOIN users u ON u.id = rr.user_id
             WHERE rr.weekday = ? AND rr.active = 1 AND u.account_type = 'full'"
        );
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
    'auto_finalize_days', 'refresh_reels', 'auto_resolve_tentative_seats',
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
    // Round 160 — Feature Banners' read (see the
    // ================= FEATURE BANNERS ================= section below).
    // Public because the public board (index.html) shows it too and has
    // no login at all; the response has nothing passenger-specific in it.
    'feature_banners',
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
$MORE_FOR_YOU_ACTIONS = ['my_weather', 'my_news', 'my_movies', 'movies_search', 'games_opponents', 'games_matches', 'games_challenge', 'games_respond', 'games_cancel', 'games_move', 'games_state', 'trivia_today', 'trivia_submit', 'grouproom_create', 'grouproom_list', 'grouproom_state', 'grouproom_respond', 'grouproom_start', 'grouproom_cancel', 'grouproom_finish', 'grouproom_trivia_submit', 'grouproom_word_submit',
    // Round 114 — four new free "More for you" additions.
    'my_aqi', 'my_sunmoon', 'my_commute_stats', 'my_puzzle_today', 'puzzle_submit',
    // Round 123 — Essentials (curated daily-need app links).
    'my_essentials',
    // Round 134 — Recipe of the Day.
    'my_recipe_today',
    // Round 136 — Destination of the Day.
    'my_destination_today',
    // Round 141 — Rock-Paper-Scissors' own simultaneous-choice move,
    // Ludo's dice roll (Poll's grouproom_poll_prompts/grouproom_poll_vote
    // removed along with the game itself), and 2048's best-score
    // submit/leaderboard.
    'games_rps_choose', 'grouproom_ludo_roll', 'game2048_submit_score', 'game2048_leaderboard',
    // Round 147 — Trending Reels.
    'my_reels_today',
    // Round 148 — Race's own best-score submit/leaderboard (Chess reuses
    // games_challenge/games_respond/games_cancel/games_move/games_state
    // above as-is, since it's just a fourth game_type on the same shared
    // 1v1 match actions, not new actions of its own).
    'race_submit_score', 'race_leaderboard',
    // Round 154 — "Play vs Computer": Chess's own bot-match starter, and
    // Ludo's own solo-vs-3-bots room starter (grouproom_ludo_roll above
    // already covers every subsequent Ludo action for a vs-bots room —
    // it's just a normal room from that point on, see
    // resolveLudoBotTurns()).
    'games_play_bot', 'grouproom_create_vs_bots',
    // Round 169 — Trending Songs.
    'my_songs_today',
    // Round 170 — "Search for songs to play."
    'songs_search',
    // Round 172 — playlist creation.
    'playlist_create', 'playlist_list', 'playlist_songs', 'playlist_add_song', 'playlist_remove_song', 'playlist_delete',
    // Round 173 — "Play full song" via YouTube.
    'song_youtube_link',
    // Round 192 — segmentation filter chips' cache-only playability check.
    'songs_playability_status',
    // Round 193 — Daily Hits (100 Hindi+Bengali Popular/Trending songs/day).
    'my_daily_hits',
    // Round 195 — E-Library (free public-domain classics, in-app reader).
    'my_library_today', 'library_search', 'library_book_page',
    // Round 198 — Solitaire, Memory Match, Jungle Hopper (solo card/arcade games).
    'solitaire_submit_score', 'solitaire_leaderboard',
    'memory_submit_score', 'memory_leaderboard',
    'platformer_submit_score', 'platformer_leaderboard'];

if (in_array($action, $USER_ACTIONS, true)) {
    requireUser($pdo);
} elseif (in_array($action, $MORE_FOR_YOU_ACTIONS, true)) {
    requireMoreForYouUser($pdo);
} elseif (!in_array($action, $PUBLIC_ACTIONS, true)) {
    requireAdmin();
}

// Round 198 — shared best-score submit/leaderboard helpers for Solitaire,
// Memory Match, and Jungle Hopper, following the exact pattern established
// by 2048/Race. Declared here, before the switch statement, because a
// function declared inside a switch's case body is only ever defined if
// that specific case executes first — these helpers are called from six
// different cases below, so they must exist unconditionally.
function submitGameScore($pdo, $table, $uid, $score) {
    $pdo->prepare(
        "INSERT INTO $table (user_id, best_score) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE best_score = GREATEST(best_score, VALUES(best_score))"
    )->execute([$uid, $score]);
    $stmt = $pdo->prepare("SELECT best_score FROM $table WHERE user_id = ?");
    $stmt->execute([$uid]);
    return (int)$stmt->fetchColumn();
}
function gameLeaderboard($pdo, $table, $uid) {
    $stmt = $pdo->prepare(
        "SELECT s.user_id, u.name, s.best_score FROM $table s
         JOIN users u ON u.id = s.user_id
         WHERE u.account_type = ?
         ORDER BY s.best_score DESC, s.updated_at ASC
         LIMIT 10"
    );
    $stmt->execute([accountTypeOf($pdo, $uid)]);
    $out = array_map(function ($r) use ($uid) {
        return ['name' => $r['name'], 'best_score' => (int)$r['best_score'], 'is_me' => (int)$r['user_id'] === $uid];
    }, $stmt->fetchAll());
    $myBestStmt = $pdo->prepare("SELECT best_score FROM $table WHERE user_id = ?");
    $myBestStmt->execute([$uid]);
    $myBest = $myBestStmt->fetchColumn();
    return ['leaderboard' => $out, 'my_best' => $myBest === false ? 0 : (int)$myBest];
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
        //
        // Round 186 — account_type = 'full' added here. This is a public,
        // unauthenticated endpoint (index.html's not-logged-in "who are
        // you" flow), and it was listing every active user regardless of
        // type — an Entertainment-only registrant's name was reachable
        // here even though they never booked a ride and can't be. Same
        // segregation rule as games_opponents/grouproom_create/
        // add_passenger elsewhere in this file, just applied to the one
        // public-facing name list that had been missed.
        $rows = $pdo->query("SELECT id, name FROM users WHERE active = 1 AND id > 0 AND account_type = 'full' ORDER BY name ASC")->fetchAll();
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
        // Round 181 — Option 1 ("Carpool + More for you") vs Option 2
        // ("Only for Entertainment"). Whitelisted rather than trusted
        // as-is — anything other than the one recognized non-default
        // value falls back to 'full', the safer direction (a stray/typoed
        // value should never silently create an entertainment-only
        // account nobody asked for).
        $accountType = ($input['account_type'] ?? 'full') === 'entertainment' ? 'entertainment' : 'full';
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
            // Always 'full' here, regardless of which option this signup
            // form submitted — being on the admin's own roster already
            // means real carpool involvement, so there's no such thing as
            // an entertainment-only account claiming a roster entry.
            $fields = ['password_hash = ?', 'name = ?', 'account_type = ?'];
            $params = [$hash, $name, 'full'];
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
                $stmt = $pdo->prepare('INSERT INTO users (name, whatsapp_number, password_hash, boarding_point, drop_point, gender, account_type, default_rate, active) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1)');
                $stmt->execute([$name, $whatsapp, $hash, $boarding === '' ? null : $boarding, $drop === '' ? null : $drop, $gender, $accountType]);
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
        $stmt = $pdo->prepare('SELECT id, name, whatsapp_number, boarding_point, drop_point, boarding_lat, boarding_lng, drop_lat, drop_lng, gender, account_type, mfy_update_seen_at FROM users WHERE id = ? AND active = 1');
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
        $driver = $pdo->query('SELECT whatsapp_number, start_point, end_point, upi_vpa, payments_enabled, news_published, entertainment_published, puzzle_published, aqi_published, sunmoon_published, stats_published, essentials_published, recipe_published, destination_published, reels_published, songs_published, library_published, more_for_you_update_text, more_for_you_update_at FROM admin_profile WHERE id = 1')->fetch();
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
            // Round 134 — same flag, for the new Recipe of the Day card.
            $driver['recipe_published'] = (bool)$driver['recipe_published'];
            // Round 136 — same flag, for the new Destination of the Day card.
            $driver['destination_published'] = (bool)$driver['destination_published'];
            // Round 147 — same flag, for the new Trending Reels card.
            $driver['reels_published'] = (bool)$driver['reels_published'];
            // Round 169 — same flag, for the new Trending Songs card.
            $driver['songs_published'] = (bool)$driver['songs_published'];
            // Round 195 — same flag, for the new E-Library card.
            $driver['library_published'] = (bool)$driver['library_published'];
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
    //
    // Round 178 — "essentials...will be based on geolocation and all
    // state government essential app and central government essential
    // app and daily app links should be there category wise." The static
    // ESSENTIAL_APPS list above already covers "daily use, category
    // wise" and most of "central government"; the one thing it
    // structurally can't cover is "YOUR state's own government," since
    // that's a different link for every passenger. Same live-GPS -> state
    // resolution Recipes/Destination/Reels already share
    // (resolveNewsRegion(), defaulting to West Bengal with no live fix)
    // picks which state, and govtDirectoryUrlForState() above turns that
    // into one extra "Government & ID" entry pointing at that state's own
    // official IGOD directory page — appended to the static list rather
    // than replacing any of it, so a passenger with no location
    // permission granted still sees everything except that one row.
    case 'my_essentials': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT essentials_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'apps' => [], 'region' => null]); break; }

        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $region = null;
        if (is_numeric($rawLat) && is_numeric($rawLng) && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180) {
            $region = resolveNewsRegion($pdo, (float)$rawLat, (float)$rawLng);
        }
        $stateName = $region['state'] ?? 'West Bengal';
        $apps = ESSENTIAL_APPS;
        $apps[] = [
            'name' => "Government of $stateName — services directory",
            'category' => 'Government & ID',
            'url' => govtDirectoryUrlForState($stateName),
        ];
        respond([
            'published' => true,
            'apps' => $apps,
            'region' => ['state' => $stateName, 'detected' => $region !== null],
        ]);
        break;
    }

    // Round 114 — today's shared Sudoku puzzle. Returns the puzzle as
    // dealt (0/'' for a blank cell) plus whether this passenger has
    // already solved today's — never the solution itself, which stays
    // server-side for 'puzzle_submit' to check against. Gated behind
    // admin_profile.puzzle_published like the other three new cards.
    // Round 150 — $type ('sudoku', the default, or 'word_sudoku') picks
    // which of the two Daily Puzzle types to return; both share this one
    // publish toggle rather than getting a second one, since to a
    // passenger they're still both just "Daily Puzzle." A word_sudoku
    // response also carries `letters` (today's 9 valid letters, shuffled
    // so their displayed order doesn't just spell the answer out) as a
    // solving aid, and — only once actually solved — `word`, the little
    // reveal payoff (see generateDailyWordSudoku()'s own comment for why
    // the word isn't secretly encoded anywhere in the grid itself).
    case 'my_puzzle_today': {
        $uid = currentMoreForYouUserId($pdo);
        $type = ($input['type'] ?? 'sudoku') === 'word_sudoku' ? 'word_sudoku' : 'sudoku';
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT puzzle_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false]); break; }

        $today = date('Y-m-d');
        $puzzle = getOrCreateDailyPuzzle($pdo, $today, $type);
        $solved = false;
        if ($uid !== null) {
            if (puzzleTypeColumnExists($pdo)) {
                $chk = $pdo->prepare('SELECT 1 FROM puzzle_progress WHERE user_id = ? AND puzzle_date = ? AND puzzle_type = ?');
                $chk->execute([$uid, $today, $type]);
            } else {
                $chk = $pdo->prepare('SELECT 1 FROM puzzle_progress WHERE user_id = ? AND puzzle_date = ?');
                $chk->execute([$uid, $today]);
            }
            $solved = (bool)$chk->fetch();
        }
        $out = ['published' => true, 'date' => $today, 'type' => $type, 'grid' => $puzzle['grid'], 'solved' => $solved];
        if ($type === 'word_sudoku') {
            $letters = str_split((string)$puzzle['word']);
            shuffle($letters);
            $out['letters'] = $letters;
            if ($solved) $out['word'] = $puzzle['word'];
        }
        respond($out);
        break;
    }

    // Round 134, redesigned round 146 — today's recipes for the
    // passenger's own current state. Same admin "preview it, then
    // publish it" gate as every other More-for-you card; same lat/lng-in,
    // resolve-a-state-via-resolveNewsRegion()-with-a-West-Bengal-fallback
    // shape my_destination_today/my_news use — see my_destination_today's
    // own comment for the reasoning. `recipes` is an empty array (not an
    // error) whenever TheMealDB couldn't be reached at all on the first
    // request for today+that state — see getOrCreateDailyRecipes() above.
    case 'my_recipe_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT recipe_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'region' => null, 'recipes' => []]); break; }

        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $region = null;
        if (is_numeric($rawLat) && is_numeric($rawLng) && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180) {
            $region = resolveNewsRegion($pdo, (float)$rawLat, (float)$rawLng);
        }
        $stateName = $region['state'] ?? 'West Bengal';

        $today = date('Y-m-d');
        $recipes = [];
        try {
            $recipes = getOrCreateDailyRecipes($pdo, $today, $stateName);
        } catch (\Throwable $e) {
            // daily_recipes doesn't have the new state_key column yet
            // (migrate_v51.php not run) — same "just show nothing"
            // treatment as every other card backed by a table/column that
            // might not exist yet on an older install.
        }
        respond([
            'published' => true,
            'date' => $today,
            'region' => ['state' => $stateName, 'detected' => $region !== null],
            'recipes' => $recipes,
        ]);
        break;
    }

    // Round 136, redesigned round 140 — today's off-beat destinations for
    // the passenger's own current state. Same admin "preview it, then
    // publish it" gate as every other More-for-you card; same lat/lng-in,
    // resolve-a-state-via-resolveNewsRegion()-with-a-West-Bengal-fallback
    // shape my_news uses just above/below this — see that case's own
    // comment for the reasoning. `destinations` is an empty array (not an
    // error) whenever Wikipedia couldn't be reached, or every attempted
    // title came back unusable, on the first request for today+that state
    // — see getOrCreateDailyDestinations() above.
    case 'my_destination_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT destination_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'region' => null, 'destinations' => []]); break; }

        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $region = null;
        if (is_numeric($rawLat) && is_numeric($rawLng) && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180) {
            $region = resolveNewsRegion($pdo, (float)$rawLat, (float)$rawLng);
        }
        $stateName = $region['state'] ?? 'West Bengal';

        $today = date('Y-m-d');
        $destinations = [];
        try {
            $destinations = getOrCreateDailyDestinations($pdo, $today, $stateName);
        } catch (\Throwable $e) {
            // daily_destinations doesn't have the new state_key column yet
            // (migrate_v48.php not run) — same "just show nothing"
            // treatment as every other card backed by a table/column that
            // might not exist yet on an older install.
        }
        respond([
            'published' => true,
            'date' => $today,
            'region' => ['state' => $stateName, 'detected' => $region !== null],
            'destinations' => $destinations,
        ]);
        break;
    }

    // Round 169 — today's Trending Songs, from Apple's free chart+lookup
    // endpoints (see fetchTrendingSongsFromApple()/getOrCreateDailySongs()
    // above for the full design). Same "admin previews, then publishes"
    // gate as every other More-for-you card, and — like Recipe/Destination
    // above, not Reels/Movies — fetched live on first ask for the date
    // rather than needing a separate cron/config step, since Apple's
    // endpoints need no API key and this is at most two outside calls a
    // day total. Not geo-scoped: it's one same-for-everyone India chart,
    // so no lat/lng input is needed here at all.
    case 'my_songs_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT songs_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'songs' => [], 'fetched_at' => null]); break; }

        $today = date('Y-m-d');
        $songs = [];
        try {
            $songs = getOrCreateDailySongs($pdo, $today);
        } catch (\Throwable $e) {
            // daily_songs table doesn't exist yet (migrate_v58.php not run)
            // — same "just show nothing" treatment as every other card
            // backed by a table that might not exist yet on an older install.
        }
        respond([
            'published' => true,
            'date' => $today,
            'songs' => $songs,
        ]);
        break;
    }

    // Round 193 — "Daily Hits": 100 Hindi+Bengali Popular/Trending songs a
    // day, in their own section (see getOrCreateDailyHits()/
    // fetchDailyHitsFromApple() above for the full design). Deliberately
    // reuses the SAME songs_published gate as 'my_songs_today' above,
    // per the user's own choice — one switch already covers the whole
    // Songs feature and stays on indefinitely once flipped, so this new
    // list needed no separate toggle for the admin to manage.
    case 'my_daily_hits': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT songs_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'songs' => [], 'fetched_at' => null]); break; }

        $today = date('Y-m-d');
        $songs = [];
        try {
            $allHits = getOrCreateDailyHits($pdo, $today);
            // Round 194 — "Daily Hits should be Full length songs only":
            // filtered live against the shared song_youtube_links cache on
            // every request (not baked into the cached list itself), so
            // this naturally fills in over the course of the day as more
            // songs resolve — whether from the optional refresh_daily_hits
            // cron, or just from passengers organically tapping songs
            // elsewhere in the app that happen to overlap with today's
            // picks — without needing to regenerate daily_hits' own cache.
            // See filterSongsToFullLengthOnly() below.
            $songs = filterSongsToFullLengthOnly($pdo, $allHits);
        } catch (\Throwable $e) {
            // daily_hits table doesn't exist yet (migrate_v62.php not run)
            // — same "just show nothing" treatment as my_songs_today above.
        }
        respond([
            'published' => true,
            'date' => $today,
            'songs' => $songs,
        ]);
        break;
    }

    // Round 195 — E-Library's own "For You" shelf: today's LIBRARY_TARGET
    // curated public-domain picks (see fetchDailyLibraryPicks() above),
    // same lazy per-calendar-date cache shape as Daily Hits just above.
    // Its own independent library_published toggle — not reusing Songs'
    // or anything else's, since this is a brand-new top-level "More for
    // you" card, not a sub-view of an existing one.
    case 'my_library_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT library_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'books' => [], 'date' => null]); break; }

        $today = date('Y-m-d');
        $books = [];
        try {
            $books = getOrCreateDailyLibrary($pdo, $today);
        } catch (\Throwable $e) {
            // library_daily table doesn't exist yet (migrate_v63.php not
            // run) — same "just show nothing" treatment as everywhere else.
        }
        // Round 196 — "Add all popular Ebooks on Novels in Bengali,
        // English and will append daily basis": the permanent, ever-
        // growing curated novels collection (see growLibraryCollection()/
        // library_collection above) is grown a little more (if today's
        // small budget hasn't already been used) and merged in AHEAD of
        // the rotating shelf above, deduped by id — per the user's own
        // choice to show both side by side rather than one replacing the
        // other. A failure here (migrate_v64.php not run yet, or a
        // Gutendex hiccup) just means the collection doesn't grow/show
        // this request — the rotating shelf above still works on its own.
        $collection = [];
        try {
            growLibraryCollection($pdo, $today);
            $collection = fetchLibraryCollection($pdo);
        } catch (\Throwable $e) {
        }
        $seenIds = [];
        $merged = [];
        foreach (array_merge($collection, $books) as $b) {
            if (isset($seenIds[$b['id']])) continue;
            $seenIds[$b['id']] = true;
            $merged[] = $b;
        }
        // Round 197 — "as pagination": the merged shelf is sliced into
        // fixed-size pages here (see paginateLibraryShelf() above) rather
        // than handed back all at once, same Prev/Next-with-a-page-
        // indicator shape the in-app reader below already uses for a single
        // book's own pages.
        $pageResult = paginateLibraryShelf($merged, (int)($input['page'] ?? $_GET['page'] ?? 1));
        respond([
            'published' => true,
            'date' => $today,
            'books' => $pageResult['items'],
            'page' => $pageResult['page'],
            'total_pages' => $pageResult['total_pages'],
            'total_books' => $pageResult['total_books'],
        ]);
        break;
    }

    // Round 195 — "search any book," not limited to today's shelf. Same
    // near-identical precedent as movies_search/songs_search: live, never
    // cached, capped to a small result count. copyright=false is still
    // enforced inside gutendexSearchBooks() itself, so a search can never
    // surface anything this app hasn't confirmed is public domain.
    case 'library_search': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT library_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['ok' => true, 'items' => []]); break; }

        $q = trim((string)($input['q'] ?? $_GET['q'] ?? ''));
        if ($q === '') { respond(['ok' => true, 'items' => []]); break; }

        $items = gutendexSearchBooks(['search' => $q], LIBRARY_SEARCH_MAX_RESULTS);
        if ($items === null) { respond(['ok' => false, 'error' => 'search_failed', 'items' => []]); break; }

        logEngagement($pdo, $uid, 'library_search', $q);
        respond(['ok' => true, 'items' => $items]);
        break;
    }

    // Round 195 — the in-app reader itself (the user's explicit choice
    // over linking out to gutenberg.org): hands back one page of a book's
    // already-cleaned plain text at a time, fetching + caching the whole
    // book's text FOREVER the first time anyone anywhere opens it (see
    // getOrCreateLibraryBookText() above) — every page turn after that, by
    // anyone, is a free local read with zero external calls, however many
    // times the book gets reopened by however many passengers.
    case 'library_book_page': {
        $uid = currentMoreForYouUserId($pdo);
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT library_published FROM admin_profile WHERE id = 1')->fetchColumn();
            if (!$published) fail('Not available yet.', 403);
        }

        $gutenbergId = (int)($input['gutenberg_id'] ?? $_GET['gutenberg_id'] ?? 0);
        if ($gutenbergId <= 0) fail('Missing gutenberg_id.');
        $page = max(1, (int)($input['page'] ?? $_GET['page'] ?? 1));

        $book = null;
        try {
            $book = getOrCreateLibraryBookText($pdo, $gutenbergId);
        } catch (\Throwable $e) {
            fail('library_book_cache table not found — run migrate_v63.php first.', 400);
        }
        if ($book === null) { respond(['ok' => false, 'error' => 'text_unavailable']); break; }

        $pages = splitTextIntoPages($book['full_text']);
        $totalPages = count($pages);
        if ($totalPages === 0) { respond(['ok' => false, 'error' => 'text_unavailable']); break; }
        $page = min($page, $totalPages);

        if ($uid !== null && $uid > 0 && $page === 1) {
            // Logged once per book, on its first page only — same
            // "don't spam the engagement log on every single page turn"
            // restraint every other logEngagement call site in this file
            // already follows.
            logEngagement($pdo, $uid, 'library_read', (string)$gutenbergId);
        }

        respond([
            'ok' => true,
            'gutenberg_id' => $gutenbergId,
            'title' => $book['title'],
            'author' => $book['author'],
            'page' => $page,
            'total_pages' => $totalPages,
            'text' => $pages[$page - 1],
        ]);
        break;
    }

    // Round 170 — "I need to search for songs to play," not limited to the
    // default curated playlist above (see 'movies_search' for the near-
    // identical Entertainment precedent this mirrors). A live, on-demand
    // call made while a passenger is actively waiting on a result, so —
    // unlike the playlist above — this is never cached; whatever Apple's
    // Search API returns right now is what's shown. Same admin "preview
    // it, then publish it" gate as every other More-for-you card/action.
    case 'songs_search': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT songs_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['ok' => true, 'items' => []]); break; }

        $q = trim((string)($input['q'] ?? $_GET['q'] ?? ''));
        if ($q === '') { respond(['ok' => true, 'items' => []]); break; }

        $items = appleSearchSongs($q, SONGS_SEARCH_MAX_RESULTS);
        if ($items === null) { respond(['ok' => false, 'error' => 'search_failed', 'items' => []]); break; }

        // Round 192 — live search has no curated source to read a real
        // language from (see guessSongLanguage()'s own comment); this is
        // the one place that's true, since the "For You" playlist above
        // always knows its language for certain from the curated list.
        foreach ($items as &$it) {
            $it['language'] = guessSongLanguage($it['name'], $it['artist_name']);
        }
        unset($it);

        logEngagement($pdo, $uid, 'songs_search', $q);
        respond(['ok' => true, 'items' => $items]);
        break;
    }

    // Round 192 — "segmentaize the songs... 30 seconds songs and full
    // length songs": reports each song's CACHED YouTube-resolution status
    // only — this NEVER triggers a new YouTube lookup itself (that only
    // ever happens from an actual tap, in 'song_youtube_link' above), so
    // the UI can label a whole page of songs "Full length" / "Not on
    // YouTube" / "Not checked yet" for free, with zero extra quota cost —
    // matching the no-extra-cost option the user picked over pre-checking
    // everyone upfront. A song with no cache row at all is "unknown" (not
    // checked yet), never assumed either way.
    case 'songs_playability_status': {
        $ids = $input['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids), fn($v) => $v !== '')));
        $ids = array_slice($ids, 0, 200); // sane cap — well over one page of songs
        if (empty($ids)) { respond(['ok' => true, 'statuses' => new stdClass()]); break; }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT apple_track_id, video_id, not_found FROM song_youtube_links WHERE apple_track_id IN ($placeholders)");
        $stmt->execute($ids);
        $statuses = [];
        foreach ($ids as $id) $statuses[$id] = 'unknown';
        foreach ($stmt->fetchAll() as $row) {
            $statuses[$row['apple_track_id']] = $row['not_found'] ? 'unavailable' : 'full';
        }
        respond(['ok' => true, 'statuses' => $statuses]);
        break;
    }

    // Round 173 — "add YouTube free API for full length songs." A second,
    // separate "Play full song" option next to the existing 30-second
    // preview — see youtubeSearchVideoId()/song_youtube_links above/in
    // schema.sql for the full design. Cache-first: a song already resolved
    // (by anyone, ever) is a free read with no external call at all; only
    // a never-before-tapped song actually reaches YouTube, and whatever
    // that search finds (a real match, or a confirmed no-match) is cached
    // permanently so it's never searched again.
    case 'song_youtube_link': {
        $uid = currentMoreForYouUserId($pdo);
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT songs_published FROM admin_profile WHERE id = 1')->fetchColumn();
            if (!$published) fail('Not available yet.', 403);
        }
        $trackId = trim((string)($input['id'] ?? ''));
        $name = trim((string)($input['name'] ?? ''));
        $artist = trim((string)($input['artist_name'] ?? ''));
        if ($trackId === '' || $name === '') fail('Missing song details.');

        $cached = $pdo->prepare('SELECT video_id, not_found FROM song_youtube_links WHERE apple_track_id = ?');
        $cached->execute([$trackId]);
        $row = $cached->fetch();
        if ($row) {
            respond(['ok' => true, 'video_id' => $row['not_found'] ? null : $row['video_id']]);
            break;
        }

        $youtubeConfigPath = __DIR__ . '/youtube_config.php';
        if (!file_exists($youtubeConfigPath)) { respond(['ok' => false, 'error' => 'not_configured', 'video_id' => null]); break; }
        require $youtubeConfigPath;
        if (empty($YOUTUBE_API_KEY) || $YOUTUBE_API_KEY === 'CHANGE-THIS-TO-YOUR-OWN-FREE-YOUTUBE-API-KEY') {
            respond(['ok' => false, 'error' => 'not_configured', 'video_id' => null]);
            break;
        }

        $videoId = youtubeSearchVideoId(trim($name . ' ' . $artist), $YOUTUBE_API_KEY);
        if ($videoId === null) { respond(['ok' => false, 'error' => 'search_failed', 'video_id' => null]); break; }

        try {
            $pdo->prepare(
                'INSERT INTO song_youtube_links (apple_track_id, video_id, not_found) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE video_id = VALUES(video_id), not_found = VALUES(not_found)'
            )->execute([$trackId, $videoId !== '' ? $videoId : null, $videoId === '' ? 1 : 0]);
        } catch (\Throwable $e) {}

        respond(['ok' => true, 'video_id' => $videoId !== '' ? $videoId : null]);
        break;
    }

    // ---------- Song playlists (round 172) ----------
    // "play, pause, next, previous option and play list creation option
    // will be there." Play/pause/next/previous are entirely client-side
    // (see songsQueue/songsQueueIndex in dashboard.html — there's nothing
    // for the server to do with "which song is currently playing"), but
    // playlist creation needs real storage: a passenger's saved playlists
    // have to survive a page reload and follow them across devices, so
    // this is the one genuinely new piece of server state this round adds
    // — two tables (song_playlists/song_playlist_items, see schema.sql)
    // scoped to currentMoreForYouUserId() exactly like every other piece
    // of per-passenger More-for-you data, so the admin's own preview
    // identity can create/test playlists too, same as it can already play
    // every song.
    //
    // Each playlist item stores a full snapshot of the song (name, artist,
    // artwork, Apple Music link, preview URL) at the moment it was added,
    // rather than a reference back into that day's daily_songs row — the
    // default playlist's content changes every day, so a song a passenger
    // saved last week needs to keep working even after it's long gone
    // from today's daily_songs cache.
    case 'playlist_create': {
        $uid = currentMoreForYouUserId($pdo);
        $name = trim((string)($input['name'] ?? ''));
        if ($name === '') fail('Playlist name is required.');
        if (mb_strlen($name) > 80) $name = mb_substr($name, 0, 80);
        $pdo->prepare('INSERT INTO song_playlists (user_id, name) VALUES (?, ?)')->execute([$uid, $name]);
        respond(['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'name' => $name]);
        break;
    }

    case 'playlist_list': {
        $uid = currentMoreForYouUserId($pdo);
        $rows = $pdo->prepare(
            'SELECT p.id, p.name, p.created_at, COUNT(i.id) AS song_count
             FROM song_playlists p LEFT JOIN song_playlist_items i ON i.playlist_id = p.id
             WHERE p.user_id = ? GROUP BY p.id ORDER BY p.created_at DESC'
        );
        $rows->execute([$uid]);
        $playlists = array_map(function ($r) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'song_count' => (int)$r['song_count'], 'created_at' => $r['created_at']];
        }, $rows->fetchAll());
        respond(['ok' => true, 'playlists' => $playlists]);
        break;
    }

    case 'playlist_songs': {
        $uid = currentMoreForYouUserId($pdo);
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $owns = $pdo->prepare('SELECT id, name FROM song_playlists WHERE id = ? AND user_id = ?');
        $owns->execute([$playlistId, $uid]);
        $playlist = $owns->fetch();
        if (!$playlist) fail('Playlist not found.');

        $rows = $pdo->prepare('SELECT id, song_id, name, artist_name, artwork_url, apple_music_url, preview_url FROM song_playlist_items WHERE playlist_id = ? ORDER BY sort_order ASC, id ASC');
        $rows->execute([$playlistId]);
        $songs = array_map(function ($r) {
            return [
                'item_id' => (int)$r['id'],
                'id' => $r['song_id'],
                'name' => $r['name'],
                'artist_name' => $r['artist_name'],
                'artwork_url' => $r['artwork_url'],
                'apple_music_url' => $r['apple_music_url'],
                'preview_url' => $r['preview_url'],
            ];
        }, $rows->fetchAll());
        respond(['ok' => true, 'id' => (int)$playlist['id'], 'name' => $playlist['name'], 'songs' => $songs]);
        break;
    }

    case 'playlist_add_song': {
        $uid = currentMoreForYouUserId($pdo);
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $song = $input['song'] ?? null;
        if (!is_array($song) || empty($song['id']) || empty($song['name'])) fail('Missing song details.');

        $owns = $pdo->prepare('SELECT id FROM song_playlists WHERE id = ? AND user_id = ?');
        $owns->execute([$playlistId, $uid]);
        if (!$owns->fetch()) fail('Playlist not found.');

        // Adding a song already in this playlist is a harmless no-op
        // (matches how a passenger would expect "Add to playlist" on a
        // song that's already there to behave) rather than a duplicate row.
        $dup = $pdo->prepare('SELECT 1 FROM song_playlist_items WHERE playlist_id = ? AND song_id = ?');
        $dup->execute([$playlistId, (string)$song['id']]);
        if ($dup->fetch()) { respond(['ok' => true, 'already_added' => true]); break; }

        $ord = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) FROM song_playlist_items WHERE playlist_id = ?');
        $ord->execute([$playlistId]);
        $nextOrder = (int)$ord->fetchColumn() + 1;

        $pdo->prepare('INSERT INTO song_playlist_items (playlist_id, song_id, name, artist_name, artwork_url, apple_music_url, preview_url, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $playlistId,
                (string)$song['id'],
                (string)$song['name'],
                (string)($song['artist_name'] ?? ''),
                $song['artwork_url'] ?? null,
                $song['apple_music_url'] ?? null,
                $song['preview_url'] ?? null,
                $nextOrder,
            ]);
        respond(['ok' => true]);
        break;
    }

    case 'playlist_remove_song': {
        $uid = currentMoreForYouUserId($pdo);
        $itemId = (int)($input['item_id'] ?? 0);
        // Ownership enforced via a join, not a separate lookup — a
        // passenger can only ever remove an item from a playlist that's
        // actually their own.
        $stmt = $pdo->prepare(
            'DELETE i FROM song_playlist_items i JOIN song_playlists p ON p.id = i.playlist_id
             WHERE i.id = ? AND p.user_id = ?'
        );
        $stmt->execute([$itemId, $uid]);
        respond(['ok' => true]);
        break;
    }

    case 'playlist_delete': {
        $uid = currentMoreForYouUserId($pdo);
        $playlistId = (int)($input['playlist_id'] ?? 0);
        $pdo->prepare('DELETE FROM song_playlists WHERE id = ? AND user_id = ?')->execute([$playlistId, $uid]);
        respond(['ok' => true]);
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
    // Round 150 — same shape for Word Sudoku ($type = 'word_sudoku'),
    // just comparing letters case-insensitively (a passenger's keyboard
    // might send lowercase) instead of digits, and echoing back today's
    // word once solved so the frontend can show the little reveal without
    // a second round trip.
    case 'puzzle_submit': {
        $uid = currentMoreForYouUserId($pdo);
        $today = date('Y-m-d');
        $type = ($input['type'] ?? 'sudoku') === 'word_sudoku' ? 'word_sudoku' : 'sudoku';
        $attempt = $input['grid'] ?? null;
        if (!is_array($attempt) || count($attempt) !== 9) fail('Invalid submission.');

        $puzzle = getOrCreateDailyPuzzle($pdo, $today, $type);
        if ($type === 'word_sudoku') {
            $normalize = fn($grid) => array_map(fn($row) => array_map(fn($v) => strtoupper((string)$v), (array)$row), $grid);
            $correct = ($normalize($attempt) == $normalize($puzzle['solution']));
        } else {
            $correct = ($attempt == $puzzle['solution']);
        }
        if ($correct && $uid !== null) {
            if (puzzleTypeColumnExists($pdo)) {
                $pdo->prepare('INSERT INTO puzzle_progress (user_id, puzzle_date, puzzle_type) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE user_id = user_id')
                    ->execute([$uid, $today, $type]);
            } else {
                $pdo->prepare('INSERT INTO puzzle_progress (user_id, puzzle_date) VALUES (?, ?) ON DUPLICATE KEY UPDATE user_id = user_id')
                    ->execute([$uid, $today]);
            }
        }
        $out = ['correct' => $correct];
        if ($correct && $type === 'word_sudoku') $out['word'] = $puzzle['word'];
        respond($out);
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
            $decoded = json_decode($r['items_json'], true);
            if (!is_array($decoded)) $decoded = [];
            // Round 133 changed items_json's shape from a plain array to
            // {items, coming_soon} (coming_soon always empty for
            // webseries). A row cached by the pre-round-133 code is still
            // the old plain-array shape until the next scheduled
            // refresh_movies run overwrites it — treated here as "items,
            // no coming_soon yet" rather than showing nothing at all in
            // the meantime.
            if (isset($decoded[0]) && !isset($decoded['items'])) $decoded = ['items' => $decoded, 'coming_soon' => []];
            $out[$r['scope']] = [
                'items' => is_array($decoded['items'] ?? null) ? $decoded['items'] : [],
                'coming_soon' => is_array($decoded['coming_soon'] ?? null) ? $decoded['coming_soon'] : [],
                'fetched_at' => $r['fetched_at'],
            ];
        }
        foreach ($out as $scope => $val) {
            if ($val === null) $out[$scope] = ['items' => [], 'coming_soon' => [], 'fetched_at' => null];
        }
        respond($out);
        break;
    }

    // Round 133 — "Search any title," not limited to this week's cached
    // picks. Every other Entertainment read is served from movies_cache,
    // refreshed once a day by the scheduler (see 'refresh_movies' below);
    // a passenger's search is inherently open-ended (there's no way to
    // pre-cache "whatever anyone might type"), so this is the one place
    // Entertainment calls TMDB live, on demand. Capped to a small number
    // of results so one search can't turn into a slow page load. Reuses
    // tmdbEnrichTitle() — the same per-title enrichment the daily refresh
    // uses — so a search result looks and behaves exactly like a title
    // from the regular lists (poster, rating, trailer, cast, platform).
    case 'movies_search': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT entertainment_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['ok' => true, 'items' => []]); break; }

        $moviesConfigPath = __DIR__ . '/movies_config.php';
        if (!file_exists($moviesConfigPath)) { respond(['ok' => false, 'error' => 'not_configured', 'items' => []]); break; }
        require $moviesConfigPath;
        if (empty($TMDB_API_KEY) || $TMDB_API_KEY === 'CHANGE-THIS-TO-YOUR-OWN-FREE-TMDB-API-KEY') {
            respond(['ok' => false, 'error' => 'not_configured', 'items' => []]);
            break;
        }

        $q = trim((string)($input['q'] ?? $_GET['q'] ?? ''));
        if ($q === '') { respond(['ok' => true, 'items' => []]); break; }

        $data = tmdbGet('/search/multi', ['query' => $q, 'include_adult' => 'false', 'region' => 'IN'], $TMDB_API_KEY);
        if ($data === null) { respond(['ok' => false, 'error' => 'search_failed', 'items' => []]); break; }

        $items = [];
        foreach (($data['results'] ?? []) as $r) {
            if (count($items) >= ENTERTAINMENT_SEARCH_MAX_RESULTS) break;
            $mediaType = $r['media_type'] ?? '';
            if (!in_array($mediaType, ['movie', 'tv'], true)) continue; // skip people/collections — not a title to watch
            if (empty($r['id'])) continue;
            $titleField = $mediaType === 'movie' ? 'title' : 'name';
            $dateField = $mediaType === 'movie' ? 'release_date' : 'first_air_date';
            $langCode = (string)($r['original_language'] ?? '');
            $enrich = tmdbEnrichTitle($mediaType, (int)$r['id'], $TMDB_API_KEY) ?? [];
            $items[] = [
                'tmdb_id' => (int)$r['id'],
                'media_type' => $mediaType,
                'title' => (string)($r[$titleField] ?? ''),
                'language' => $langCode,
                'language_label' => ENTERTAINMENT_LANGUAGES[$langCode] ?? strtoupper($langCode),
                'overview' => briefText($r['overview'] ?? ''),
                'poster_url' => !empty($r['poster_path']) ? TMDB_IMAGE_BASE . $r['poster_path'] : null,
                'release_date' => (string)($r[$dateField] ?? ''),
                'platform_label' => $enrich['platform_label'] ?? null,
                'platform_type' => $enrich['platform_type'] ?? null,
                'genres' => $enrich['genres'] ?? [],
                'rating' => $enrich['rating'] ?? null,
                'vote_count' => $enrich['vote_count'] ?? null,
                'runtime_minutes' => $enrich['runtime_minutes'] ?? null,
                'trailer_key' => $enrich['trailer_key'] ?? null,
                'cast' => $enrich['cast'] ?? [],
            ];
        }
        logEngagement($pdo, $uid, 'entertainment_search', $q);
        respond(['ok' => true, 'items' => $items]);
        break;
    }

    // Round 147 — reads whatever refresh_reels last cached — never
    // fetches YouTube live (a passenger's own dashboard load should never
    // wait on an outside service it doesn't control). Same admin
    // "preview it, then publish it" gate every other More-for-you card
    // uses; an empty items array (never an error) covers every "nothing
    // to show yet" case alike — not configured, migration not run, or a
    // refresh that's simply never happened — exactly like my_movies above.
    case 'my_reels_today': {
        $uid = currentMoreForYouUserId($pdo);
        $published = true;
        if ($uid !== null && $uid > 0) {
            $published = (bool)$pdo->query('SELECT reels_published FROM admin_profile WHERE id = 1')->fetchColumn();
        }
        if (!$published) { respond(['published' => false, 'items' => [], 'fetched_at' => null, 'region' => null]); break; }

        // Same geo-to-state resolution Recipes/Destinations/News already
        // share — live GPS → state, falling back to West Bengal with no
        // fix — used here only to pick which language bucket to lead
        // with, not to fetch anything live (that's refresh_reels' job).
        $rawLat = $input['lat'] ?? null;
        $rawLng = $input['lng'] ?? null;
        $region = null;
        if (is_numeric($rawLat) && is_numeric($rawLng) && abs((float)$rawLat) <= 90 && abs((float)$rawLng) <= 180) {
            $region = resolveNewsRegion($pdo, (float)$rawLat, (float)$rawLng);
        }
        $stateName = $region['state'] ?? 'West Bengal';
        [$stateLang, $stateLangLabel] = reelsLanguageForState($stateName);
        // Regional language first, Hindi then English fill the rest — the
        // same "own region first, broader fallback after" shape Recipes'
        // own/national-padding tiers already use. Deduped so a Hindi-belt
        // state (where "regional" already IS Hindi) doesn't double up.
        $tierLangs = array_values(array_unique([$stateLang, 'hi', 'en']));

        $byLanguage = [];
        $fetchedAt = null;
        try {
            $row = $pdo->query('SELECT items_json, fetched_at FROM reels_cache ORDER BY id DESC LIMIT 1')->fetch();
            if ($row) {
                $decoded = json_decode($row['items_json'], true);
                $byLanguage = is_array($decoded) ? $decoded : [];
                $fetchedAt = $row['fetched_at'];
            }
        } catch (PDOException $e) {
            // reels_cache doesn't exist yet (migrate_v52.php not run) —
            // same "just show nothing" treatment as an empty table.
        }

        $items = [];
        $seenIds = [];
        foreach ($tierLangs as $lang) {
            foreach (($byLanguage[$lang] ?? []) as $item) {
                if (count($items) >= REELS_COUNT) break 2;
                $vid = $item['video_id'] ?? null;
                if ($vid === null || isset($seenIds[$vid])) continue;
                $seenIds[$vid] = true;
                $item['language_label'] = LANGUAGE_LABELS[$item['language'] ?? ''] ?? ucfirst((string)($item['language'] ?? ''));
                $items[] = $item;
            }
        }

        respond([
            'published' => true,
            'items' => $items,
            'fetched_at' => $fetchedAt,
            'region' => ['state' => $stateName, 'detected' => $region !== null, 'language_label' => $stateLangLabel],
        ]);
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
        // Round 147 — found while testing Trending Reels: this whitelist was
        // never updated after round 114/123/134/136 added their own "More
        // for you" cards (puzzle, aqi, sunmoon, stats, essentials, recipe,
        // destination), even though dashboard.html's ENGAGEMENT_SECTIONS set
        // (derived from DASH_SCREEN_TITLES) already believed all of them were
        // tracked — every open of any of those cards has been silently
        // failing this check with "Invalid section" ever since, so none of
        // it ever reached the admin's Engagement/App Analytics tabs. Fixed
        // here by deriving this list from the same places dashboard.html's
        // own ENGAGEMENT_SECTIONS does, rather than a second hand-kept list
        // that can drift out of sync again.
        // Round 169 — added 'songs' for the new Trending Songs card, same
        // reasoning as this list's own round-147 fix comment above.
        $validSections = ['weather', 'news', 'games', 'entertainment', 'today', 'payment', 'bookings', 'partner', 'book', 'more', 'profile', 'weathersky', 'puzzle', 'aqi', 'sunmoon', 'stats', 'essentials', 'recipe', 'destination', 'reels', 'songs'];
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
        // Round 181 — Option 1 ("Carpool + More for you") and Option 2
        // ("Only for Entertainment") accounts never see each other as
        // opponents, here or anywhere else in Games Zone/Group Rooms/
        // leaderboards — see accountTypeOf()'s own comment in auth.php.
        $myType = accountTypeOf($pdo, $uid);
        // id > 0 is belt-and-suspenders here — the admin's two shadow rows
        // (ids -1/-2) already have no whatsapp_number, so they'd never
        // match anyway — but this keeps that exclusion explicit rather
        // than incidental.
        $stmt = $pdo->prepare(
            "SELECT id, name FROM users
             WHERE active = 1 AND id > 0 AND id != ? AND account_type = ? AND whatsapp_number IS NOT NULL AND whatsapp_number != ''
             ORDER BY name"
        );
        $stmt->execute([$uid, $myType]);
        $rows = $stmt->fetchAll();
        // online first (round 143) — the whole point of showing this here
        // is to make who's actually around to play right now easy to spot,
        // so an online passenger shouldn't be buried alphabetically below
        // a dozen offline ones. Ties stay alphabetical within each group.
        $online = onlineUserIds($pdo);
        $opponents = array_map(function ($r) use ($online) {
            return ['id' => (int)$r['id'], 'name' => $r['name'], 'online' => isset($online[(int)$r['id']])];
        }, $rows);
        usort($opponents, function ($a, $b) {
            if ($a['online'] !== $b['online']) return $a['online'] ? -1 : 1;
            return strcasecmp($a['name'], $b['name']);
        });
        respond(['opponents' => $opponents]);
        break;
    }

    // Every match (pending invite sent/received, active, or completed) of
    // ONE game type this passenger is part of, newest-first — feeds that
    // game's own hub screen match list. Round 141 added the game_type
    // filter (defaulting to 'tictactoe' for any old cached frontend code
    // that doesn't send one yet) once Connect 4/RPS started sharing this
    // same table — without it, a passenger's Tic-Tac-Toe hub would also
    // list their Connect 4 and RPS matches mixed in.
    case 'games_matches': {
        $uid = currentMoreForYouUserId($pdo);
        $gameType = (string)($input['game_type'] ?? 'tictactoe');
        if (!array_key_exists($gameType, GAME_TYPE_LABELS)) fail('Invalid game type.');
        $stmt = $pdo->prepare(
            "SELECT m.id, m.status, m.board, m.turn_user_id, m.result, m.created_at, m.updated_at,
                    m.player1_id, m.player2_id, u1.name AS player1_name, u2.name AS player2_name
             FROM game_matches m
             JOIN users u1 ON u1.id = m.player1_id
             JOIN users u2 ON u2.id = m.player2_id
             WHERE m.game_type = ? AND (m.player1_id = ? OR m.player2_id = ?)
             ORDER BY m.updated_at DESC
             LIMIT 30"
        );
        $stmt->execute([$gameType, $uid, $uid]);
        $online = onlineUserIds($pdo);
        $out = array_map(function ($m) use ($uid, $online) {
            $isPlayer1 = (int)$m['player1_id'] === $uid;
            $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];
            return [
                'id' => (int)$m['id'],
                'status' => $m['status'],
                'board' => $m['board'],
                'my_symbol' => $isPlayer1 ? 'X' : 'O',
                'opponent_name' => $isPlayer1 ? $m['player2_name'] : $m['player1_name'],
                // round 143 — so a passenger can see, right on their own
                // matches list, whether the opponent they're waiting on
                // (or who's waiting on them) is actually in the app now.
                'opponent_online' => isset($online[$opponentId]),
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

    // Starts a new pending match and notifies the opponent in-app — the
    // invite always shows up in their own matches list and fires a push,
    // same as every other passenger-to-passenger nudge in this app now
    // uses (see the comment below on why no WhatsApp number changes
    // hands). One open (pending or active) match of THIS SAME game type
    // per pair at a time in either direction — round 141 added a
    // game_type filter to that check when Connect 4/RPS joined Tic-Tac-
    // Toe on this one shared table, so an open Tic-Tac-Toe match with
    // someone no longer blocks also challenging them to Connect 4.
    case 'games_challenge': {
        $uid = currentMoreForYouUserId($pdo);
        $opponentId = (int)($input['opponent_id'] ?? 0);
        $gameType = (string)($input['game_type'] ?? 'tictactoe');
        if (!array_key_exists($gameType, GAME_TYPE_LABELS)) fail('Invalid game type.');
        if ($opponentId <= 0 || $opponentId === $uid) fail('Pick a valid opponent.');

        $oppStmt = $pdo->prepare('SELECT id, name, whatsapp_number, account_type FROM users WHERE id = ? AND active = 1');
        $oppStmt->execute([$opponentId]);
        $opponent = $oppStmt->fetch();
        if (!$opponent) fail('That passenger is not available to challenge.', 404);
        // Round 181 — server-side half of the Games Zone segregation (the
        // opponent picker in games_opponents above already only ever lists
        // same-type users, but a request straight to this action could
        // still name a cross-type id directly, so this is the real
        // enforcement, not just a UI nicety).
        if ($opponent['account_type'] !== accountTypeOf($pdo, $uid)) fail('That passenger is not available to challenge.', 404);

        $existing = $pdo->prepare(
            "SELECT id FROM game_matches
             WHERE game_type = ? AND status IN ('pending','active')
             AND ((player1_id = ? AND player2_id = ?) OR (player1_id = ? AND player2_id = ?))"
        );
        $existing->execute([$gameType, $uid, $opponentId, $opponentId, $uid]);
        if ($existing->fetch()) fail('You already have an open ' . GAME_TYPE_LABELS[$gameType] . " match with {$opponent['name']} — finish or cancel that one first.", 409);

        $meStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $meStmt->execute([$uid]);
        $myName = $meStmt->fetchColumn() ?: 'A fellow passenger';

        $initialBoard = $gameType === 'connect4' ? str_repeat('-', CONNECT4_ROWS * CONNECT4_COLS) : str_repeat('-', 9);
        // Chess (round 148) doesn't use the shared `board` column at all
        // (same reasoning as rps) — its real position lives in its own
        // chess_state JSON column instead, seeded with the standard
        // starting position. NULL for every other game type.
        $initialChessState = $gameType === 'chess' ? json_encode(chessInitialState()) : null;
        $pdo->prepare("INSERT INTO game_matches (game_type, player1_id, player2_id, status, board, chess_state) VALUES (?, ?, ?, 'pending', ?, ?)")
            ->execute([$gameType, $uid, $opponentId, $initialBoard, $initialChessState]);
        $matchId = (int)$pdo->lastInsertId();

        $typeLabel = GAME_TYPE_LABELS[$gameType];
        logEngagement($pdo, $uid, 'games', "{$gameType}_challenge_sent");
        sendPushToUser($pdo, $opponentId, "🎮 $typeLabel challenge", "$myName challenged you to a game! Open More for you > Games to accept.");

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
            'game_type' => $gameType,
            'opponent_name' => $opponent['name'],
            'my_name' => $myName,
        ]);
        break;
    }

    // "Play vs Computer" (round 154 — "chess... can be played with
    // registered players and automated machine also"). Unlike
    // games_challenge above, this never goes through 'pending' — a bot
    // doesn't need to accept an invite — so the match is created already
    // 'active', with the human always player1/White (matching
    // games_respond's own "player1 always moves first" rule) and the
    // reserved chess bot always player2/Black. Tapping "Play vs Computer"
    // again while one is already open simply hands back that same match
    // rather than erroring or starting a second one, so there's no need
    // for a separate "resume" affordance in the UI.
    case 'games_play_bot': {
        $uid = currentMoreForYouUserId($pdo);
        $gameType = (string)($input['game_type'] ?? 'chess');
        // Only Chess gets a 1v1 computer opponent for now — Tic-Tac-Toe/
        // Connect 4/Rock-Paper-Scissors weren't part of this round's own
        // request, and Ludo's vs-computer mode is a room-level thing (see
        // grouproom_create_vs_bots below) rather than this 1v1 challenge
        // flow, since Ludo's normal shape is 4-6 players, not 2.
        if ($gameType !== 'chess') fail('Playing vs computer is only available for Chess right now.');

        $existing = $pdo->prepare(
            "SELECT id FROM game_matches WHERE game_type = 'chess' AND status = 'active' AND player1_id = ? AND player2_id = ?"
        );
        $existing->execute([$uid, CHESS_BOT_USER_ID]);
        $openId = $existing->fetchColumn();
        if ($openId) {
            respond(['ok' => true, 'match_id' => (int)$openId, 'game_type' => 'chess', 'resumed' => true]);
            break;
        }

        $initialChessState = json_encode(chessInitialState());
        $pdo->prepare(
            "INSERT INTO game_matches (game_type, player1_id, player2_id, status, board, chess_state, turn_user_id) VALUES ('chess', ?, ?, 'active', ?, ?, ?)"
        )->execute([$uid, CHESS_BOT_USER_ID, str_repeat('-', 9), $initialChessState, $uid]);
        $matchId = (int)$pdo->lastInsertId();
        logEngagement($pdo, $uid, 'games', 'chess_vs_bot_started');
        respond(['ok' => true, 'match_id' => $matchId, 'game_type' => 'chess', 'resumed' => false]);
        break;
    }

    // Only the challenged passenger (player2) may accept/decline their
    // own pending invite. Fully generic across game types — nothing here
    // depends on which one this match actually is.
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

        $typeLabel = GAME_TYPE_LABELS[$m['game_type']] ?? 'game';
        if ($accept) {
            // player1 always "moves" first — for rps that just means both
            // players can submit their round-1 choice right away rather
            // than one waiting on a turn, so turn_user_id being set to
            // player1_id here is harmless (grouproom_rps_choose never
            // reads it) rather than something rps needs to special-case.
            $pdo->prepare("UPDATE game_matches SET status = 'active', turn_user_id = player1_id WHERE id = ?")->execute([$matchId]);
            logEngagement($pdo, $uid, 'games', "{$m['game_type']}_challenge_accepted");
            sendPushToUser($pdo, (int)$m['player1_id'], '🎮 Challenge accepted', "Your $typeLabel match has started" . ($m['game_type'] === 'rps' ? '!' : ' — your move!'));
        } else {
            $pdo->prepare("UPDATE game_matches SET status = 'declined' WHERE id = ?")->execute([$matchId]);
            logEngagement($pdo, $uid, 'games', "{$m['game_type']}_challenge_declined");
        }
        respond(['ok' => true]);
        break;
    }

    // Withdraws a pending invite the current passenger sent, or forfeits
    // (the other player wins outright) an active match either player is
    // in — a casual "time pass" game should always have a clean way out
    // rather than leaving a match stuck open forever. Fully generic.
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
            $typeLabel = GAME_TYPE_LABELS[$m['game_type']] ?? 'game';
            $result = $isPlayer1 ? 'player2_win' : 'player1_win';
            $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];
            $pdo->prepare("UPDATE game_matches SET status = 'completed', result = ?, turn_user_id = NULL WHERE id = ?")
                ->execute([$result, $matchId]);
            logEngagement($pdo, $uid, 'games', "{$m['game_type']}_match_forfeited");
            sendPushToUser($pdo, $opponentId, "🎮 $typeLabel", 'Your opponent forfeited — you win this round!');
            respond(['ok' => true]);
            break;
        }
        fail('This match cannot be cancelled.', 409);
        break;
    }

    // A single move — validated server-side regardless of what the
    // frontend thinks the board looks like (whose turn it actually is,
    // that the match is actually active, that the square/column is
    // actually legal), so a stale/out-of-sync client can never corrupt a
    // match. Round 141 split this into a per-game-type branch once
    // Connect 4 joined Tic-Tac-Toe here — the two need genuinely different
    // move semantics (a column that gravity-drops a piece vs. a specific
    // empty cell) and win-checks, so forcing them through identical code
    // would have meant more special-casing than just branching once up
    // front. Rock-Paper-Scissors doesn't use this action at all — it has
    // no "board position" concept — see games_rps_choose below instead.
    case 'games_move': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);

        $stmt = $pdo->prepare('SELECT * FROM game_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        if (!in_array($m['game_type'], ['tictactoe', 'connect4', 'chess'], true)) fail('This match does not take moves this way.');
        if ($m['status'] !== 'active') fail('This match is not active.', 409);
        if ((int)$m['turn_user_id'] !== $uid) fail("It's not your turn.", 409);

        $isPlayer1 = (int)$m['player1_id'] === $uid;
        $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];

        // Chess (round 148) is handled entirely separately from here down
        // — checkmate/stalemate/draw detection genuinely doesn't fit the
        // shared "$winner is X/O/draw/null" shape below, so this branch
        // computes and persists everything itself and returns directly
        // rather than falling through to that shared code.
        if ($m['game_type'] === 'chess') {
            $from = (int)($input['from'] ?? -1);
            $to = (int)($input['to'] ?? -1);
            $promotion = strtolower((string)($input['promotion'] ?? 'q'));
            if (!in_array($promotion, ['q', 'r', 'b', 'n'], true)) $promotion = 'q';
            if ($from < 0 || $from > 63 || $to < 0 || $to > 63) fail('Invalid square.');

            $state = json_decode((string)$m['chess_state'], true);
            if (!is_array($state)) fail('This chess game could not be loaded — try again.', 500);
            $myColor = $isPlayer1 ? 'w' : 'b';
            $piece = $state['board'][$from] ?? '.';
            if ($piece === '.' || chessColorOf($piece) !== $myColor) fail('Pick one of your own pieces.');

            $chosen = null;
            foreach (chessLegalMovesForSquare($state, $from) as $mv) {
                if ($mv['to'] === $to && (($mv['flag'] ?? '') !== 'promo' || ($mv['promo'] ?? 'q') === $promotion)) { $chosen = $mv; break; }
            }
            if (!$chosen) fail('That move is not legal.', 409);

            $applied = chessApplyLegalMove($state, $from, $to, $chosen, $myColor);
            $newState = $applied['state'];
            $oppInCheck = $applied['opp_in_check'];
            $endNote = $applied['end_note'];
            $result = $applied['result'] === null ? null : (
                $applied['result'] === 'draw' ? 'draw' : ($isPlayer1 ? 'player1_win' : 'player2_win')
            );

            // Round 154 — "Play vs Computer": if the opponent on this match
            // is the reserved chess bot (see CHESS_BOT_USER_ID) and the
            // human's own move didn't just end the game, the bot plays its
            // reply immediately, right here in the same request — via
            // chessPickBotMove()/chessApplyLegalMove(), the exact same
            // rules-engine the human's move above just went through — so
            // the passenger never has to wait on or separately poll for
            // it. No push notifications in this branch at all: there's no
            // second person to notify, and the human already has this
            // match open in front of them.
            if ($result === null && $opponentId === CHESS_BOT_USER_ID) {
                $botColor = $newState['turn']; // always the opposite of $myColor
                $botMove = chessPickBotMove($newState, $botColor);
                if ($botMove !== null) {
                    $botApplied = chessApplyLegalMove($newState, $botMove['from'], $botMove['to'], $botMove, $botColor);
                    $newState = $botApplied['state'];
                    if ($botApplied['result'] !== null) {
                        // The bot is always player2 (see games_play_bot) —
                        // 'win' from its own move means player2_win.
                        $result = $botApplied['result'] === 'draw' ? 'draw' : 'player2_win';
                        $endNote = $botApplied['end_note'];
                    }
                }
                // else: bot somehow has no legal move without the game
                // already having ended above — shouldn't happen, but if it
                // ever does, the human's own move result (null) just stands
                // and it becomes a very unusual "waiting" state rather than
                // a hard error.
            }

            $newStateJson = json_encode($newState);
            if ($result !== null) {
                $pdo->prepare("UPDATE game_matches SET chess_state = ?, status = 'completed', result = ?, turn_user_id = NULL WHERE id = ?")
                    ->execute([$newStateJson, $result, $matchId]);
                logEngagement($pdo, $uid, 'games', 'chess_match_completed:' . ($result === 'draw' ? 'draw' : ($result === ($isPlayer1 ? 'player1_win' : 'player2_win') ? 'won' : 'lost')));
                if ($opponentId !== CHESS_BOT_USER_ID) {
                    sendPushToUser($pdo, $opponentId, '♟️ Chess', $result === 'draw' ? "It's a draw ($endNote)!" : 'You lost this round — want a rematch?');
                }
            } else {
                $pdo->prepare('UPDATE game_matches SET chess_state = ?, turn_user_id = ? WHERE id = ?')
                    ->execute([$newStateJson, $opponentId === CHESS_BOT_USER_ID ? $uid : $opponentId, $matchId]);
                if ($opponentId !== CHESS_BOT_USER_ID) {
                    sendPushToUser($pdo, $opponentId, '♟️ Your move', 'Your Chess opponent just moved' . ($oppInCheck ? ' — check!' : '') . ' — your turn!');
                }
            }
            respond(['ok' => true]);
            break;
        }

        $mySymbol = $isPlayer1 ? 'X' : 'O';
        $board = $m['board'];
        $typeLabel = GAME_TYPE_LABELS[$m['game_type']];

        if ($m['game_type'] === 'connect4') {
            $col = (int)($input['column'] ?? -1);
            if ($col < 0 || $col >= CONNECT4_COLS) fail('Invalid column.');
            $row = connect4DropRow($board, $col);
            if ($row === null) fail('That column is already full.', 409);
            $board[$row * CONNECT4_COLS + $col] = $mySymbol;
            $winner = connect4Winner($board);
        } else {
            $position = (int)($input['position'] ?? -1);
            if ($position < 0 || $position > 8) fail('Invalid board position.');
            if ($board[$position] !== '-') fail('That square is already taken.', 409);
            $board[$position] = $mySymbol;
            $winner = tictactoeWinner($board);
        }

        if ($winner === 'draw') {
            $pdo->prepare("UPDATE game_matches SET board = ?, status = 'completed', result = 'draw', turn_user_id = NULL WHERE id = ?")
                ->execute([$board, $matchId]);
            logEngagement($pdo, $uid, 'games', "{$m['game_type']}_match_completed:draw");
            sendPushToUser($pdo, $opponentId, "🎮 $typeLabel", "It's a draw!");
        } elseif ($winner === 'X' || $winner === 'O') {
            $result = ($winner === 'X') ? 'player1_win' : 'player2_win';
            $pdo->prepare("UPDATE game_matches SET board = ?, status = 'completed', result = ?, turn_user_id = NULL WHERE id = ?")
                ->execute([$board, $result, $matchId]);
            logEngagement($pdo, $uid, 'games', "{$m['game_type']}_match_completed:won");
            sendPushToUser($pdo, $opponentId, "🎮 $typeLabel", 'You lost this round — want a rematch?');
        } else {
            $pdo->prepare('UPDATE game_matches SET board = ?, turn_user_id = ? WHERE id = ?')
                ->execute([$board, $opponentId, $matchId]);
            sendPushToUser($pdo, $opponentId, '🎮 Your move', "Your $typeLabel opponent just moved — your turn!");
        }
        respond(['ok' => true]);
        break;
    }

    // Rock-Paper-Scissors' own "move" (round 141) — both players submit
    // simultaneously rather than alternating turns, so this doesn't touch
    // turn_user_id at all. First-to-2-round-wins takes the match (best of
    // 3); each round's choices are cleared back to NULL the instant both
    // are in and the round is scored, so a player can never see the
    // opponent's already-submitted choice before making their own — this
    // action only ever tells the caller their OWN choice was recorded,
    // never the opponent's, and grouproom_state (via games_state below)
    // only reveals a round's outcome after it's actually been scored.
    case 'games_rps_choose': {
        $uid = currentMoreForYouUserId($pdo);
        $matchId = (int)($input['match_id'] ?? 0);
        $choice = (string)($input['choice'] ?? '');
        if (!array_key_exists($choice, RPS_BEATS)) fail('Pick rock, paper, or scissors.');

        $stmt = $pdo->prepare('SELECT * FROM game_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $m = $stmt->fetch();
        if (!$m) fail('Match not found.', 404);
        if ($m['game_type'] !== 'rps') fail('This match is not Rock-Paper-Scissors.');
        if ($m['status'] !== 'active') fail('This match is not active.', 409);
        $isPlayer1 = (int)$m['player1_id'] === $uid;
        if (!$isPlayer1 && (int)$m['player2_id'] !== $uid) fail('Not your match.', 403);

        $myColumn = $isPlayer1 ? 'player1_choice' : 'player2_choice';
        $oppColumn = $isPlayer1 ? 'player2_choice' : 'player1_choice';
        if ($m[$myColumn] !== null) fail('You already chose this round — waiting for your opponent.', 409);

        $opponentId = $isPlayer1 ? (int)$m['player2_id'] : (int)$m['player1_id'];

        if ($m[$oppColumn] === null) {
            // First of the two to choose this round — just record it and
            // wait; nothing else to score yet.
            $pdo->prepare("UPDATE game_matches SET $myColumn = ? WHERE id = ?")->execute([$choice, $matchId]);
            sendPushToUser($pdo, $opponentId, '🪨📄✂️ Your move', 'Your Rock-Paper-Scissors opponent has chosen — your turn!');
            respond(['ok' => true, 'waiting' => true]);
            break;
        }

        // Both choices are in — score this round right now.
        $myChoice = $choice;
        $oppChoice = $m[$oppColumn];
        $p1Choice = $isPlayer1 ? $myChoice : $oppChoice;
        $p2Choice = $isPlayer1 ? $oppChoice : $myChoice;
        $verdict = $isPlayer1 ? rpsRoundWinner($myChoice, $oppChoice) : rpsRoundWinner($oppChoice, $myChoice);
        // $verdict is from player1's perspective: 1 = player1 won this round.
        $p1Rounds = (int)$m['player1_rounds_won'] + ($verdict === 1 ? 1 : 0);
        $p2Rounds = (int)$m['player2_rounds_won'] + ($verdict === -1 ? 1 : 0);

        if ($p1Rounds >= 2 || $p2Rounds >= 2) {
            $result = $p1Rounds > $p2Rounds ? 'player1_win' : 'player2_win';
            $pdo->prepare(
                "UPDATE game_matches SET player1_choice = NULL, player2_choice = NULL,
                 last_round_player1_choice = ?, last_round_player2_choice = ?,
                 player1_rounds_won = ?, player2_rounds_won = ?, status = 'completed', result = ?, turn_user_id = NULL
                 WHERE id = ?"
            )->execute([$p1Choice, $p2Choice, $p1Rounds, $p2Rounds, $result, $matchId]);
            logEngagement($pdo, $uid, 'games', 'rps_match_completed:won');
            sendPushToUser($pdo, $opponentId, '🪨📄✂️ Rock-Paper-Scissors', 'The match is over — check the result!');
        } else {
            $pdo->prepare(
                "UPDATE game_matches SET player1_choice = NULL, player2_choice = NULL,
                 last_round_player1_choice = ?, last_round_player2_choice = ?,
                 player1_rounds_won = ?, player2_rounds_won = ?, rps_round = rps_round + 1
                 WHERE id = ?"
            )->execute([$p1Choice, $p2Choice, $p1Rounds, $p2Rounds, $matchId]);
            sendPushToUser($pdo, $opponentId, '🪨📄✂️ Round result', 'That round is scored — open the match for the next one!');
        }
        logEngagement($pdo, $uid, 'games', 'rps_round_played');
        respond(['ok' => true, 'waiting' => false, 'my_choice' => $myChoice, 'opponent_choice' => $oppChoice]);
        break;
    }

    // Polled every couple of seconds by the frontend while a match
    // screen is open — this app runs on plain shared PHP/MySQL hosting
    // with no live/websocket connection available, so fast polling is
    // what actually stands in for "real-time" here; see the project doc
    // for the full reasoning. Shared by all three 1v1 game types; the
    // rps-specific fields are simply ignored by Tic-Tac-Toe/Connect 4's
    // own rendering and vice versa.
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
        $out = [
            'id' => (int)$m['id'],
            'game_type' => $m['game_type'],
            'status' => $m['status'],
            'board' => $m['board'],
            'my_symbol' => $isPlayer1 ? 'X' : 'O',
            'opponent_name' => $isPlayer1 ? $m['player2_name'] : $m['player1_name'],
            'is_my_turn' => $m['turn_user_id'] !== null && (int)$m['turn_user_id'] === $uid,
            'result' => $m['result'],
            'i_won' => $m['result'] === null ? null : (
                ($m['result'] === 'player1_win' && $isPlayer1) || ($m['result'] === 'player2_win' && !$isPlayer1)
            ),
        ];
        if ($m['game_type'] === 'rps') {
            $myColumn = $isPlayer1 ? 'player1_choice' : 'player2_choice';
            $oppColumn = $isPlayer1 ? 'player2_choice' : 'player1_choice';
            $out['my_rounds_won'] = $isPlayer1 ? (int)$m['player1_rounds_won'] : (int)$m['player2_rounds_won'];
            $out['opponent_rounds_won'] = $isPlayer1 ? (int)$m['player2_rounds_won'] : (int)$m['player1_rounds_won'];
            $out['rps_round'] = (int)$m['rps_round'];
            // Never leak the opponent's choice while a round is still
            // being decided — only that this player has (or hasn't)
            // chosen yet themselves, which is enough for the UI to show
            // "waiting for them" without revealing anything.
            $out['i_have_chosen'] = $m[$myColumn] !== null;
            // What happened in the most recently COMPLETED round — see
            // last_round_player1_choice's own schema comment for why this
            // can't just be read off player1_choice/player2_choice
            // themselves (those are already back to NULL for the next
            // round the moment this round is scored).
            $out['my_last_choice'] = $isPlayer1 ? $m['last_round_player1_choice'] : $m['last_round_player2_choice'];
            $out['opponent_last_choice'] = $isPlayer1 ? $m['last_round_player2_choice'] : $m['last_round_player1_choice'];
        }
        if ($m['game_type'] === 'chess') {
            $state = json_decode((string)$m['chess_state'], true);
            $out['my_color'] = $isPlayer1 ? 'w' : 'b';
            $out['chess_state'] = $state;
            // Whoever's turn it actually is right now — not necessarily
            // this passenger — so the frontend can show "you're in check"
            // vs "they're in check" without needing its own board logic.
            $out['in_check'] = is_array($state) ? chessInCheck($state['board'], $state['turn']) : false;
        }
        respond($out);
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

    // ---------------- Group games: Trivia Room / Word Chain / Ludo (round 91; Poll replaced by Ludo round 141) ----------------
    // Small, invite-only (4-6 passenger) group games under the Games hub,
    // alongside the 1v1 games above. All three share game_rooms/
    // game_room_players for invite+lobby handling; only the "active room"
    // gameplay differs per type (see trivia_room_answers/word_chain_words
    // below, and game_room_players.ludo_position/game_rooms.ludo_last_roll
    // for Ludo, which — unlike the other two — needed no extra table at
    // all). Same in-app-only invite pattern as games_challenge above, and
    // the same polling-based "live" updates (no websocket/persistent
    // process on this hosting).

    // Creates a new room and invites the chosen passengers — mirrors
    // games_challenge's shape (returns each invitee's WhatsApp number so
    // the frontend can offer an optional wa.me nudge per invitee; the
    // in-app push below always fires regardless of that choice).
    case 'grouproom_create': {
        $uid = currentMoreForYouUserId($pdo);
        $roomType = (string)($input['room_type'] ?? '');
        if (!array_key_exists($roomType, GROUP_ROOM_TYPE_LABELS)) fail('Invalid game type.');

        $inviteIds = array_values(array_unique(array_map('intval', is_array($input['invite_user_ids'] ?? null) ? $input['invite_user_ids'] : [])));
        $inviteIds = array_values(array_filter($inviteIds, function ($id) use ($uid) { return $id > 0 && $id !== $uid; }));
        if (count($inviteIds) < 3) fail('Invite at least 3 other passengers (a room needs at least 4 players including you).');
        if (count($inviteIds) > 5) fail('A room can have at most 6 players — invite up to 5 others.');

        $placeholders = implode(',', array_fill(0, count($inviteIds), '?'));
        // Round 181 — account_type = ? here is the server-side half of the
        // same Games Zone/Group Room segregation as games_challenge above:
        // the invite picker (games_opponents) already only ever lists
        // same-type users, but this is the real enforcement against a
        // request that names a cross-type id directly.
        $myType = accountTypeOf($pdo, $uid);
        $invStmt = $pdo->prepare("SELECT id, name, whatsapp_number FROM users WHERE id IN ($placeholders) AND active = 1 AND account_type = ?");
        $invStmt->execute(array_merge($inviteIds, [$myType]));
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
        }
        // word_chain/ludo need no config at all — word_chain simply plays
        // the next word once the room is active, and Ludo's whole state
        // (each player's own lane position, the last roll) lives on
        // game_rooms/game_room_players directly rather than in config_json
        // (see their own schema.sql comments) since it needs to keep
        // changing turn by turn, unlike trivia's fixed one-time question
        // pick above.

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

        $typeLabel = GROUP_ROOM_TYPE_LABELS[$roomType];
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

    // "Play solo vs Computer" (round 154 — "ludo... can be played with
    // registered players and automated machine also"). grouproom_create
    // above needs at least 3 other real passengers to invite; this instead
    // starts a Ludo room immediately, already 'active', seated with this
    // passenger plus all 3 reserved Ludo bots (see LUDO_BOT_USER_IDS) —
    // no invite/accept wait at all, since a bot always "accepts" instantly.
    // Turn order is shuffled exactly like grouproom_start's own normal
    // "everyone joined, host starts the room" path, so a bot can end up
    // going first — resolveLudoBotTurns() right at the end handles that
    // the same way it handles every other bot turn.
    case 'grouproom_create_vs_bots': {
        $uid = currentMoreForYouUserId($pdo);
        $roomType = (string)($input['room_type'] ?? 'ludo');
        // Only Ludo gets a vs-computer room for now — Trivia already has
        // its own solo Daily Trivia elsewhere in Games, and Word Chain has
        // no sensible single "next word" a bot could contribute.
        if ($roomType !== 'ludo') fail('Playing vs computer is only available for Ludo right now.');

        $pdo->prepare(
            "INSERT INTO game_rooms (room_type, host_id, status, max_players, config_json, started_at) VALUES ('ludo', ?, 'active', 4, '{}', NOW())"
        )->execute([$uid]);
        $roomId = (int)$pdo->lastInsertId();

        $seats = array_merge([$uid], LUDO_BOT_USER_IDS);
        shuffle($seats);
        $insStmt = $pdo->prepare("INSERT INTO game_room_players (room_id, user_id, status, turn_order, responded_at) VALUES (?, ?, 'joined', ?, NOW())");
        foreach ($seats as $i => $seatUserId) {
            $insStmt->execute([$roomId, $seatUserId, $i]);
        }
        $pdo->prepare('UPDATE game_rooms SET turn_user_id = ? WHERE id = ?')->execute([$seats[0], $roomId]);

        logEngagement($pdo, $uid, 'games', 'grouproom_ludo_vs_bots_started');
        resolveLudoBotTurns($pdo, $roomId); // in case a bot drew the first turn
        respond(['ok' => true, 'room_id' => $roomId, 'room_type' => 'ludo']);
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
    // above) — trivia doesn't need a turn at all, since every player
    // answers independently and simultaneously.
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
        if ($room['room_type'] === 'word_chain' || $room['room_type'] === 'ludo') {
            shuffle($joined);
            $orderStmt = $pdo->prepare('UPDATE game_room_players SET turn_order = ? WHERE id = ?');
            foreach ($joined as $i => $p) {
                $orderStmt->execute([$i, $p['id']]);
            }
            $turnUserId = (int)$joined[0]['user_id'];
        }

        $pdo->prepare("UPDATE game_rooms SET status = 'active', started_at = NOW(), turn_user_id = ? WHERE id = ?")
            ->execute([$turnUserId, $roomId]);

        $typeLabel = GROUP_ROOM_TYPE_LABELS[$room['room_type']];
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

    // Host-only: force-completes an active room. Trivia normally auto-
    // completes on its own once everyone's answered (see
    // grouproom_trivia_submit below), and Ludo the moment someone reaches
    // home (see grouproom_ludo_roll below), but Word Chain has no natural
    // end condition, so this is its only way to finish — and it doubles as
    // an "end it early" escape hatch for the other two.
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

        // Defensive (round 154) — normally a bot's turn is already fully
        // resolved by the time this is polled (grouproom_ludo_roll and
        // grouproom_create_vs_bots both call this themselves), but this is
        // a cheap no-op the moment nothing's actually due, so it costs
        // nothing to also catch it here rather than risk a room ever
        // looking stuck on a turn only the server can take.
        if ($room['room_type'] === 'ludo') {
            resolveLudoBotTurns($pdo, $roomId);
            $room = loadGroupRoom($pdo, $roomId); // re-read — may have just changed
        }

        $hostStmt = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $hostStmt->execute([$room['host_id']]);
        $hostName = $hostStmt->fetchColumn() ?: '—';

        $playersStmt = $pdo->prepare(
            "SELECT p.user_id, p.status, p.score, p.turn_order, p.ludo_position, u.name FROM game_room_players p
             JOIN users u ON u.id = p.user_id WHERE p.room_id = ? ORDER BY p.id ASC"
        );
        $playersStmt->execute([$roomId]);
        $online = onlineUserIds($pdo);
        $players = array_map(function ($p) use ($online) {
            return [
                'user_id' => (int)$p['user_id'], 'name' => $p['name'], 'status' => $p['status'],
                'score' => (int)$p['score'], 'turn_order' => $p['turn_order'] !== null ? (int)$p['turn_order'] : null,
                // Ludo only (round 141) — every other room type ignores this.
                'ludo_position' => (int)$p['ludo_position'],
                // round 143 — who's actually in the app right now, so a
                // room mid-lobby or mid-game can show at a glance who's
                // likely to respond soon versus who's stepped away.
                'online' => isset($online[(int)$p['user_id']]),
            ];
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
        } elseif ($room['room_type'] === 'ludo') {
            $out['is_my_turn'] = $room['turn_user_id'] !== null && (int)$room['turn_user_id'] === $uid;
            $out['last_roll'] = $room['ludo_last_roll'] !== null ? (int)$room['ludo_last_roll'] : null;
            $out['last_roller_id'] = $room['ludo_last_roller_id'] !== null ? (int)$room['ludo_last_roller_id'] : null;
            $out['home_position'] = LUDO_HOME_POSITION;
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

    // Rolls the die for whoever's turn it is (round 141) — see
    // game_room_players.ludo_position's own schema comment for the full
    // simplified-rules writeup this implements: -1 needs a 6 to enter the
    // board at position 0; otherwise the roll simply advances this
    // player's own private-lane position, landing exactly on
    // LUDO_HOME_POSITION finishes (an overshoot is no move at all, same as
    // real Ludo's "exact count to finish" rule); rolling a 6 grants
    // another roll (turn_user_id is left unchanged) unless that roll was
    // also the winning one. First player to reach home wins the room
    // outright — this is a race, not "wait for everyone to finish."
    case 'grouproom_ludo_roll': {
        $uid = currentMoreForYouUserId($pdo);
        $roomId = (int)($input['room_id'] ?? 0);

        $room = loadGroupRoom($pdo, $roomId);
        if (!$room) fail('Room not found.', 404);
        if ($room['room_type'] !== 'ludo') fail('This room is not Ludo.');
        if ($room['status'] !== 'active') fail('This room is not active.', 409);
        if ((int)$room['turn_user_id'] !== $uid) fail("It's not your turn.", 409);

        $player = groupRoomPlayerRow($pdo, $roomId, $uid);
        if (!$player || $player['status'] !== 'joined') fail('You are not playing in this room.', 403);

        $roll = random_int(1, 6);
        $position = (int)$player['ludo_position'];
        $finished = false;

        if ($position < 0) {
            if ($roll === 6) $position = 0;
            // else: still waiting at base — needs a 6 to enter at all.
        } else {
            $target = $position + $roll;
            if ($target === LUDO_HOME_POSITION) {
                $position = $target;
                $finished = true;
            } elseif ($target < LUDO_HOME_POSITION) {
                $position = $target;
            }
            // else: overshot home — stays exactly where it was.
        }

        $pdo->prepare('UPDATE game_room_players SET ludo_position = ? WHERE id = ?')->execute([$position, $player['id']]);
        $pdo->prepare('UPDATE game_rooms SET ludo_last_roll = ?, ludo_last_roller_id = ? WHERE id = ?')->execute([$roll, $uid, $roomId]);

        $joined = groupRoomJoinedPlayers($pdo, $roomId);
        $extraTurn = ($roll === 6) && !$finished;

        if ($finished) {
            $pdo->prepare("UPDATE game_rooms SET status = 'completed', completed_at = NOW(), turn_user_id = NULL WHERE id = ?")->execute([$roomId]);
            // 'score' has no natural meaning for a race — reused here
            // purely as a "this player won" marker so renderGroupRoomResults
            // can pick out the winner the same way it already reads score
            // for Trivia/Word Chain, without a whole extra column just for
            // Ludo's own results screen.
            $pdo->prepare('UPDATE game_room_players SET score = 1 WHERE id = ?')->execute([$player['id']]);
            logEngagement($pdo, $uid, 'games', 'grouproom_ludo_won');
            foreach ($joined as $p) {
                if ((int)$p['user_id'] === $uid) continue;
                sendPushToUser($pdo, (int)$p['user_id'], '🎲 Ludo', 'The race is over — someone made it home!');
            }
        } elseif (!$extraTurn) {
            $order = array_values(array_map(function ($p) { return (int)$p['user_id']; }, $joined));
            $idx = array_search($uid, $order, true);
            $nextUserId = $order[($idx + 1) % count($order)];
            $pdo->prepare('UPDATE game_rooms SET turn_user_id = ? WHERE id = ?')->execute([$nextUserId, $roomId]);
            sendPushToUser($pdo, $nextUserId, '🎲 Your turn', "It's your turn to roll in Ludo.");
        }
        // else: rolled a 6 without finishing — same player's turn again,
        // turn_user_id left untouched, no push needed (they're already here).

        // Round 154 — if this human's roll just handed the turn to one of
        // the reserved Ludo bots (see LUDO_BOT_USER_IDS), let it (and any
        // further bots after it) play out immediately, right here in the
        // same request, rather than leaving this passenger looking at a
        // room stuck on a turn nobody but the server can take.
        resolveLudoBotTurns($pdo, $roomId);

        logEngagement($pdo, $uid, 'games', 'grouproom_ludo_rolled');
        respond(['ok' => true, 'roll' => $roll, 'position' => $position, 'extra_turn' => $extraTurn, 'finished' => $finished]);
        break;
    }

    // ---------------- 2048 (round 141) ----------------
    // A solo puzzle played entirely client-side — sliding/merging tiles on
    // a 4x4 grid needs no opponent and no shared state to keep in sync, so
    // (unlike every other game on this page) there's no per-move server
    // round trip at all. The only thing the server needs to know is each
    // passenger's own best score, purely so a small all-passengers
    // leaderboard can exist — see game_2048_scores' own schema.sql
    // comment.
    case 'game2048_submit_score': {
        $uid = currentMoreForYouUserId($pdo);
        $score = (int)($input['score'] ?? -1);
        if ($score < 0) fail('Invalid score.');
        // Only ever raises this passenger's own best — a lower score this
        // game than a previous best is simply not recorded rather than
        // treated as an error, since submitting after every game (win or
        // not) is what lets the leaderboard below stay current.
        $pdo->prepare(
            'INSERT INTO game_2048_scores (user_id, best_score) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE best_score = GREATEST(best_score, VALUES(best_score))'
        )->execute([$uid, $score]);
        $bestStmt = $pdo->prepare('SELECT best_score FROM game_2048_scores WHERE user_id = ?');
        $bestStmt->execute([$uid]);
        logEngagement($pdo, $uid, 'games', '2048_played');
        respond(['ok' => true, 'best_score' => (int)$bestStmt->fetchColumn()]);
        break;
    }

    // Top 10 best scores across every registered passenger, for a little
    // friendly bragging-rights competition — same "casual time pass"
    // spirit as everything else on this page, nothing riding on it.
    case 'game2048_leaderboard': {
        $uid = currentMoreForYouUserId($pdo);
        // Round 181 — same Games Zone segregation as games_opponents/
        // games_challenge above: an Option 1 and an Option 2 account never
        // see each other, including on a leaderboard.
        $stmt = $pdo->prepare(
            "SELECT s.user_id, u.name, s.best_score FROM game_2048_scores s
             JOIN users u ON u.id = s.user_id
             WHERE u.account_type = ?
             ORDER BY s.best_score DESC, s.updated_at ASC
             LIMIT 10"
        );
        $stmt->execute([accountTypeOf($pdo, $uid)]);
        $rows = $stmt->fetchAll();
        $out = array_map(function ($r) use ($uid) {
            return ['name' => $r['name'], 'best_score' => (int)$r['best_score'], 'is_me' => (int)$r['user_id'] === $uid];
        }, $rows);
        $myBestStmt = $pdo->prepare('SELECT best_score FROM game_2048_scores WHERE user_id = ?');
        $myBestStmt->execute([$uid]);
        $myBest = $myBestStmt->fetchColumn();
        respond(['leaderboard' => $out, 'my_best' => $myBest === false ? 0 : (int)$myBest]);
        break;
    }

    // ---------------- Race (round 148) ----------------
    // A second solo, entirely client-side game (same reasoning as 2048
    // above) — dodging traffic in an endless lane-runner needs no
    // opponent and no per-frame server round trip, so the server's only
    // job, same shape as game2048_submit_score/game2048_leaderboard, is
    // remembering each passenger's own best score for a small shared
    // leaderboard. See game_race_scores' own schema.sql comment.
    case 'race_submit_score': {
        $uid = currentMoreForYouUserId($pdo);
        $score = (int)($input['score'] ?? -1);
        if ($score < 0) fail('Invalid score.');
        $pdo->prepare(
            'INSERT INTO game_race_scores (user_id, best_score) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE best_score = GREATEST(best_score, VALUES(best_score))'
        )->execute([$uid, $score]);
        $bestStmt = $pdo->prepare('SELECT best_score FROM game_race_scores WHERE user_id = ?');
        $bestStmt->execute([$uid]);
        logEngagement($pdo, $uid, 'games', 'race_played');
        respond(['ok' => true, 'best_score' => (int)$bestStmt->fetchColumn()]);
        break;
    }

    case 'race_leaderboard': {
        $uid = currentMoreForYouUserId($pdo);
        // Round 181 — same Games Zone segregation as game2048_leaderboard above.
        $stmt = $pdo->prepare(
            "SELECT s.user_id, u.name, s.best_score FROM game_race_scores s
             JOIN users u ON u.id = s.user_id
             WHERE u.account_type = ?
             ORDER BY s.best_score DESC, s.updated_at ASC
             LIMIT 10"
        );
        $stmt->execute([accountTypeOf($pdo, $uid)]);
        $rows = $stmt->fetchAll();
        $out = array_map(function ($r) use ($uid) {
            return ['name' => $r['name'], 'best_score' => (int)$r['best_score'], 'is_me' => (int)$r['user_id'] === $uid];
        }, $rows);
        $myBestStmt = $pdo->prepare('SELECT best_score FROM game_race_scores WHERE user_id = ?');
        $myBestStmt->execute([$uid]);
        $myBest = $myBestStmt->fetchColumn();
        respond(['leaderboard' => $out, 'my_best' => $myBest === false ? 0 : (int)$myBest]);
        break;
    }

    // ---------------- Round 198: Solitaire / Memory Match / Jungle Hopper ----------------
    // Three more solo, entirely client-side games (same reasoning as 2048/
    // Race above) — see this round's project-doc entry for why Jungle
    // Hopper is an original platformer rather than literally "Mario"
    // (a trademarked, copyrighted character). submitGameScore()/
    // gameLeaderboard() are defined above, before this switch statement
    // (a function declared inside a switch's case is only ever defined if
    // that exact case executes first — defining shared helpers any of
    // several cases can call has to happen outside the switch entirely).
    case 'solitaire_submit_score': {
        $uid = currentMoreForYouUserId($pdo);
        $score = (int)($input['score'] ?? -1);
        if ($score < 0) fail('Invalid score.');
        $best = submitGameScore($pdo, 'game_solitaire_scores', $uid, $score);
        logEngagement($pdo, $uid, 'games', 'solitaire_played');
        respond(['ok' => true, 'best_score' => $best]);
        break;
    }
    case 'solitaire_leaderboard': {
        $uid = currentMoreForYouUserId($pdo);
        respond(gameLeaderboard($pdo, 'game_solitaire_scores', $uid));
        break;
    }
    case 'memory_submit_score': {
        $uid = currentMoreForYouUserId($pdo);
        $score = (int)($input['score'] ?? -1);
        if ($score < 0) fail('Invalid score.');
        $best = submitGameScore($pdo, 'game_memory_scores', $uid, $score);
        logEngagement($pdo, $uid, 'games', 'memory_played');
        respond(['ok' => true, 'best_score' => $best]);
        break;
    }
    case 'memory_leaderboard': {
        $uid = currentMoreForYouUserId($pdo);
        respond(gameLeaderboard($pdo, 'game_memory_scores', $uid));
        break;
    }
    case 'platformer_submit_score': {
        $uid = currentMoreForYouUserId($pdo);
        $score = (int)($input['score'] ?? -1);
        if ($score < 0) fail('Invalid score.');
        $best = submitGameScore($pdo, 'game_platformer_scores', $uid, $score);
        logEngagement($pdo, $uid, 'games', 'platformer_played');
        respond(['ok' => true, 'best_score' => $best]);
        break;
    }
    case 'platformer_leaderboard': {
        $uid = currentMoreForYouUserId($pdo);
        respond(gameLeaderboard($pdo, 'game_platformer_scores', $uid));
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
        // Round 187 — the hard server-side stop for an Entertainment-only
        // account trying to request a ride at all. Round 181/186 already
        // blocked every screen and matching feature that could link one
        // account type to another, but this specific action was reachable
        // a different way: index.html (the public board) has its own
        // "Request a seat" flow, calls this same action, and has no idea
        // account types even exist — it never gated the button on
        // anything but "is someone logged in." A logged-in Entertainment
        // account visiting the public board (e.g. via dashboard.html's own
        // "← Public board" link) could otherwise still submit a real seat
        // request here even with every other screen correctly hidden.
        // index.html and dashboard.html were both also updated this round
        // to stop that link/flow from ever being reachable in the first
        // place, but per the user's own "at any cost" instruction, the
        // real guarantee has to live here, not in what a screen chooses to
        // show — this fails the request outright regardless of which
        // screen or direct API call it came from.
        if (accountTypeOf($pdo, $uid) === 'entertainment') {
            fail('Entertainment-only accounts can\'t request rides — this account isn\'t registered for carpool.', 403);
        }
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

        $dayCheck = $pdo->prepare('SELECT id, kc_cancelled, ck_cancelled, kc_time, ck_time FROM days WHERE date = ? AND published = 1');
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
        // Round 156 — see legHasDeparted()'s own comment above. Only checked
        // for a fresh 'new' request: a same-day leg's own departure time
        // having already passed is exactly the "trip already ended" case
        // reported. A 'modify'/'cancel' ticket against an already-confirmed
        // trip is deliberately left alone here — the admin still needs a
        // way to hear about a real same-day problem (a no-show dispute, a
        // fare correction) even after the ride itself has left.
        if ($type === 'new' && legHasDeparted($date, $dayRow[$leg . '_time'])) {
            fail('This trip has already left — you can no longer request a seat on it.', 409);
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

        // Round 139 — "whether this passenger already requested for the
        // specific date... if yes double request will not send to Admin."
        // One pending request per user/date/leg/type at a time — this used
        // to only guard modify/cancel tickets (resubmitting one while the
        // last was still unreviewed would clutter the Requests queue), but
        // a brand-new 'new' request had no equivalent check at all: the
        // dashboard's own bulk "Request a seat" list already disables a
        // checkbox once that leg is confirmed/cancelled, but nothing
        // stopped a second identical request while the first was merely
        // still *pending* — a stray double-click, a stale second tab, or a
        // direct API call bypassing the UI entirely could all queue a
        // genuine duplicate for the admin to review. This check is the
        // fast, friendly path; it can't fully close a true race between
        // two simultaneous submissions (e.g. two browser tabs on the same
        // account, both reading "not pending yet" before either INSERT
        // lands) — the `uniq_pending_request` generated-column index added
        // in migrate_v47.php/schema.sql is what actually guarantees that
        // at the database level, caught below as a duplicate-key error.
        $dupe = $pdo->prepare("SELECT id FROM requests WHERE user_id = ? AND date = ? AND leg = ? AND type = ? AND status = 'pending'");
        $dupe->execute([$uid, $date, $leg, $type]);
        if ($dupe->fetch()) {
            fail($type === 'new' ? 'You already have a pending request for this trip.' : 'You already have a pending change request for this trip.', 409);
        }

        try {
            $stmt = $pdo->prepare('INSERT INTO requests (user_id, date, leg, type, note) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([$uid, $date, $leg, $type, $note === '' ? null : $note]);
        } catch (\PDOException $e) {
            // 23000 = integrity constraint violation. On an install that's
            // run migrate_v47.php, this is uniq_pending_request catching
            // the genuine race described above; on one that hasn't yet,
            // nothing enforces it at the database level, so this branch
            // simply never fires there.
            if ($e->getCode() === '23000') {
                fail($type === 'new' ? 'You already have a pending request for this trip.' : 'You already have a pending change request for this trip.', 409);
            }
            throw $e;
        }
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
        // Round 187 — same reasoning as my_request_create's own guard
        // above: a recurring "book me every <weekday>" rule is just a
        // delayed ride request (applyRecurringRequests() below turns it
        // into a real one every time a matching day is published), so it
        // needs the exact same account-type stop an immediate request
        // just got.
        if (accountTypeOf($pdo, $uid) === 'entertainment') {
            fail('Entertainment-only accounts can\'t set up ride requests — this account isn\'t registered for carpool.', 403);
        }
        $weekday = $input['weekday'] ?? '';
        $leg = $input['leg'] ?? '';
        if (!in_array($weekday, $GLOBALS['WEEKDAY_KEYS'], true) || !in_array($leg, ['kc', 'ck'], true)) {
            fail('Invalid weekday or leg.');
        }
        $active = !empty($input['active']) ? 1 : 0;
        // Round 203 — recurring bookings were removed from the passenger
        // side (see applyRecurringRequests()): switching a rule OFF is still
        // allowed, but nothing can switch one ON any more.
        if ($active) fail('Recurring bookings are no longer available.', 410);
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
        // Round 134 — same idea, for the new Recipe of the Day card.
        $recipePublished = null;
        // Round 136 — same idea, for the new Destination of the Day card.
        $destinationPublished = null;
        // Round 147 — same idea, for the new Trending Reels card.
        $reelsPublished = null;
        // Round 169 — same idea, for the new Trending Songs card.
        $songsPublished = null;
        // Round 195 — same idea, for the new E-Library card.
        $libraryPublished = null;
        if (isAdmin()) {
            $flags = $pdo->query('SELECT news_published, entertainment_published, puzzle_published, aqi_published, sunmoon_published, stats_published, essentials_published, recipe_published, destination_published, reels_published, songs_published, library_published FROM admin_profile WHERE id = 1')->fetch();
            if ($flags) {
                $newsPublished = (bool)$flags['news_published'];
                $entertainmentPublished = (bool)$flags['entertainment_published'];
                $puzzlePublished = (bool)$flags['puzzle_published'];
                $aqiPublished = (bool)$flags['aqi_published'];
                $sunmoonPublished = (bool)$flags['sunmoon_published'];
                $statsPublished = (bool)$flags['stats_published'];
                $essentialsPublished = (bool)$flags['essentials_published'];
                $recipePublished = (bool)$flags['recipe_published'];
                $destinationPublished = (bool)$flags['destination_published'];
                $reelsPublished = (bool)$flags['reels_published'];
                $songsPublished = (bool)$flags['songs_published'];
                $libraryPublished = (bool)$flags['library_published'];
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
            'recipe_published' => $recipePublished,
            'destination_published' => $destinationPublished,
            'reels_published' => $reelsPublished,
            'songs_published' => $songsPublished,
            'library_published' => $libraryPublished,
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
        // Round 199 fix — same old '8.30 - 6.00' literal as save_defaults
        // above (see normalizeTimeOrDefault()'s comment); admin.html's
        // "Add day" form always sends a real picked "H:MM AM/PM" string so
        // this fallback should never actually fire in practice, but it's
        // fixed here too so nothing can ever write that garbage again.
        $kcTime = normalizeTimeOrDefault($input['kc_time'] ?? '', '8:30 AM');
        $ckTime = normalizeTimeOrDefault($input['ck_time'] ?? '', '6:00 PM');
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
        // Round 152 — split from one whole-day flag into one per leg (see
        // kc_roster_finalized/ck_roster_finalized in schema.sql). $leg is
        // now required, matching how set_trip_cancelled/update_day_time
        // already take a leg for the same reason: a day's two rides are
        // independent.
        $id = (int)($input['id'] ?? 0);
        $leg = $input['leg'] ?? '';
        if (!$id || !in_array($leg, ['kc', 'ck'], true)) fail('Missing id or leg.');
        $value = !empty($input['value']) ? 1 : 0;
        $col = $leg === 'kc' ? 'kc_roster_finalized' : 'ck_roster_finalized';
        $pdo->prepare("UPDATE days SET $col = ? WHERE id = ?")->execute([$value, $id]);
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
        // Round 152 — finalizes both legs of every published day; a bulk
        // "just confirm everything now" action has no reason to leave one
        // leg behind the other.
        $n = $pdo->exec(
            'UPDATE days SET kc_roster_finalized = 1, ck_roster_finalized = 1
             WHERE published = 1 AND (kc_roster_finalized = 0 OR ck_roster_finalized = 0)'
        );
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
            $u = $pdo->prepare('SELECT id, name, default_rate, account_type FROM users WHERE id = ?');
            $u->execute([$userId]);
            $user = $u->fetch();
            if (!$user) fail('Unknown passenger.');
            // Round 181 — an Option 2 ("Only for Entertainment") account
            // explicitly opted out of carpool booking at signup; the Users
            // & rates dropdown this user_id comes from already excludes
            // these (see the users_for_board-style listing in admin.html),
            // but this is the real enforcement against a request that
            // names one directly.
            if ($user['account_type'] === 'entertainment') fail('This person registered for Entertainment only — they cannot be added to a ride.');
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
            // Round 199 fix — this used to fall back to '8.30 - 6.00', the
            // old pre-time-picker shared-range format (see
            // normalizeTimeOrDefault()'s comment above); admin.html's own
            // picker always sends a real "H:MM AM/PM" string, but this
            // whole-week payload includes every weekday on every single
            // save (see saveDefaults() in admin.html), so any weekday the
            // admin hadn't touched yet used to get silently rewritten with
            // that garbage just from editing a DIFFERENT weekday. Falling
            // back to the same sane defaults normalizeTimeOrDefault() (and
            // admin.html's own KC_TIME_DEFAULT/CK_TIME_DEFAULT) already use
            // elsewhere means an untouched weekday now gets a real,
            // WhatsApp-safe time instead.
            $kcTime = normalizeTimeOrDefault($def['kc_time'] ?? '', '8:30 AM');
            $ckTime = normalizeTimeOrDefault($def['ck_time'] ?? '', '6:00 PM');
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
            // normalizeTimeOrDefault() — belt-and-braces alongside the
            // save_defaults and migrate_v67.php fixes, so a day minted from
            // a weekday default that's still carrying the old '8.30 - 6.00'
            // garbage (e.g. before migrate_v67.php has been run on this
            // install) gets a real, WhatsApp-safe time instead of
            // propagating the garbage into yet another row.
            $kcTime = normalizeTimeOrDefault($def['kc_time'], '8:30 AM');
            $ckTime = normalizeTimeOrDefault($def['ck_time'], '6:00 PM');
            $insert->execute([$d->format('Y-m-d'), $kcTime, $ckTime]);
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
        // Round 134 — same pattern, for the new Recipe of the Day card.
        if (array_key_exists('recipe_published', $input)) {
            $fields[] = 'recipe_published = ?'; $params[] = !empty($input['recipe_published']) ? 1 : 0;
        }
        // Round 136 — same pattern, for the new Destination of the Day card.
        if (array_key_exists('destination_published', $input)) {
            $fields[] = 'destination_published = ?'; $params[] = !empty($input['destination_published']) ? 1 : 0;
        }
        // Round 147 — same pattern, for the new Trending Reels card.
        if (array_key_exists('reels_published', $input)) {
            $fields[] = 'reels_published = ?'; $params[] = !empty($input['reels_published']) ? 1 : 0;
        }
        // Round 169 — same pattern, for the new Trending Songs card.
        if (array_key_exists('songs_published', $input)) {
            $fields[] = 'songs_published = ?'; $params[] = !empty($input['songs_published']) ? 1 : 0;
        }
        // Round 195 — same pattern, for the new E-Library card.
        if (array_key_exists('library_published', $input)) {
            $fields[] = 'library_published = ?'; $params[] = !empty($input['library_published']) ? 1 : 0;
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
        // Round 131 made a reason mandatory here; round 138 walked that
        // back to optional at the user's own request ("reason text is not
        // mandatory") — see declineRequestById() above for the shared
        // logic, including how a blank reason is handled everywhere it
        // shows up (notification, audit log, decline_reason column).
        $reason = trim((string)($input['reason'] ?? ''));
        declineRequestById($pdo, $id, $reason);
        respond(['ok' => true]);
        break;
    }

    // Round 138 — "admin should have option to select multiple declining
    // option." Same declineRequestById() helper as the single decline
    // above, just looped over a batch — one shared (optional) reason
    // applies to every request in the batch, since the admin only gets
    // asked for it once. An id that's no longer pending (someone else
    // assigned/declined it a moment ago, or a stale/bad id) is silently
    // skipped rather than failing the whole batch — 'declined' only ever
    // lists what this call actually changed, so the admin.html side can
    // build its "notify these passengers" list from exactly that, not
    // from what was originally selected.
    case 'request_decline_bulk': {
        $ids = $input['ids'] ?? [];
        if (!is_array($ids)) fail('No requests selected.');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!count($ids)) fail('No requests selected.');
        $reason = trim((string)($input['reason'] ?? ''));
        $declined = [];
        foreach ($ids as $id) {
            $result = declineRequestById($pdo, $id, $reason);
            if ($result) $declined[] = $result;
        }
        respond(['ok' => true, 'declined' => $declined]);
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
        $dayStmt = $pdo->prepare('SELECT date, kc_roster_finalized, ck_roster_finalized FROM days WHERE id = ?');
        $dayStmt->execute([$dayId]);
        $day = $dayStmt->fetch();
        if (!$day) fail('Day not found.', 404);
        // Round 152 — checks this leg's own finalize flag, not the whole day.
        if (!$day[$leg === 'kc' ? 'kc_roster_finalized' : 'ck_roster_finalized']) fail('This leg is not finalized yet.', 409);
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

    // The "What's New" splash (round 144) — see getWhatsNewSplash() above
    // for the read side and full design. Deliberately a separate, manual
    // action rather than folded into admin_profile_update or auto-fired
    // off something else happening (unlike more_for_you_update_text's own
    // automatic "just published a card" trigger) — the user's own words
    // were explicit that this "will push by admin every time manually",
    // since only the admin can judge which updates are actually worth a
    // full-screen interruption for a first-time visitor. One line per
    // point, most important first (the admin composes this as plain
    // lines; the frontend splits/sends it as an array) — capped at 8
    // points and 200 characters each so a visitor gets a scannable
    // highlight list, not a wall of text, and the whole thing still fits
    // one screen on a phone. An empty point list clears the splash
    // (nothing pushed = nothing shown, same "empty means gone" convention
    // set_announcement above uses) WITHOUT bumping whats_new_version —
    // clearing must never make an already-dismissed version look unseen
    // again to a visitor who already read it. No push notification here:
    // unlike set_announcement, this only ever targets the public,
    // unauthenticated board, where there's no passenger subscription to
    // notify in the first place.
    case 'whats_new_push': {
        $title = trim((string)($input['title'] ?? ''));
        if ($title === '') $title = "What's New";
        if (mb_strlen($title) > 150) fail('Title is too long (150 characters max).');

        $rawPoints = is_array($input['points'] ?? null) ? $input['points'] : [];
        $points = [];
        foreach ($rawPoints as $p) {
            $p = trim((string)$p);
            if ($p === '') continue;
            if (mb_strlen($p) > 200) $p = mb_substr($p, 0, 200);
            $points[] = $p;
            if (count($points) >= 8) break;
        }

        try {
            if (!count($points)) {
                $pdo->prepare('UPDATE admin_profile SET whats_new_title = NULL, whats_new_points = NULL WHERE id = 1')->execute();
                logAdminAction($pdo, "Cleared What's New splash");
            } else {
                $pdo->prepare(
                    'UPDATE admin_profile SET whats_new_title = ?, whats_new_points = ?, whats_new_version = whats_new_version + 1, whats_new_pushed_at = NOW() WHERE id = 1'
                )->execute([$title, json_encode($points)]);
                logAdminAction($pdo, "Pushed What's New splash", $title . ' (' . count($points) . ' point' . (count($points) === 1 ? '' : 's') . ')');
            }
        } catch (PDOException $e) {
            fail('Run migrate_v50.php first — this install\'s database doesn\'t have the What\'s New splash columns yet.');
        }
        respond(['ok' => true, 'whats_new' => getWhatsNewSplash($pdo)]);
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
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $today = date('Y-m-d');
        $now = new DateTime();
        // A roughly 15-minute-wide window centered ~25 minutes out, so a
        // scheduler firing every 5-10 minutes reliably catches each
        // booking exactly once even if its own timing drifts a little.
        $windowStart = (clone $now)->modify('+18 minutes');
        $windowEnd = (clone $now)->modify('+32 minutes');
        // Round 152 — each leg checks its own finalize flag now, not the
        // whole day's (a passenger on the not-yet-finalized leg shouldn't
        // get "leaving soon" for a seat that isn't even confirmed yet).
        $rows = $pdo->prepare(
            "SELECT p.id, p.user_id, p.leg, d.kc_time, d.ck_time
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE d.date = ?
               AND ((p.leg = 'kc' AND d.kc_roster_finalized = 1) OR (p.leg = 'ck' AND d.ck_roster_finalized = 1))
               AND p.reminder_sent IS NULL AND p.user_id IS NOT NULL"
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
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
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
    // Round 145 — the lead time was widened from 24 to 48 hours before the
    // trip, per the user's own follow-up request ("Auto Finalize Trip will
    // be 48 hours before not 24 hours"); everything else about the feature
    // (what finalizing does, the external-scheduler shape, the safety
    // reasoning above) is unchanged, only $deadline's own offset moved.
    case 'auto_finalize_days': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        // Round 152 — added an opt-in `&debug=1` (same secret) that reports,
        // for every published/not-yet-finalized day, exactly how this cron
        // read its time field and what deadline it computed, alongside the
        // normal finalize pass. Added after a "not working" report that
        // turned out to test as {"ok":true,"finalized":[]} — a legitimate
        // "nothing due yet" reply that gave no way to see *why* a specific
        // day the user had in mind wasn't included. This changes nothing
        // about what gets finalized or when; it only adds visibility.
        $debug = in_array((string)($_GET['debug'] ?? $input['debug'] ?? ''), ['1', 'true'], true);
        $now = new DateTime();
        // Round 152 — each leg now finalizes independently (see
        // kc_roster_finalized/ck_roster_finalized in schema.sql), instead
        // of one flag for the whole day driven off whichever leg leaves
        // first. That old shape guaranteed the morning K→C leg's roster
        // never revealed with less than 48 hours' notice, but as a side
        // effect it also revealed the LATER evening C→K leg's seat counts
        // at that same moment — sometimes well before its own 48-hour mark
        // (the actual bug report this round started from: "why is the
        // 5:30 PM trip finalized already, it's not under 48 hours"). Now
        // each leg is checked against its own time and its own flag.
        $rows = $pdo->query(
            "SELECT id, date, kc_time, ck_time, kc_roster_finalized, ck_roster_finalized
             FROM days WHERE published = 1 AND (kc_roster_finalized = 0 OR ck_roster_finalized = 0)"
        )->fetchAll();
        $finalized = [];
        $pending = [];
        foreach ($rows as $d) {
            foreach (['kc', 'ck'] as $leg) {
                if ((int)$d[$leg . '_roster_finalized'] === 1) continue; // this leg's already done
                // Same picker-format parsing send_departure_reminders uses
                // above (and the same 'g' — not 'n' — hour placeholder that
                // fix corrected in round 132); a leg whose time can't be
                // parsed at all falls back to the very start of its
                // calendar date, so it finalizes a little early rather
                // than never finalizing at all.
                $timeStr = trim((string)$d[$leg . '_time']);
                $tripStart = $timeStr !== '' ? DateTime::createFromFormat('Y-m-d g:i A', $d['date'] . ' ' . $timeStr) : false;
                $parsedOk = (bool)$tripStart;
                if (!$tripStart) $tripStart = new DateTime($d['date'] . ' 00:00:00');
                $deadline = (clone $tripStart)->modify('-48 hours');
                $isDue = $now >= $deadline;
                if ($isDue) {
                    $col = $leg . '_roster_finalized';
                    $pdo->prepare("UPDATE days SET $col = 1 WHERE id = ?")->execute([$d['id']]);
                    $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';
                    logAdminAction($pdo, 'Auto-finalize', "{$d['date']} ($legLabel) — 48h before the trip, wasn't manually finalized");
                    $finalized[] = "{$d['date']} ({$leg})";
                }
                if ($debug) {
                    $pending[] = [
                        'date' => $d['date'],
                        'leg' => $leg,
                        'time_field_used' => $timeStr,
                        'time_field_parsed_ok' => $parsedOk, // false => fell back to midnight of that date
                        'computed_trip_start' => $tripStart->format('Y-m-d H:i:s'),
                        'computed_deadline_48h_before' => $deadline->format('Y-m-d H:i:s'),
                        'server_now' => $now->format('Y-m-d H:i:s'),
                        'hours_until_deadline' => round(($deadline->getTimestamp() - $now->getTimestamp()) / 3600, 1),
                        'finalized_just_now' => $isDue,
                    ];
                }
            }
        }
        $result = ['ok' => true, 'finalized' => $finalized];
        if ($debug) $result['pending'] = $pending;
        respond($result);
        break;
    }

    // Round 152 — the user's own request: "when any passenger's booking is
    // tentative till 15 hrs before the requested trip departure, app will
    // check 2 conditions: 1. rest seat is full as per availability if yes
    // then app will automatically cancel booking request else... app will
    // automatically confirm the seat." Same secret-gated, external-
    // scheduler shape as auto_finalize_days just above.
    //
    // A tentative seat (request_assign's tentative flag / passenger_confirm)
    // already counts toward capacity exactly like a confirmed one — see the
    // passengers.status comment in schema.sql — so "the leg is full" here
    // is judged by how many OTHER, already-CONFIRMED seats that leg has: if
    // those alone already fill capacity, this still-undecided tentative
    // seat has no real room and is released; otherwise it's promoted to a
    // normal confirmed seat instead of leaving the passenger in limbo this
    // close to departure with no admin decision either way.
    //
    // When more than one tentative seat on the same day+leg crosses the
    // 15-hour mark in the same run and only some of them fit, the earliest
    // one accepted (lowest sort_order — the same "when was this seat
    // created" ordering getSchedule()'s own passenger list already relies
    // on) wins the remaining room — the same oldest-first fairness rule
    // tryAutoPromoteWaitlist below already uses for a freshly-freed seat.
    //
    // A seat released this way gets the exact same bookkeeping as any other
    // cancellation (cancelPassengerRecord — moots the original request,
    // notifies the passenger, just with a different $actorLabel than a
    // human admin action so the message doesn't claim a person did this),
    // then gives tryAutoPromoteWaitlist a chance to backfill it from the
    // pending request queue, same as remove_passenger already does — no
    // seat should sit empty because of this rule while someone else is
    // waiting on that exact day/leg.
    case 'auto_resolve_tentative_seats': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $debug = in_array((string)($_GET['debug'] ?? $input['debug'] ?? ''), ['1', 'true'], true);
        $now = new DateTime();
        $maxSeats = currentMaxSeats($pdo);

        $rows = $pdo->query(
            "SELECT p.id, p.day_id, p.leg, p.user_id, p.request_id, p.sort_order, d.date, d.kc_time, d.ck_time
             FROM passengers p JOIN days d ON d.id = p.day_id
             WHERE p.status = 'tentative'"
        )->fetchAll();

        // Grouped by day+leg so each leg's tentative seats are resolved
        // together against that leg's own remaining room, not one at a time
        // in isolation (which would let two seats each individually "see"
        // the same one open spot and both get confirmed into it).
        $groups = [];
        foreach ($rows as $r) {
            $groups[$r['day_id'] . ':' . $r['leg']][] = $r;
        }

        $confirmed = [];
        $cancelled = [];
        $pending = [];
        foreach ($groups as $group) {
            $first = $group[0];
            $dayId = (int)$first['day_id'];
            $leg = $first['leg'];
            $date = $first['date'];
            // Same picker-format parsing/midnight-fallback as
            // auto_finalize_days above, just against THIS leg's own time
            // (not "whichever leg leaves first," since round 152 already
            // established a day's two legs are resolved independently).
            $timeStr = trim((string)($leg === 'kc' ? $first['kc_time'] : $first['ck_time']));
            $tripStart = $timeStr !== '' ? DateTime::createFromFormat('Y-m-d g:i A', $date . ' ' . $timeStr) : false;
            $parsedOk = (bool)$tripStart;
            if (!$tripStart) $tripStart = new DateTime($date . ' 00:00:00');
            $deadline = (clone $tripStart)->modify('-15 hours');
            $isDue = $now >= $deadline;

            if ($debug) {
                $pending[] = [
                    'date' => $date,
                    'leg' => $leg,
                    'tentative_count' => count($group),
                    'time_field_used' => $timeStr,
                    'time_field_parsed_ok' => $parsedOk,
                    'computed_trip_start' => $tripStart->format('Y-m-d H:i:s'),
                    'computed_deadline_15h_before' => $deadline->format('Y-m-d H:i:s'),
                    'server_now' => $now->format('Y-m-d H:i:s'),
                    'hours_until_deadline' => round(($deadline->getTimestamp() - $now->getTimestamp()) / 3600, 1),
                    'resolved_just_now' => $isDue,
                ];
            }
            if (!$isDue) continue;

            $confirmedCountStmt = $pdo->prepare("SELECT COUNT(*) FROM passengers WHERE day_id = ? AND leg = ? AND status = 'confirmed'");
            $confirmedCountStmt->execute([$dayId, $leg]);
            $available = $maxSeats - (int)$confirmedCountStmt->fetchColumn();

            usort($group, function ($a, $b) { return $a['sort_order'] <=> $b['sort_order']; });
            $legLabel = $leg === 'kc' ? 'Kalyani → Candor' : 'Candor → Kalyani';

            foreach ($group as $p) {
                if ($available > 0) {
                    $pdo->prepare("UPDATE passengers SET status = 'confirmed' WHERE id = ?")->execute([$p['id']]);
                    if ($p['user_id']) {
                        notifyUser(
                            $pdo, (int)$p['user_id'], '✅ Seat confirmed automatically',
                            "Your $legLabel ride on {$date} is now confirmed — your seat is booked automatically by the app, as per app policy, since it was still tentative within 15 hours of departure."
                        );
                    }
                    logAdminAction($pdo, 'Auto-confirm (tentative)', "$legLabel $date, passenger #{$p['id']}");
                    $confirmed[] = "{$date} ({$leg}) #{$p['id']}";
                    $available--;
                } else {
                    cancelPassengerRecord(
                        $pdo,
                        ['user_id' => $p['user_id'], 'leg' => $leg, 'date' => $date, 'request_id' => $p['request_id']],
                        'the leg was full and this seat was still tentative within 15 hours of departure, so it was released automatically',
                        true,
                        'the app, automatically'
                    );
                    $pdo->prepare('DELETE FROM passengers WHERE id = ?')->execute([$p['id']]);
                    logAdminAction($pdo, 'Auto-cancel (tentative, leg full)', "$legLabel $date, passenger #{$p['id']}");
                    $cancelled[] = "{$date} ({$leg}) #{$p['id']}";
                    // A seat just freed up (right down to departure day, same
                    // as any other cancellation) — let the oldest pending
                    // request for this exact day/leg take it if one's waiting.
                    tryAutoPromoteWaitlist($pdo, $dayId, $leg);
                }
            }
        }

        $result = ['ok' => true, 'confirmed' => $confirmed, 'cancelled' => $cancelled];
        if ($debug) $result['pending'] = $pending;
        respond($result);
        break;
    }

    // Re-fetches both entertainment scopes (movies, webseries) and
    // overwrites movies_cache — meant to be called by an external
    // scheduler once a day (see cron_config.php), same secret-gated shape
    // as the two reminder actions above. Needs its own separate TMDB API
    // key (see movies_config.php.example) — a fresh install, or one where
    // that key hasn't been set yet, gets a clear "not configured" reply
    // rather than silently caching two empty scopes. Round 133 added
    // genres/rating/runtime/trailer/cast per title (tmdbEnrichTitle()) and
    // a "coming soon" list for movies (fetchTmdbComingSoonMovies()) — both
    // ride along on this same once-a-day job, no new cron entry needed.
    case 'refresh_movies': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $moviesConfigPath = __DIR__ . '/movies_config.php';
        if (!file_exists($moviesConfigPath)) {
            fail('Not configured — copy movies_config.php.example to movies_config.php and set your own free TMDB API key first.', 400);
        }
        require $moviesConfigPath;
        if (empty($TMDB_API_KEY) || $TMDB_API_KEY === 'CHANGE-THIS-TO-YOUR-OWN-FREE-TMDB-API-KEY') {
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
                // Round 133 — "Coming soon" only exists for the movies
                // scope (see fetchTmdbComingSoonMovies()'s own comment for
                // why); webseries always caches an empty list for it so
                // both scopes share the same {items, coming_soon} shape.
                $comingSoon = $scope === 'movies' ? fetchTmdbComingSoonMovies($TMDB_API_KEY) : [];
            } catch (\Throwable $e) {
                $failed[] = $scope;
                continue;
            }
            $upsert->execute([$scope, json_encode(['items' => $items, 'coming_soon' => $comingSoon])]);
            $updated[] = $scope;
        }
        respond(['ok' => true, 'updated' => $updated, 'failed' => $failed]);
        break;
    }

    // Round 147 — re-fetches today's trending short-form videos and
    // overwrites reels_cache. Meant to be called by an external scheduler
    // once a day (see cron_config.php), same secret-gated shape as
    // refresh_movies just above. Needs its own separate YouTube Data API
    // key (see youtube_config.php.example) — a fresh install, or one
    // where that key hasn't been set yet, gets a clear "not configured"
    // reply rather than silently caching an empty list.
    case 'refresh_reels': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $youtubeConfigPath = __DIR__ . '/youtube_config.php';
        if (!file_exists($youtubeConfigPath)) {
            fail('Not configured — copy youtube_config.php.example to youtube_config.php and set your own free YouTube Data API key first.', 400);
        }
        require $youtubeConfigPath;
        if (empty($YOUTUBE_API_KEY) || $YOUTUBE_API_KEY === 'CHANGE-THIS-TO-YOUR-OWN-FREE-YOUTUBE-API-KEY') {
            fail('Not configured — set your own YouTube Data API key in youtube_config.php first (see that file for how to get one free).', 400);
        }
        $byLanguage = fetchTrendingReelsByLanguage($YOUTUBE_API_KEY, allReelsLanguageCodes());
        if ($byLanguage === null) {
            fail('Could not reach YouTube, or the API key in youtube_config.php is invalid — double check it against your Google Cloud Console project.', 400);
        }
        // A single-row cache (unlike movies_cache's two scopes) — delete
        // then insert within the same request rather than an upsert,
        // since there's no natural unique key for "the one current list"
        // to upsert against. items_json now holds one JSON object keyed
        // by language code, not a flat array — see this feature's own top
        // comment for why (the language/geo redesign).
        $pdo->exec('DELETE FROM reels_cache');
        $pdo->prepare('INSERT INTO reels_cache (items_json, fetched_at) VALUES (?, NOW())')
            ->execute([json_encode($byLanguage)]);
        $totalCount = array_sum(array_map('count', $byLanguage));
        $languagesWithResults = count(array_filter($byLanguage));
        respond(['ok' => true, 'count' => $totalCount, 'languages_with_results' => $languagesWithResults, 'languages_tried' => count($byLanguage)]);
        break;
    }

    // Round 193 — Daily Hits' morning cron: makes sure today's 100-song
    // Hindi+Bengali Popular/Trending list exists (a free Apple-only call if
    // it doesn't yet — see getOrCreateDailyHits()), then resolves as many
    // of those 100 as possible to real YouTube video ids in one pass (see
    // resolveDailyHitsYoutubeLinks()) so they're genuinely full-length
    // before anyone opens the app that morning, per the user's explicit
    // choice. This is the one cron action in this file that's EXPECTED to
    // spend the entire day's free YouTube quota by itself (100 songs × 100
    // units/search = the full 10,000/day budget) — meaning Trending Reels'
    // own refresh_reels above and any organic in-app song tap can fail to
    // resolve for the rest of that same day once this has run. That's a
    // known, accepted trade-off (walked through with the user before this
    // was built), not a bug — see this round's project-doc writeup for the
    // full reasoning and what to do if it becomes a problem in practice
    // (a free Google Cloud quota-increase request is the real fix).
    case 'refresh_daily_hits': {
        require __DIR__ . '/cron_config.php';
        $secret = (string)($_GET['secret'] ?? $input['secret'] ?? '');
        if (empty($CRON_SECRET) || $CRON_SECRET === 'CHANGE-THIS-SECRET-BEFORE-USING-SCHEDULED-REMINDERS' || $secret === '' || !hash_equals((string)$CRON_SECRET, $secret)) {
            fail('Not configured, or incorrect secret — see cron_config.php.', 401);
        }
        $youtubeConfigPath = __DIR__ . '/youtube_config.php';
        if (!file_exists($youtubeConfigPath)) {
            fail('Not configured — copy youtube_config.php.example to youtube_config.php and set your own free YouTube Data API key first.', 400);
        }
        require $youtubeConfigPath;
        if (empty($YOUTUBE_API_KEY) || $YOUTUBE_API_KEY === 'CHANGE-THIS-TO-YOUR-OWN-FREE-YOUTUBE-API-KEY') {
            fail('Not configured — set your own YouTube Data API key in youtube_config.php first (see that file for how to get one free).', 400);
        }

        $today = date('Y-m-d');
        $songs = [];
        try {
            $songs = getOrCreateDailyHits($pdo, $today);
        } catch (\Throwable $e) {
            fail('daily_hits table not found — run migrate_v62.php first.', 400);
        }
        if (empty($songs)) {
            respond(['ok' => true, 'resolved' => 0, 'already_cached' => 0, 'stopped_early' => false, 'total' => 0, 'note' => 'No songs to resolve — Apple search returned nothing for today\'s movie picks.']);
            break;
        }

        $result = resolveDailyHitsYoutubeLinks($pdo, $songs, $YOUTUBE_API_KEY);
        respond(array_merge(['ok' => true], $result));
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
                "SELECT m.id, m.game_type, m.status, m.result, m.created_at, m.updated_at,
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
    // Trivia Room/Word Chain/Ludo room in the date range, host, type,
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

    // ================= FEATURE BANNERS (round 158) =================
    // "add a bottom narrow rotation banner featuring all the app features
    // by images controlled by admin dashboard." Every other admin action
    // in this file already talks JSON in/JSON out (see the top-of-file
    // comment and $input = json_decode(...) above) — there's no
    // multipart/form-data handling anywhere in this app — so rather than
    // add a second, one-off request-parsing path just for this, the admin
    // UI reads the chosen image client-side, downsizes it on a <canvas>,
    // and sends it as a plain base64 string in the same JSON body as
    // everything else. banner_upload below is the only action that ever
    // touches the filesystem; every other action here is a normal
    // feature_banners CRUD row.
    //
    // banner_list_admin/banner_upload/banner_update/banner_reorder/
    // banner_delete are admin-only — none of them are listed in
    // $PUBLIC_ACTIONS/$USER_ACTIONS/$MORE_FOR_YOU_ACTIONS above, so they
    // fall through to requireAdmin() same as every other admin-only
    // action. my_feature_banners (the passenger-facing read) IS listed in
    // $USER_ACTIONS, so it requires a logged-in passenger session instead.

    case 'banner_list_admin': {
        $rows = [];
        try {
            $rows = $pdo->query('SELECT id, image_path, title, link_url, sort_order, enabled, created_at FROM feature_banners ORDER BY sort_order ASC, id ASC')->fetchAll();
        } catch (\PDOException $e) {
            // feature_banners doesn't exist yet (migrate_v57.php not run) —
            // same "nothing to show" treatment as an empty table.
        }
        respond(['banners' => $rows]);
        break;
    }

    case 'banner_upload': {
        $b64 = (string)($input['image_base64'] ?? '');
        $title = trim((string)($input['title'] ?? ''));
        $linkUrl = trim((string)($input['link_url'] ?? ''));
        if ($b64 === '') fail('No image provided.');
        // A generous cap on the *encoded* string first, so a wildly
        // oversized payload never even reaches base64_decode() — base64
        // inflates by ~4/3, so this comfortably covers the ~3MB decoded
        // cap enforced just below while still rejecting anything absurd
        // before spending memory decoding it.
        if (strlen($b64) > 6 * 1024 * 1024) fail('Image is too large — please choose a smaller one.');
        $binary = base64_decode($b64, true);
        if ($binary === false || $binary === '') fail('Could not read that image — please try a different file.');
        if (strlen($binary) > 3 * 1024 * 1024) fail('Image is too large — please choose a smaller one (under 3 MB).');

        $info = @getimagesizefromstring($binary);
        if ($info === false) fail('That file doesn\'t look like a valid image.');
        $extByMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $ext = $extByMime[$info['mime']] ?? null;
        if ($ext === null) fail('Unsupported image type — please use JPEG, PNG, WebP, or GIF.');

        $uploadsDir = __DIR__ . '/uploads/banners';
        if (!is_dir($uploadsDir) && !@mkdir($uploadsDir, 0755, true)) {
            fail('Could not create the uploads folder on the server — check that uploads/ is writable.', 500);
        }
        $filename = 'banner_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (@file_put_contents($uploadsDir . '/' . $filename, $binary) === false) {
            fail('Could not save the image on the server — check that uploads/banners/ is writable.', 500);
        }
        $relPath = 'uploads/banners/' . $filename;

        $nextOrder = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM feature_banners')->fetchColumn();
        $stmt = $pdo->prepare('INSERT INTO feature_banners (image_path, title, link_url, sort_order, enabled) VALUES (?, ?, ?, ?, 1)');
        $stmt->execute([$relPath, $title === '' ? null : $title, $linkUrl === '' ? null : $linkUrl, $nextOrder]);

        respond(['id' => (int)$pdo->lastInsertId(), 'image_path' => $relPath]);
        break;
    }

    // Round 162 — swaps an already-uploaded banner's image file in place,
    // keeping its id/sort_order/title/link_url/enabled untouched. Kept as
    // its own action rather than folding into banner_upload (which always
    // INSERTs a new row at the end of the list) because "replace this
    // banner's artwork" and "add a new banner" are different admin intents
    // with different outcomes for position/caption/link — collapsing them
    // into one action with an optional id would make both harder to read.
    case 'banner_replace_image': {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) fail('Missing banner id.');
        $existing = $pdo->prepare('SELECT id, image_path FROM feature_banners WHERE id = ?');
        $existing->execute([$id]);
        $row = $existing->fetch();
        if (!$row) fail('Banner not found.', 404);

        $b64 = (string)($input['image_base64'] ?? '');
        if ($b64 === '') fail('No image provided.');
        if (strlen($b64) > 6 * 1024 * 1024) fail('Image is too large — please choose a smaller one.');
        $binary = base64_decode($b64, true);
        if ($binary === false || $binary === '') fail('Could not read that image — please try a different file.');
        if (strlen($binary) > 3 * 1024 * 1024) fail('Image is too large — please choose a smaller one (under 3 MB).');

        $info = @getimagesizefromstring($binary);
        if ($info === false) fail('That file doesn\'t look like a valid image.');
        $extByMime = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $ext = $extByMime[$info['mime']] ?? null;
        if ($ext === null) fail('Unsupported image type — please use JPEG, PNG, WebP, or GIF.');

        $uploadsDir = __DIR__ . '/uploads/banners';
        if (!is_dir($uploadsDir) && !@mkdir($uploadsDir, 0755, true)) {
            fail('Could not create the uploads folder on the server — check that uploads/ is writable.', 500);
        }
        $filename = 'banner_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (@file_put_contents($uploadsDir . '/' . $filename, $binary) === false) {
            fail('Could not save the image on the server — check that uploads/banners/ is writable.', 500);
        }
        $relPath = 'uploads/banners/' . $filename;

        $pdo->prepare('UPDATE feature_banners SET image_path = ? WHERE id = ?')->execute([$relPath, $id]);
        // Best-effort — same reasoning as banner_delete's own cleanup: a
        // leftover orphaned file under uploads/banners/ is harmless, so a
        // failed unlink here (permissions, already gone) doesn't fail the
        // request. Only unlinked once the new row is safely committed.
        if ($row['image_path']) @unlink(__DIR__ . '/' . $row['image_path']);

        respond(['id' => $id, 'image_path' => $relPath]);
        break;
    }

    case 'banner_update': {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) fail('Missing banner id.');
        $exists = $pdo->prepare('SELECT id FROM feature_banners WHERE id = ?');
        $exists->execute([$id]);
        if (!$exists->fetch()) fail('Banner not found.', 404);

        $fields = [];
        $params = [];
        if (array_key_exists('title', $input)) {
            $title = trim((string)$input['title']);
            $fields[] = 'title = ?';
            $params[] = $title === '' ? null : $title;
        }
        if (array_key_exists('link_url', $input)) {
            $linkUrl = trim((string)$input['link_url']);
            $fields[] = 'link_url = ?';
            $params[] = $linkUrl === '' ? null : $linkUrl;
        }
        if (array_key_exists('enabled', $input)) {
            $fields[] = 'enabled = ?';
            $params[] = !empty($input['enabled']) ? 1 : 0;
        }
        if (!$fields) fail('Nothing to update.');
        $params[] = $id;
        $pdo->prepare('UPDATE feature_banners SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($params);
        respond(['ok' => true]);
        break;
    }

    // Swaps this banner's sort_order with its immediate neighbor in the
    // requested direction — a full drag-and-drop reorder isn't worth the
    // extra client-side library just to move a handful of banners around,
    // and simple up/down arrows cover the same need.
    case 'banner_reorder': {
        $id = (int)($input['id'] ?? 0);
        $direction = (string)($input['direction'] ?? '');
        if ($id <= 0 || !in_array($direction, ['up', 'down'], true)) fail('Invalid reorder request.');

        $stmt = $pdo->prepare('SELECT id, sort_order FROM feature_banners WHERE id = ?');
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) fail('Banner not found.', 404);

        $cmp = $direction === 'up' ? '<' : '>';
        $order = $direction === 'up' ? 'DESC' : 'ASC';
        $neighborStmt = $pdo->prepare("SELECT id, sort_order FROM feature_banners WHERE sort_order {$cmp} ? ORDER BY sort_order {$order} LIMIT 1");
        $neighborStmt->execute([$current['sort_order']]);
        $neighbor = $neighborStmt->fetch();
        if (!$neighbor) { respond(['ok' => true]); break; } // already at that end — no-op

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE feature_banners SET sort_order = ? WHERE id = ?')->execute([$neighbor['sort_order'], $current['id']]);
        $pdo->prepare('UPDATE feature_banners SET sort_order = ? WHERE id = ?')->execute([$current['sort_order'], $neighbor['id']]);
        $pdo->commit();
        respond(['ok' => true]);
        break;
    }

    case 'banner_delete': {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) fail('Missing banner id.');
        $stmt = $pdo->prepare('SELECT image_path FROM feature_banners WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) fail('Banner not found.', 404);
        $pdo->prepare('DELETE FROM feature_banners WHERE id = ?')->execute([$id]);
        $fullPath = __DIR__ . '/' . $row['image_path'];
        // Best-effort — a missing/already-gone file should never block the
        // row delete that already succeeded above.
        if (is_file($fullPath)) @unlink($fullPath);
        respond(['ok' => true]);
        break;
    }

    // Public, read-only — see $PUBLIC_ACTIONS above. Round 160: "public
    // dashboard also can see the Feature Banners" — the public board
    // (index.html) has no login at all, so this can't sit behind
    // requireUser() the way it first shipped; there's nothing
    // passenger-specific in the response anyway (same rows for everyone),
    // so one public action now serves both index.html's and
    // dashboard.html's carousels instead of keeping two copies. Only
    // enabled banners, oldest sort_order first — the carousel on either
    // page just renders whatever comes back, in order, and hides itself
    // entirely when this list is empty.
    case 'feature_banners': {
        $rows = [];
        try {
            $rows = $pdo->query("SELECT id, image_path, title, link_url FROM feature_banners WHERE enabled = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
        } catch (\PDOException $e) {
            // feature_banners doesn't exist yet (migrate_v57.php not run) —
            // same "nothing to show" treatment as an empty table.
        }
        respond(['banners' => $rows]);
        break;
    }

    default:
        fail('Unknown action.', 404);
}

function getSchedule($pdo, $includeAdminExtras) {
    if ($includeAdminExtras) {
        // Admin sees every day regardless of publish/finalize state.
        $daysRows = $pdo->query('SELECT id, date, kc_time, ck_time, published, kc_roster_finalized, ck_roster_finalized, kc_cancelled, ck_cancelled, kc_cancel_reason, ck_cancel_reason FROM days ORDER BY date ASC')->fetchAll();
    } else {
        // Public sees only published days — an unpublished day doesn't
        // exist as far as this response is concerned.
        $daysRows = $pdo->query("SELECT id, date, kc_time, ck_time, kc_roster_finalized, ck_roster_finalized, kc_cancelled, ck_cancelled, kc_cancel_reason, ck_cancel_reason FROM days WHERE published = 1 ORDER BY date ASC")->fetchAll();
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
            // normalizeTimeOrDefault() — see its own comment above — so a
            // day whose time was never re-picked since migrate_v9.php's old
            // '8.30 - 6.00' default never leaks that literal into a
            // passenger-facing WhatsApp message built from this field.
            'kc_time' => normalizeTimeOrDefault($row['kc_time'], '8:30 AM'),
            'ck_time' => normalizeTimeOrDefault($row['ck_time'], '6:00 PM'),
            // Round 152 — split from one whole-day 'finalized' bool into
            // one per leg, so the public board/admin can reveal (or gate)
            // each leg's own seat counts independently. See
            // kc_roster_finalized/ck_roster_finalized in schema.sql.
            'kc_finalized' => (bool)$row['kc_roster_finalized'],
            'ck_finalized' => (bool)$row['ck_roster_finalized'],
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
        // Round 152 — each leg's count is only revealed once THAT leg is
        // finalized, not the whole day (see kc_finalized/ck_finalized above).
        $counts = $pdo->query(
            "SELECT p.day_id, p.leg, COUNT(*) AS c
             FROM passengers p
             JOIN days d ON d.id = p.day_id
             WHERE d.published = 1 AND p.status = 'confirmed'
               AND ((p.leg = 'kc' AND d.kc_roster_finalized = 1) OR (p.leg = 'ck' AND d.ck_roster_finalized = 1))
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
        // Same normalizeTimeOrDefault() safety net as the days loop above —
        // generate_week() copies a weekday default's kc_time/ck_time
        // straight into a new day's own columns, so a still-corrupted
        // default would otherwise go on minting newly corrupted days.
        $defaults[$r['weekday']] = [
            'active' => (bool)$r['active'],
            'kc_time' => normalizeTimeOrDefault($r['kc_time'], '8:30 AM'),
            'ck_time' => normalizeTimeOrDefault($r['ck_time'], '6:00 PM'),
        ];
    }

    // Round 113 — the admin's own configurable seat capacity, exposed at
    // the top level (not nested under admin_profile) so it reaches every
    // caller of this function alike: the public board (schedule),
    // dashboard.html (also calls schedule), and admin.html (admin_schedule)
    // all size their own MAX_SEATS from this one field instead of each
    // hardcoding 4. Same "top-level, not admin_profile" convention
    // app_name already uses for exactly this reason — see admin.html's
    // renderProfile() comment.
    $result = ['days' => $days, 'defaults' => $defaults, 'app_name' => getAppName($pdo), 'announcement' => getAnnouncement($pdo), 'more_for_you_update' => getMoreForYouUpdateForPublic($pdo), 'max_seats' => currentMaxSeats($pdo), 'whats_new' => getWhatsNewSplash($pdo)];

    if ($includeAdminExtras) {
        // Round 164 — "wherever registered users' names are coming in a
        // dropdown or list, sort alphabetical ascending": this single query
        // is the shared source for essentially every such place in
        // admin.html — the "Add a new passenger by name" per-day dropdown
        // and the Passenger Profile tab's name-pill picker both read
        // straight from this array, so sorting it here sorts both at once.
        // Round 165 — the Users & rates tab itself asked to keep its
        // original "most-recently-registered first" order rather than
        // switch to alphabetical like everything else, so admin.html's own
        // renderUsers()/flashHighlightRow() re-sort a local copy of this
        // array back to id DESC just for that one tab (see
        // usersByRegistrationOrder() there) instead of that being decided
        // here. id > 0 excludes the admin's own "More for you" shadow rows
        // (round 107 — see migrate_v36.php) from the real passenger list.
        // account_type (round 181) added so admin.html can badge an
        // Option 2 ("Only for Entertainment") user in the Users & rates
        // tab and, more importantly, exclude them from the "add a
        // passenger" dropdown (userOptions in admin.html) — add_passenger
        // itself also rejects one server-side (see that action's own
        // comment) as the real enforcement, this is just what keeps the
        // dropdown from offering a choice that would fail anyway.
        $result['users'] = $pdo->query('SELECT id, name, default_rate, boarding_point, drop_point, boarding_lat, boarding_lng, drop_lat, drop_lng, whatsapp_number, gender, account_type, active FROM users WHERE id > 0 ORDER BY name ASC')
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
        // 'paid' per passenger is what a 'Due' view filters on. Round 167 —
        // "due collection should count confirmed passengers with their fee
        // only": a still-tentative booking isn't locked in, so it's
        // excluded here the same way it's excluded from the public seat
        // count (see getSchedule()'s 'confirmed'-only $counts query above)
        // — this is the one place that comment above was already claiming
        // ("every confirmed... passenger") without the code actually
        // checking status until now.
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
                    if (($p['status'] ?? 'confirmed') !== 'confirmed') continue;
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
