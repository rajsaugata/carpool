<?php
// auth.php — tiny session-based admin gate, shared by api.php.

if (session_status() === PHP_SESSION_NONE) {
    // Cookie hardening, set before the session starts (changing these
    // after the cookie's already been sent does nothing). HttpOnly keeps
    // the session id out of reach of any JavaScript running on the page —
    // including, as defense in depth, anything that might ever slip past
    // the escaping this app otherwise relies on. Secure requires HTTPS,
    // which this app is deployed under (smartyonline.in) — if you ever
    // move it somewhere HTTP-only, this needs to come back out, or every
    // login will silently fail to keep its session. SameSite=Lax blocks a
    // cross-site page from riding a logged-in admin's cookie into a
    // state-changing request here (a lightweight CSRF defense that costs
    // nothing to normal use, since this app never needs its API called
    // cross-site).
    //
    // Round 175 — "auto logout will not be applicable until and unless any
    // update from admin has been made": a logged-in passenger or admin
    // should stay logged in indefinitely, ending only on an explicit
    // logout, a login elsewhere (see userSessionTokenStillValid() below),
    // or the admin actually shipping a code update (see
    // sessionEpochStillValid() below — that mechanism already existed, for
    // a different reason, and is exactly the "until an admin update" half
    // of this request). A plain session-only cookie (the old `lifetime =>
    // 0`) doesn't actually deliver that on its own — it dies the moment a
    // phone's browser/PWA process gets fully closed and reopened, which
    // happens more casually on mobile than "logging out" ever implies — so
    // this is now a normal persistent cookie, ~1 year out, matched by the
    // gc_maxlifetime call just below so the server side doesn't quietly
    // garbage-collect the session data out from under it first.
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 365,
        'path' => '/',
        'httponly' => true,
        'secure' => true,
        'samesite' => 'Lax',
    ]);
    // PHP's own session garbage collector deletes a session's server-side
    // data after this many seconds of no requests at all, independent of
    // anything above — a common shared-hosting default is 1440 (24
    // minutes), which is shorter than even the idle timeout this app used
    // to enforce on purpose (see the retired inactivity-timeout section
    // below), and would otherwise quietly undercut the persistent cookie
    // above on exactly this host. Matched to the same ~1 year so "still
    // logged in" is actually true for as long as the cookie says it should
    // be, regardless of whatever this or any future host ships as its own
    // default.
    ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 365));
    session_start();
}

// ---------- forced logout after an app update ----------
// A fingerprint of the app's own PHP/HTML files, computed fresh from their
// on-disk modification times. Every login (password, WebAuthn, or camera
// face match — admin or passenger) stamps the session with whatever this
// value is at that moment; isAdmin()/currentUserId() below treat the
// session as logged out — and destroy it — the instant this no longer
// matches. That's a deliberately automatic mechanism, not a version
// number someone has to remember to bump: any round that ships a new file
// or edits an existing one changes at least one file's mtime, which
// changes this fingerprint, which logs every admin and every passenger
// out of every device the next time that device makes any request —
// without a manual step, and with nothing that can be forgotten the way
// sw.js's own CACHE_VERSION was, twice, before it became a standing rule.
// Deliberately scoped to *.php/*.html in the app's own root directory —
// not vendored library source under lib/, not the binary model weights
// under models/, not icons — since those change rarely and this is meant
// to answer "did the app's own code change," not "did any byte in this
// deployment folder change."
function currentDeployEpoch() {
    static $epoch = null;
    if ($epoch !== null) return $epoch;
    $mtimes = [];
    $files = array_merge(glob(__DIR__ . '/*.php') ?: [], glob(__DIR__ . '/*.html') ?: []);
    foreach ($files as $f) {
        $mtimes[basename($f)] = @filemtime($f) ?: 0;
    }
    ksort($mtimes);
    $epoch = md5(json_encode($mtimes));
    return $epoch;
}

// Call right after establishing a new session (every login case) so this
// device's session is pinned to "the app as it exists right now."
function stampDeployEpoch() {
    $_SESSION['deploy_epoch'] = currentDeployEpoch();
}

// Memoized per request. A session with no stamp at all (e.g. one that was
// already open the moment this feature itself was first deployed) is
// treated the same as a mismatch — logged out, not grandfathered in —
// which is the correct one-time effect of shipping this feature at all.
// On a mismatch, the stale session is torn down immediately server-side
// (same full-teardown `$_SESSION = []; session_destroy();` the admin's
// own manual "logout" action already uses) rather than left to linger
// until something else cleans it up.
function sessionEpochStillValid() {
    static $valid = null;
    if ($valid !== null) return $valid;
    $valid = isset($_SESSION['deploy_epoch']) && $_SESSION['deploy_epoch'] === currentDeployEpoch();
    if (!$valid && (!empty($_SESSION['is_admin']) || !empty($_SESSION['user_id']))) {
        $_SESSION = [];
        session_destroy();
    }
    return $valid;
}

function isAdmin() {
    if (empty($_SESSION['is_admin'])) return false;
    if (!sessionEpochStillValid()) return false;
    return sessionActivityStillValid();
}

function requireAdmin() {
    if (isAdmin()) return;
    // Round 175 retired the idle-timeout-specific message this used to
    // distinguish here (see sessionActivityStillValid() below) — the only
    // remaining way to reach this 401 at all is never having logged in, or
    // an app-update epoch mismatch, and "Admin login required" already
    // covers both honestly.
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Admin login required.']);
    exit;
}

// ---------- inactivity timeout (retired round 175) ----------
// This used to log an admin or passenger out after SESSION_IDLE_TIMEOUT_
// MINUTES (30) of no requests at all, added for a real reason: "at the
// time of switching user from one to another, log off log in is must," to
// close a shared/family-device gap where person A finishes and never taps
// Logout, and person B picking up the same phone later would land
// straight in A's dashboard.
//
// Round 175 — "auto logout will not be applicable until and unless any
// update from admin has been made" — asked for the opposite trade-off on
// purpose: a login should never expire just from sitting idle, full stop,
// and should end only from an explicit Logout, a login elsewhere (see
// userSessionTokenStillValid() below, unchanged), or the admin actually
// shipping a code update (see sessionEpochStillValid() above, also
// unchanged — that's the literal "until an admin update" half of this
// request, and it already existed before this round for a different
// reason). This intentionally reopens the shared-device gap the original
// feature closed — worth saying plainly rather than leaving it to be
// discovered later: whoever is logged in on a shared phone now stays
// logged in on it indefinitely unless someone actually taps Logout.
//
// Keeping this as a function (always returning true) rather than deleting
// every call site is deliberate — isAdmin()/currentUserId() below call it
// exactly where they used to enforce the timeout, so restoring it (or
// swapping in a different rule) later is a one-function change again, not
// a re-wire of every login/check call site the way removing it outright
// would demand.
function sessionActivityStillValid() {
    static $touched = false;
    if (!$touched) {
        // Still stamped, in case a future round wants the data back
        // (e.g. an admin-facing "last seen" column) without needing to
        // re-add the call at every login site again.
        $_SESSION['last_activity'] = time();
        $touched = true;
    }
    return true;
}

// Called at every login case (password, WebAuthn, signup) — kept even
// though the timeout itself is retired, so last_activity always reflects
// a real login moment rather than being unset for a session that predates
// this comment.
function stampSessionActivity() {
    $_SESSION['last_activity'] = time();
}

// ---------- one active device per passenger ----------
// A passenger's account can only be logged in on one device at a time —
// admins are untouched by this (this app has always allowed up to two
// admins logged in on their own separate devices at once, a different,
// legitimate use case from one passenger's single personal account).
// users.active_session_token (migrate_v29.php) holds the one token that
// currently "owns" that passenger's login; stampUserSessionToken() below
// is called right after stampDeployEpoch() at every place a passenger
// session gets established (signup, password login, WebAuthn login), the
// same way stampDeployEpoch() itself already is. Logging in anywhere
// mints a fresh token and overwrites the database row, so whichever
// device was previously logged in — still carrying the OLD token in its
// own $_SESSION — fails userSessionTokenStillValid() on its very next
// request and is torn down, exactly the way a stale deploy_epoch already
// tears a session down above.
function stampUserSessionToken($pdo, $userId) {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE users SET active_session_token = ? WHERE id = ?')->execute([$token, $userId]);
    $_SESSION['user_session_token'] = $token;
}

// Memoized per request, same pattern as sessionEpochStillValid() above.
// On a mismatch the session is torn down immediately, same as that
// function's own teardown.
function userSessionTokenStillValid($pdo, $userId) {
    static $valid = null;
    if ($valid !== null) return $valid;
    if (empty($_SESSION['user_session_token'])) { $valid = false; return $valid; }
    $stmt = $pdo->prepare('SELECT active_session_token FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $dbToken = $stmt->fetchColumn();
    $valid = $dbToken !== false && $dbToken !== null && hash_equals((string)$dbToken, (string)$_SESSION['user_session_token']);
    if (!$valid) {
        $_SESSION = [];
        session_destroy();
    }
    return $valid;
}

// A passenger's own account session — entirely separate from isAdmin()
// above. The two can coexist in the same browser session (e.g. the admin
// is also a passenger and logged into their own dashboard), or neither
// may be set at all. $pdo is optional and deliberately only ever passed
// by requireUser() below — every other call site in api.php runs after
// requireUser() has already gated the request for this action, so it
// doesn't need (and doesn't do) the extra database round trip to check
// again.
function currentUserId($pdo = null) {
    if (empty($_SESSION['user_id'])) return null;
    if (!sessionEpochStillValid()) return null;
    if (!sessionActivityStillValid()) return null;
    if ($pdo !== null && !userSessionTokenStillValid($pdo, (int)$_SESSION['user_id'])) return null;
    return (int)$_SESSION['user_id'];
}

function requireUser($pdo) {
    // Captured before currentUserId() can tear a stale session down, so
    // the specific reason for a 401 can still be told apart afterward: a
    // passenger who never logged in at all (or whose session is simply
    // gone, e.g. an app-update epoch mismatch) sees the generic message,
    // and one who WAS validly logged in on this device/app version but
    // lost only the single-device token check sees a message that
    // actually explains what happened — they didn't do anything wrong,
    // their account just logged in somewhere else. Round 175 retired the
    // idle-timeout branch this used to also distinguish here (see
    // sessionActivityStillValid() below) — sitting idle is no longer a way
    // to reach this 401 at all.
    $wasLoggedIn = !empty($_SESSION['user_id']);
    $hadValidEpoch = $wasLoggedIn && isset($_SESSION['deploy_epoch']) && $_SESSION['deploy_epoch'] === currentDeployEpoch();
    if (currentUserId($pdo) !== null) return;

    http_response_code(401);
    header('Content-Type: application/json');
    $reason = ($wasLoggedIn && $hadValidEpoch)
        ? 'You were logged out because your account was used to log in on another device.'
        : 'Please log in first.';
    echo json_encode(['error' => $reason]);
    exit;
}

// ---------- "More for you" identity (round 107) ----------
// Weather/News/Games/Trivia/Entertainment all live under one passenger-
// facing "More for you" section — and, new this round, the admin can now
// try every one of them too, from their own dashboard.html preview tab
// (see admin.html's new "More for you" tile), so they can actually see
// and test what a passenger sees rather than only reading analytics about
// it. A real passenger session satisfies this exactly like requireUser()
// above always has.
//
// The admin case needs more care: Tic-Tac-Toe (game_matches), Daily
// Trivia (trivia_attempts), and the engagement log all have real
// `FOREIGN KEY ... REFERENCES users(id)` constraints (see schema.sql), so
// "the admin plays too" needs an actual row in `users` to point at — not
// just an arbitrary in-memory id. migrate_v36.php seeds exactly two such
// rows, with ids -1 and -2 — real passenger ids are always positive
// (AUTO_INCREMENT starting at 1), so a negative id is a permanent,
// schema-column-free way to tell an admin's shadow identity apart from
// every real passenger, forever, with no lookup table and no runtime
// provisioning step. Slot 1 (admins.id = 1) is always -1; slot 2 is
// always -2 — see $_SESSION['admin_slot'], set at every admin login path
// in api.php.
//
// Deliberately NOT folded into currentUserId() itself: that function (and
// requireUser() below) gate the passenger-only carpool-logistics actions
// (seat requests, chat, payments, profile fields) where an admin's shadow
// identity must never be able to substitute for a real passenger. Only
// the "More for you" actions in api.php's $MORE_FOR_YOU_ACTIONS use this.
function currentMoreForYouUserId($pdo) {
    $uid = currentUserId($pdo);
    if ($uid !== null) return $uid;
    if (isAdmin() && !empty($_SESSION['admin_slot'])) {
        return -(int)$_SESSION['admin_slot'];
    }
    return null;
}

function requireMoreForYouUser($pdo) {
    if (currentMoreForYouUserId($pdo) !== null) return;
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Please log in first.']);
    exit;
}

// Round 181 — the account_type ('full' vs 'entertainment') of whoever
// currentMoreForYouUserId() just identified, for the Games Zone/Group Room/
// leaderboard segregation checks in api.php. A negative id is one of the
// admin's own preview "shadow rows" (round 107 — id > 0 is not a real users
// row for those), which has no account_type of its own to look up; treated
// as 'full' so the admin's "More for you" preview keeps seeing the same
// (default, original) pool of opponents it always has, rather than an
// empty list because of a comparison against a NULL that could never match.
function accountTypeOf($pdo, $uid) {
    if ($uid === null || $uid <= 0) return 'full';
    $stmt = $pdo->prepare('SELECT account_type FROM users WHERE id = ?');
    $stmt->execute([$uid]);
    $val = $stmt->fetchColumn();
    return $val === false ? 'full' : $val;
}

// ---------- login throttling ----------
// A sliding window over the `login_attempts` table (migrate_v15.php):
// count failed attempts for this identifier in the last $windowMinutes,
// and block further tries once $maxAttempts is hit, until the oldest one
// in the window ages out. "Identifier" is 'admin' for the single shared
// admin login, or the normalized WhatsApp number for a passenger login —
// deliberately not IP-based, since IP is unreliable behind shared
// connections/NAT and the thing actually worth protecting is the
// account, not a network address. Old rows are pruned opportunistically
// on every check rather than needing a cron job, so the table never
// grows unbounded even though nothing ever explicitly truncates it.
function tooManyFailedLogins($pdo, $identifier, $maxAttempts = 5, $windowMinutes = 15) {
    $pdo->prepare("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)")->execute();
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE identifier = ? AND attempted_at >= (NOW() - INTERVAL ? MINUTE)"
    );
    $stmt->execute([$identifier, $windowMinutes]);
    return (int)$stmt->fetchColumn() >= $maxAttempts;
}

function recordFailedLogin($pdo, $identifier) {
    $pdo->prepare('INSERT INTO login_attempts (identifier) VALUES (?)')->execute([$identifier]);
}

// Called on a successful login so a legitimate sign-in isn't left
// counting toward the next lockout window alongside genuine attacker
// attempts.
function clearFailedLogins($pdo, $identifier) {
    $pdo->prepare('DELETE FROM login_attempts WHERE identifier = ?')->execute([$identifier]);
}
