-- KC Carpool — MySQL schema (v9: separate K→C / C→K time per day)
-- Fresh install: import this whole file via phpMyAdmin's Import tab, or:
--   mysql -u root < schema.sql
-- (XAMPP default is user "root" with no password, so just: mysql -u root < schema.sql)
--
-- Already running an earlier version with real data on the board? Don't
-- re-run this file — CREATE TABLE IF NOT EXISTS won't add new columns to
-- an existing table. Use migrate_v2.php (requests/users/rates), then
-- migrate_v3.php (publish/finalize), then migrate_v4.php (boarding/drop
-- points), then migrate_v5.php (WhatsApp numbers), then migrate_v6.php
-- (accounts + push), then migrate_v7.php (paid tracking), then
-- migrate_v8.php (admin profile + gender), then migrate_v9.php (separate
-- per-direction time), then migrate_v12.php (modify/cancel requests), then
-- migrate_v13.php (cancellation history + who-booked-it tracking), then
-- migrate_v14.php (expenses table, for the net-income report), then
-- migrate_v15.php (login_attempts table, for the brute-force throttle —
-- see auth.php), then migrate_v16.php (app_name column, so the admin can
-- rename the app), then migrate_v17.php (trip_logs table, for the live
-- Start trip/End trip journey timer + GPS distance), then migrate_v18.php
-- (boarding/drop coordinates on users, current position on trip_logs, for
-- the live per-passenger ETA on the trip banner/card), then migrate_v19.php
-- (passengers.status, for the Tentative/Confirmed distinction on an
-- accepted request), then migrate_v20.php (chat_messages and
-- admin_push_subscriptions, for the admin/passenger chat), then
-- migrate_v21.php (admin_profile.upi_vpa, passengers.reminder_sent,
-- users.last_payment_reminder_at, recurring_requests, admin_action_log),
-- then migrate_v22.php (payment_submissions, for self-reported UPI
-- payment references), then migrate_v23.php (webauthn_credentials, for
-- Face ID/Windows Hello/Android biometric "face lock" login), then
-- migrate_v24.php (face_credentials, for the camera-based face match
-- login option) instead — see README-SYNC-SETUP.md.

CREATE DATABASE IF NOT EXISTS kc_carpool CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE kc_carpool;

CREATE TABLE IF NOT EXISTS days (
  id INT AUTO_INCREMENT PRIMARY KEY,
  date DATE NOT NULL UNIQUE,
  kc_time VARCHAR(50) NOT NULL DEFAULT '8.30 - 6.00',
  ck_time VARCHAR(50) NOT NULL DEFAULT '8.30 - 6.00',
  published TINYINT(1) NOT NULL DEFAULT 0,
  -- roster_finalized (round 3) is kept only so nothing that still reads it
  -- breaks — round 152 replaced it with the per-leg pair below, following
  -- the same "one flag per leg" precedent kc_cancelled/ck_cancelled already
  -- set (see their own comment just below): a day's two rides are
  -- independent, so a single whole-day finalize flag meant the earlier
  -- leg's own 48-hour auto-finalize deadline also revealed the LATER leg's
  -- seat counts early, well before that leg's own 48 hours. Every actual
  -- read/write in this app now uses kc_roster_finalized/ck_roster_finalized
  -- instead.
  roster_finalized TINYINT(1) NOT NULL DEFAULT 0,
  kc_roster_finalized TINYINT(1) NOT NULL DEFAULT 0,
  ck_roster_finalized TINYINT(1) NOT NULL DEFAULT 0,
  -- Whole-trip cancellation (round 95), one flag per leg since a day's two
  -- rides are independent (the morning leg can be called off without
  -- touching the evening one). Cancelling a leg from the Board clears every
  -- confirmed passenger already on it (see cancel_trip in api.php) and
  -- blocks that leg from "Request a seat" going forward, on top of
  -- whatever push/WhatsApp notice the admin sent — this pair of columns is
  -- what makes the cancelled state stick around afterward, for anyone who
  -- opens the app later rather than reading the notice in the moment.
  -- reason is free text, optional, shown in both the notice and the app.
  kc_cancelled TINYINT(1) NOT NULL DEFAULT 0,
  ck_cancelled TINYINT(1) NOT NULL DEFAULT 0,
  kc_cancel_reason VARCHAR(200) NULL,
  ck_cancel_reason VARCHAR(200) NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  default_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  boarding_point VARCHAR(150) NULL,
  drop_point VARCHAR(150) NULL,
  -- One-time GPS pin for boarding_point/drop_point above (set from the
  -- admin's Users & rates tab, e.g. by standing at the spot and tapping
  -- "use my current location"). NULL until an admin sets it — the text
  -- address always works and displays on its own; these coordinates are
  -- only needed to compute a live distance/ETA on the trip banner/card, so
  -- that feature simply degrades to "location not set yet" for anyone
  -- without a pin rather than failing.
  boarding_lat DECIMAL(10,7) NULL,
  boarding_lng DECIMAL(10,7) NULL,
  drop_lat DECIMAL(10,7) NULL,
  drop_lng DECIMAL(10,7) NULL,
  whatsapp_number VARCHAR(20) NULL,
  password_hash VARCHAR(255) NULL,
  gender ENUM('Male','Female','Other') NULL,
  -- Round 181 — two kinds of registered users. 'full' (the only value that
  -- ever existed before this) is Option 1, "Carpool + More for you" —
  -- everything this app has always offered. 'entertainment' is the new
  -- Option 2, "Only for Entertainment" — never books a ride, only ever
  -- sees the "More for you" perks, and is kept fully separate from 'full'
  -- accounts in every social/multiplayer feature (Games Zone opponents/
  -- challenges, Group Rooms, and the 2048/Race leaderboards) — see
  -- api.php's own comments at games_opponents/games_challenge/
  -- grouproom_create/game2048_leaderboard/race_leaderboard for exactly how.
  account_type ENUM('full','entertainment') NOT NULL DEFAULT 'full',
  active TINYINT(1) NOT NULL DEFAULT 1,
  -- When this passenger last got a "you still owe ₹X" push (see
  -- send_payment_reminders in api.php) — not a per-trip thing like
  -- passengers.reminder_sent below, just "don't nudge the same person
  -- again within a few days even if the external scheduler fires more
  -- often than that."
  last_payment_reminder_at DATETIME NULL,
  -- Round 115 — when this passenger last saw the "🎁 New in More for you"
  -- one-time nudge on their own dashboard (see more_for_you_update_at
  -- below and my_ack_more_for_you_update in api.php). NULL means they've
  -- never seen any update yet, so the very next one they log in for will
  -- show it — the same "NULL means nothing to show yet" pattern as
  -- announcement_text/last_payment_reminder_at.
  mfy_update_seen_at DATETIME NULL,
  -- One passenger, one device at a time (migrate_v29.php / round 87): the
  -- random token minted by whichever login most recently succeeded for
  -- this account. Every request from an older, still-open session on a
  -- different device carries the PREVIOUS token and fails the check in
  -- auth.php's userSessionTokenStillValid(), logging that device out on
  -- its very next request. NULL for an account that has never logged in
  -- since this column existed.
  active_session_token VARCHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_whatsapp (whatsapp_number)
) ENGINE=InnoDB;

-- A passenger's standing "book me automatically" rule — e.g. "every Mon
-- and Wed, K->C". Applied the moment a matching day is created (add_day
-- or generate_week in api.php), same as if the passenger had opened the
-- app and requested that date/leg themselves right away — it still goes
-- through the normal pending-request/admin-approval flow, this just saves
-- them the trip of asking every week. `active` lets a passenger pause a
-- rule without losing it. One row per (user, weekday, leg) combination.
CREATE TABLE IF NOT EXISTS recurring_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  weekday ENUM('Sun','Mon','Tue','Wed','Thu','Fri','Sat') NOT NULL,
  leg ENUM('kc','ck') NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_weekday_leg (user_id, weekday, leg),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- status 'handled' is distinct from 'assigned': 'assigned' means "this
-- request got an actual seat" (a passengers row exists for it), while
-- 'handled' means "this was a modify/cancel ticket about an already-
-- confirmed trip, and the admin has acted on it" — it deliberately does
-- NOT create/touch a passengers row, so it can't double up a booking.
-- 'cancelled' means a confirmed booking was actively removed (by the
-- admin, from the Board) after having been assigned — as opposed to
-- 'declined', which means a request was never granted a seat in the
-- first place. `created_by` records whether the booking this row
-- represents was self-submitted by the passenger or added directly by
-- the admin — since round 43, every booking (either origin) gets a row
-- here, making this table the full history ledger for the app, not just
-- self-submitted requests.
CREATE TABLE IF NOT EXISTS requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  date DATE NOT NULL,
  leg ENUM('kc','ck') NOT NULL,
  status ENUM('pending','assigned','declined','handled','cancelled') NOT NULL DEFAULT 'pending',
  type ENUM('new','modify','cancel') NOT NULL DEFAULT 'new',
  created_by ENUM('passenger','admin') NOT NULL DEFAULT 'passenger',
  note VARCHAR(300) NULL,
  -- The admin's own reason for declining this request (round 131) — always
  -- present on a 'declined' row now that the Requests tab requires one
  -- before it'll submit a decline, kept alongside the passenger's own
  -- `note` above (their side of the story) rather than overwriting it.
  -- NULL for every other status.
  decline_reason VARCHAR(300) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Round 139 — "double request will not send to Admin for trip booking."
  -- A generated column that's non-NULL only while status='pending' (NULL
  -- for every other status — declined/assigned/handled/cancelled rows for
  -- the same user/date/leg/type are untouched history, not duplicates),
  -- with a unique index on it below. MySQL's unique index treats every
  -- NULL as distinct, so any number of non-pending rows can share the same
  -- user/date/leg/type — only two simultaneously *pending* ones for the
  -- same combination are impossible. This is the real, race-proof
  -- guarantee api.php's own my_request_create check (a plain SELECT before
  -- INSERT) can't fully provide by itself — see the comment there.
  -- VIRTUAL rather than STORED deliberately: adding a STORED generated
  -- column to a table that has its own foreign key (requests.user_id →
  -- users.id) forces MySQL's ALGORITHM=COPY table-rebuild path, which hits
  -- a real MySQL 8.0 bug (`ERROR 1215: Cannot add foreign key constraint`,
  -- reproduced against this app's own schema even with foreign_key_checks
  -- explicitly disabled). VIRTUAL needs no stored value to backfill, so it
  -- adds via a plain metadata-only ALTER — same computed value on every
  -- read, same unique-index guarantee, no rebuild involved.
  pending_dedupe_key VARCHAR(40) GENERATED ALWAYS AS (
    CASE WHEN status = 'pending' THEN CONCAT(user_id, '_', date, '_', leg, '_', type) ELSE NULL END
  ) VIRTUAL,
  UNIQUE KEY uniq_pending_request (pending_dedupe_key),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS passengers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  day_id INT NOT NULL,
  leg ENUM('kc','ck') NOT NULL,
  name VARCHAR(100) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  user_id INT NULL,
  request_id INT NULL,
  rate DECIMAL(10,2) NULL,
  paid TINYINT(1) NOT NULL DEFAULT 0,
  -- 'tentative' means the admin accepted this request but hasn't locked it
  -- in yet (the "Tentative" button on the Requests tab, instead of
  -- "Assign") — the seat still exists and counts toward capacity exactly
  -- like a normal booking everywhere (Board, Collection, dashboards), it
  -- just displays with a distinct badge/colour until the admin taps
  -- "Confirm" on it (passenger_confirm in api.php), which flips this back
  -- to 'confirmed'. Every other way a seat gets created (add_passenger,
  -- older data) defaults straight to 'confirmed' — this column only ever
  -- starts as 'tentative' when request_assign is explicitly called that way.
  status ENUM('confirmed','tentative') NOT NULL DEFAULT 'confirmed',
  -- Set the moment a departure-reminder push actually goes out for this
  -- specific booking (see send_departure_reminders in api.php) — a plain
  -- boolean-via-NULL check, so the external scheduler that calls that
  -- endpoint can fire every few minutes without the same passenger ever
  -- getting the same "your ride leaves soon" nudge twice.
  reminder_sent DATETIME NULL,
  FOREIGN KEY (day_id) REFERENCES days(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- A passenger's own self-reported record of having paid for one specific
-- trip — the free alternative to a real payment-gateway integration
-- (which needs a registered merchant account with KYC before it can
-- exist at all). After using the per-trip UPI pay link, a passenger
-- pastes the reference/UTR number their UPI app shows back into the
-- app, which lands here as 'pending'. The admin reviews it on the new
-- Payments tab against their own UPI app's transaction list; confirming
-- flips the linked `passengers.paid` flag (the same one the Collection
-- tab's own "Mark paid" toggle already reads, so there's nothing else to
-- keep in sync), while rejecting requires a reason, which the passenger
-- sees back on their own dashboard along with the option to try again.
-- One passenger can have several rows for the same passenger_id over
-- time (a rejected attempt followed by a fresh one) — the app always
-- reads the most recent row for a given trip, never deletes old ones, so
-- the full back-and-forth stays on record.
CREATE TABLE IF NOT EXISTS payment_submissions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  passenger_id INT NOT NULL,
  user_id INT NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  reference_number VARCHAR(100) NOT NULL,
  status ENUM('pending','confirmed','rejected') NOT NULL DEFAULT 'pending',
  reject_reason VARCHAR(300) NULL,
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_at DATETIME NULL,
  reviewed_by VARCHAR(50) NULL,
  INDEX idx_passenger_status (passenger_id, status),
  FOREIGN KEY (passenger_id) REFERENCES passengers(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- One row per passenger's "Forgot password?" submission (round 80). The
-- new password is hashed immediately and held here — users.password_hash
-- is never touched until the admin approves the request on the Password
-- resets tab, mirroring payment_submissions above (self-reported, only
-- takes effect after admin review). A passenger can have several rows
-- over time (a rejected attempt followed by a fresh one, or a repeat
-- reset later) — the app always upserts the most recent *pending* row for
-- a given user rather than accumulating duplicates, but old
-- approved/rejected rows are never deleted, so the history stays on
-- record.
CREATE TABLE IF NOT EXISTS password_reset_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  new_password_hash VARCHAR(255) NOT NULL,
  status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  reject_reason VARCHAR(300) NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_at DATETIME NULL,
  decided_by VARCHAR(50) NULL,
  INDEX idx_user_status (user_id, status),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Admin login(s), moved off the plain constants in admin_config.php
-- (round 82) — id is the same "slot" number (1, or 2 for a second named
-- admin) that WebAuthn/face-lock credentials already scope themselves by.
-- Left empty on a fresh install; migrate_v28.php is what actually seeds a
-- row (hashing whatever admin_config.php's $ADMIN_PASSWORD/$ADMIN_PASSWORD_2
-- currently hold) — api.php's login/adminDbRows() fall back to those same
-- constants directly whenever this table is empty, so a fresh install
-- works identically before and after that migration ever runs.
CREATE TABLE IF NOT EXISTS admins (
  id INT PRIMARY KEY,
  name VARCHAR(50) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- One row per enrolled device/authenticator for the "face lock" login
-- option (Face ID, Windows Hello, Android face/fingerprint unlock) — see
-- webauthn_helper.php. owner_type + owner_ref together name whichever
-- account this credential unlocks: ('admin', '1'/'2' — the admin
-- "slot", since the admin isn't a row in `users`) or ('passenger',
-- users.id). Only credential_id/public_key/sign_count are ever needed to
-- verify a future login — nothing about what the face/fingerprint
-- actually looked like is stored here or anywhere else in this app; that
-- comparison happens entirely on the user's own device, inside their
-- browser/OS, before this table is ever touched.
CREATE TABLE IF NOT EXISTS webauthn_credentials (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_type ENUM('admin','passenger') NOT NULL,
  owner_ref VARCHAR(32) NOT NULL,
  credential_id VARBINARY(255) NOT NULL,
  public_key TEXT NOT NULL,
  sign_count INT UNSIGNED NOT NULL DEFAULT 0,
  label VARCHAR(100) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  UNIQUE KEY uniq_credential_id (credential_id),
  INDEX idx_owner (owner_type, owner_ref)
) ENGINE=InnoDB;

-- The second, independent "face lock" option — an actual camera-based
-- face match (face-api.js, running entirely in the browser), rather than
-- the device's own Face ID/Windows Hello (see webauthn_credentials
-- above). Unlike that table, this one DOES store something derived from
-- a person's face: a 128-number "descriptor" (a mathematical fingerprint
-- of the face's geometry, computed by the recognition model) — never the
-- photo or video itself, which never leaves the browser. Still, a
-- descriptor is real biometric data in a way a WebAuthn public key isn't,
-- and without expensive liveness detection this method can potentially
-- be fooled by a photo — see faceapi_helper.php and the enrollment UI's
-- own warning text for the full tradeoff.
CREATE TABLE IF NOT EXISTS face_credentials (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_type ENUM('admin','passenger') NOT NULL,
  owner_ref VARCHAR(32) NOT NULL,
  descriptor MEDIUMTEXT NOT NULL,
  label VARCHAR(100) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used_at DATETIME NULL,
  INDEX idx_owner (owner_type, owner_ref)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  endpoint VARCHAR(500) NOT NULL,
  p256dh VARCHAR(255) NOT NULL,
  auth VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_endpoint (endpoint),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- The admin's own push subscriptions — separate from push_subscriptions
-- above because that table is keyed on users.id, and the admin isn't a
-- row in `users` (one shared login, not a passenger account). Same shape
-- otherwise; see sendPushToAdmin() in push_helper.php. No user_id to key
-- on, so unsubscribing (like push_subscriptions) just deletes by the
-- browser's own endpoint.
CREATE TABLE IF NOT EXISTS admin_push_subscriptions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  endpoint VARCHAR(500) NOT NULL,
  p256dh VARCHAR(255) NOT NULL,
  auth VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_endpoint (endpoint)
) ENGINE=InnoDB;

-- One private thread per passenger, shared with the admin — not a group
-- chat. `user_id` identifies whose thread a row belongs to regardless of
-- who sent it; `sender` says which side wrote it. `read_at` is set once
-- the *other* party has actually seen the message (opening the thread
-- marks the other side's messages read) — used for the unread-count
-- badges on both the admin's Chat tab and the passenger's floating chat
-- button. A message is never edited or deleted once sent.
CREATE TABLE IF NOT EXISTS chat_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  sender ENUM('admin','passenger') NOT NULL,
  message VARCHAR(1000) NOT NULL,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_user_time (user_id, created_at)
) ENGINE=InnoDB;

-- A single row (id=1) holding the admin's own profile. whatsapp_number,
-- start_point, and end_point are shown to logged-in passengers on their
-- dashboard (so they know how to reach the driver and roughly where the
-- driver's own commute runs); gender is not shown anywhere, it's just
-- part of the admin's own record.
CREATE TABLE IF NOT EXISTS admin_profile (
  id INT PRIMARY KEY,
  whatsapp_number VARCHAR(20) NULL,
  start_point VARCHAR(150) NULL,
  end_point VARCHAR(150) NULL,
  gender ENUM('Male','Female','Other') NULL,
  -- Shown everywhere the app used to hardcode "KC Carpool" — page titles,
  -- headers, the chat widget, WhatsApp message templates, push
  -- notifications, and the PWA install name (see manifest.php). Editable
  -- by the admin from the Profile tab. NOT NULL with a default so every
  -- page always has something sensible to show even before an admin ever
  -- touches this field.
  app_name VARCHAR(60) NOT NULL DEFAULT 'KC Carpool',
  -- The admin's own UPI ID (e.g. "name@upi") — when set, a passenger's
  -- dashboard shows a "Pay ₹X" button next to any unpaid confirmed trip
  -- that opens a upi://pay deep link pre-filled with this VPA and the
  -- amount due, the same free click-to-open pattern the WhatsApp links
  -- already use elsewhere in this app. NULL (the default) just means that
  -- button doesn't show — nothing else about the Collection tab changes.
  upi_vpa VARCHAR(100) NULL,
  -- Admin-controlled on/off switch for the passenger-facing payment flow
  -- (the "Pay" button + payment-reference submission on the dashboard's
  -- "Payment due" card) — added so the admin can pause that feature (e.g.
  -- "coming soon in Phase 2") without losing anything else: the due amount
  -- still shows to passengers, and the admin's own Collection/Payments
  -- tabs, paid toggle, and reports are entirely unaffected by this flag —
  -- see round 78's notes. Defaults to on (1) so every existing install
  -- keeps behaving exactly as before until an admin explicitly turns it off.
  payments_enabled TINYINT(1) NOT NULL DEFAULT 1,
  -- The admin's single editable announcement (round 103), shown read-only
  -- on the public board and every passenger's dashboard, and with Edit/
  -- Share controls on the admin's own — see getAnnouncement()/
  -- set_announcement in api.php. NULL means nothing posted (the normal,
  -- default state); an existing install picks these up via
  -- migrate_v35.php, since ALTER TABLE ADD COLUMN isn't retroactive.
  announcement_text TEXT NULL,
  announcement_updated_at DATETIME NULL,
  -- Round 107 — "publish to passengers" switches for the News/
  -- Entertainment tiles under "More for you," set inline on the admin's
  -- own copies of those tiles (not from this Profile tab at all). Both
  -- default OFF: a passenger never sees either tile until the admin has
  -- tried it out from their own preview and flipped it on. Weather and
  -- Games need no such switch — always visible, on both the admin's and
  -- every passenger's dashboard. An existing install picks these up via
  -- migrate_v36.php, same reasoning as announcement_text above.
  news_published TINYINT(1) NOT NULL DEFAULT 0,
  entertainment_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 113 — how many seats the car actually has, admin-editable from
  -- the Profile tab instead of the hardcoded `MAX_SEATS = 4` every
  -- frontend used to carry independently. Read by getSchedule() and
  -- handed to every frontend as a top-level `max_seats` field on the same
  -- `schedule`/`admin_schedule` response they already fetch, so a 5- or
  -- 6-seater car is one setting change, not a code edit. Defaults to 4 so
  -- an existing install's behavior doesn't change until the admin touches
  -- this.
  max_seats INT NOT NULL DEFAULT 4,
  -- Round 114 — same "publish to passengers" pattern as news_published/
  -- entertainment_published above, extended to four more free, zero-
  -- external-cost "More for you" additions (a daily Sudoku puzzle, an Air
  -- Quality reading, a Sun & Moon card, and a passenger's own "My commute
  -- stats" recap) — at the admin's own explicit request to preview every
  -- new addition here first and only turn on the ones worth keeping,
  -- rather than have anything new appear for real passengers immediately.
  -- All four default OFF for the same reason news/entertainment do.
  puzzle_published TINYINT(1) NOT NULL DEFAULT 0,
  aqi_published TINYINT(1) NOT NULL DEFAULT 0,
  sunmoon_published TINYINT(1) NOT NULL DEFAULT 0,
  stats_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 123 — same pattern again, for the Essentials card (a curated
  -- list of daily-need app links: WhatsApp, Google Maps, UPI apps,
  -- IRCTC, DigiLocker, and similar — see ESSENTIAL_APPS in api.php).
  essentials_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 134 — same pattern, for the new Recipe of the Day card (a
  -- same-for-everyone recipe pulled from TheMealDB's free API — see
  -- daily_recipes below).
  recipe_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 136 — same pattern, for the new Destination of the Day card (a
  -- same-for-everyone Indian travel destination pulled from Wikipedia's
  -- free REST API — see daily_destinations below).
  destination_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 147 — same pattern, for the new Trending Reels card (daily
  -- trending short-form videos pulled from the YouTube Data API — see
  -- reels_cache below).
  reels_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 169 — same pattern, for the new Trending Songs card (daily top
  -- chart pulled from Apple's free chart+lookup endpoints — see
  -- daily_songs below).
  songs_published TINYINT(1) NOT NULL DEFAULT 0,
  -- Round 115 — "admin just newly published something under More for
  -- you" announcement, set automatically the moment any of the six
  -- *_published flags above flips from off to on (see admin_profile_update
  -- in api.php) — the admin never edits this directly, unlike
  -- announcement_text above. NULL means nothing to announce. Shown two
  -- ways: the public board displays it as a banner for the first 24 hours
  -- only (getMoreForYouUpdateForPublic() re-checks the age on every load,
  -- so it simply stops appearing on its own — no dismiss needed); a
  -- logged-in passenger's dashboard shows it once, the first time they
  -- visit after it was posted (compared against their own
  -- users.mfy_update_seen_at, no 24-hour limit there since it naturally
  -- resolves once seen).
  more_for_you_update_text VARCHAR(300) NULL,
  more_for_you_update_at DATETIME NULL,
  -- Round 144 — the "What's New" splash: a full-screen, admin-composed
  -- announcement of recent app updates shown once to every unique visitor
  -- of the PUBLIC board (index.html only — registered passengers on
  -- dashboard.html aren't shown this), until they dismiss it. Unlike
  -- announcement_text above (a single free-text notice, editable in
  -- place) this is a manually admin-*pushed* list of points: the admin
  -- writes one line per update, most important first, and every push
  -- bumps whats_new_version — a visitor's browser remembers the highest
  -- version it has ever dismissed (localStorage, since a public-board
  -- visitor has no account to store this against server-side), so a
  -- fresh push reaches everyone again even if they'd dismissed an older
  -- one, while an already-dismissed version never reappears for that same
  -- visitor/device. whats_new_points is a JSON array of strings (see
  -- getWhatsNewSplash()/whats_new_push in api.php); NULL/empty means
  -- nothing pushed yet (or the admin explicitly cleared it), in which
  -- case the splash simply never shows — no visitor ever sees an empty
  -- one. whats_new_version starts at 0 (nothing dismissed can ever be
  -- "newer" than 0) and only increments on a real push, never on a clear,
  -- so clearing can't accidentally make a stale dismissed version look
  -- unseen again.
  whats_new_title VARCHAR(150) NULL,
  whats_new_points TEXT NULL,
  whats_new_version INT NOT NULL DEFAULT 0,
  whats_new_pushed_at DATETIME NULL
) ENGINE=InnoDB;

INSERT INTO admin_profile (id) VALUES (1) ON DUPLICATE KEY UPDATE id = id;

-- Round 107 — the admin's own "More for you" shadow identity. `admins`
-- above is left empty on a fresh install (migrate_v28.php or admin_config.php's
-- constants are what actually establish an admin login), so there's no
-- admin row yet to copy a name from at schema-import time; run
-- migrate_v36.php once you've logged into admin.html at least once and it
-- will seed one shadow row per admin slot (ids -1 and -2) — real
-- passenger ids are always positive (AUTO_INCREMENT from 1), so these
-- negative ids are a permanent, safe way to tell the admin's own "More for
-- you" testing apart from every real passenger — see currentMoreForYouUserId()
-- in auth.php and migrate_v36.php's own comment for the full reasoning.

-- An audit trail of admin actions that change real booking/passenger
-- state — who assigned/declined a request, removed someone from a trip,
-- deleted a day, or edited a passenger's name/rate, and when.
-- `admin_name` comes from $_SESSION['admin_name'] (see the login action in
-- api.php) — 'Admin' for every install that hasn't set up a second named
-- admin login, or whichever of the (up to two) configured names actually
-- logged in, once one has. `details` is a short free-text description,
-- not a structured diff — this is meant to be read by a human glancing
-- down a list, not parsed back out by code.
CREATE TABLE IF NOT EXISTS admin_action_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  admin_name VARCHAR(50) NOT NULL,
  action VARCHAR(50) NOT NULL,
  details VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_created (created_at)
) ENGINE=InnoDB;

-- Money the admin spent running the carpool (fuel, maintenance, tolls,
-- whatever comes up) — free-text description rather than a fixed category
-- list, so a new kind of expense never needs a code change. Not tied to
-- any user; this is the admin's own spending, not anything owed by or to
-- a passenger. Used together with the Collection & payment report to
-- compute a net income figure (collected minus expenses) for a date range.
CREATE TABLE IF NOT EXISTS expenses (
  id INT AUTO_INCREMENT PRIMARY KEY,
  date DATE NOT NULL,
  description VARCHAR(200) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- A sliding-window brute-force throttle for both logins (admin and
-- passenger) — see tooManyFailedLogins()/recordFailedLogin()/
-- clearFailedLogins() in auth.php. `identifier` is 'admin' for the one
-- shared admin login, or a passenger's normalized WhatsApp number.
-- Deliberately NOT keyed on anything permanent about a real person (no
-- user_id foreign key) since a failed passenger login might not even
-- match a real account. Old rows get pruned opportunistically by the
-- throttle check itself, not by anything scheduled, so this never needs
-- maintenance and never grows unbounded.
CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  identifier VARCHAR(50) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_identifier_time (identifier, attempted_at)
) ENGINE=InnoDB;

-- One row per physical drive actually made (Board → 🚀 Start trip → 🏁 End
-- trip), separate from `days`/`passengers` above — those track who is
-- booked on a leg, this tracks the drive itself: how long it took and how
-- far it went, timed live in the browser from the moment Start trip is
-- pressed until End trip is pressed. `status` distinguishes a trip
-- currently under way ('active') from a normal finished one ('completed')
-- and one the admin discarded — e.g. Start trip tapped by mistake
-- ('discarded') — a discarded row is kept rather than deleted so it never
-- just vanishes from the log unexplained. Only one row is ever 'active' at
-- a time (enforced in api.php's trip_start, not here — MySQL has no easy
-- "at most one row where status=X" constraint). distance_km is filled in
-- from the browser's GPS while the trip runs, or typed in by hand if
-- location isn't available/permitted; distance_source records which one it
-- was so the admin can tell an automatic reading from a guess later.
-- duration_seconds is computed server-side from started_at/ended_at (not
-- trusted from the browser) so it can't drift from clock changes, tab
-- suspension, etc.
CREATE TABLE IF NOT EXISTS trip_logs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  day_id INT NOT NULL,
  leg ENUM('kc','ck') NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  duration_seconds INT NULL,
  distance_km DECIMAL(6,2) NULL,
  distance_source ENUM('gps','manual') NULL,
  -- Most recently accepted GPS fix while this trip is 'active' — pushed up
  -- periodically by the admin's own browser alongside distance_km (see
  -- trip_update_progress in api.php). Lets every passenger's live card, and
  -- the admin's own passenger-ETA list, compute a straight-line distance
  -- and rough ETA to each passenger's drop point without any device but
  -- the admin's doing GPS work. Cleared implicitly by the next trip (a new
  -- row) — never read once status leaves 'active'.
  current_lat DECIMAL(10,7) NULL,
  current_lng DECIMAL(10,7) NULL,
  status ENUM('active','completed','discarded') NOT NULL DEFAULT 'active',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (day_id) REFERENCES days(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Daily news headlines (round 89) — cached server-side once a day by the
-- secret-gated 'refresh_news' action (see cron_config.php), never fetched
-- live by a passenger's own dashboard load. One row per scope; each
-- refresh overwrites that scope's row in place (ON DUPLICATE KEY UPDATE),
-- so a passenger always reads whatever the last successful fetch found —
-- a single failed fetch for one scope just leaves that scope's old
-- headlines in place rather than wiping it blank. headlines_json is a
-- plain JSON array of {title, link, source, published_at}, kept as text
-- rather than a normalized table since these rows are wholesale replaced
-- daily, never queried/filtered by an individual headline's fields.
-- scope was originally a fixed ENUM('state','country','world'); round 119
-- widened it to a plain VARCHAR (see migrate_v41.php) so it can also hold
-- dynamic keys like "geo:West Bengal:bn" now that the "state" scope is
-- resolved from a passenger's own live location + regional-language
-- toggle rather than always being the same fixed feed.
CREATE TABLE IF NOT EXISTS news_cache (
  id INT AUTO_INCREMENT PRIMARY KEY,
  scope VARCHAR(80) NOT NULL,
  headlines_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  UNIQUE KEY scope_unique (scope)
) ENGINE=InnoDB;

-- Round 119 — caches a live lat/lng's resolved state/country (via
-- OpenStreetMap's free Nominatim reverse-geocoding service) so News's
-- geolocation-based region only ever needs to ask Nominatim once per
-- ~11km area (lat/lng rounded to 1 decimal degree), not on every single
-- dashboard load from every passenger — both for speed and to respect
-- Nominatim's own usage policy against repeat lookups. See
-- resolveNewsRegion() in api.php.
CREATE TABLE IF NOT EXISTS geo_region_cache (
  lat_rounded DECIMAL(4,1) NOT NULL,
  lng_rounded DECIMAL(5,1) NOT NULL,
  state VARCHAR(100) NOT NULL,
  country VARCHAR(100) NULL,
  country_code VARCHAR(2) NOT NULL,
  resolved_at DATETIME NOT NULL,
  PRIMARY KEY (lat_rounded, lng_rounded)
) ENGINE=InnoDB;

-- Round 121 — caches a live lat/lng's resolved locality name (city/town/
-- village, occasionally with a suburb prefix) via the same free Nominatim
-- service as geo_region_cache above, but rounded to 2 decimal degrees
-- (~1.1km) instead of 1 (~11km), since a locality name needs to be far
-- more specific than "which state." Lets the Weather card show a real
-- place name for a passenger's live current-location reading instead of
-- generic "Your current location" text. See resolveLocalityLabel() in
-- api.php.
CREATE TABLE IF NOT EXISTS geo_locality_cache (
  lat_rounded DECIMAL(5,2) NOT NULL,
  lng_rounded DECIMAL(6,2) NOT NULL,
  label VARCHAR(150) NOT NULL,
  resolved_at DATETIME NOT NULL,
  PRIMARY KEY (lat_rounded, lng_rounded)
) ENGINE=InnoDB;

-- This week's Web series / Movies picks (round 102) — same shape and same
-- discipline as news_cache just above: cached server-side once a day by
-- the secret-gated 'refresh_movies' action (see cron_config.php and
-- movies_config.php.example), never fetched live by a passenger's own
-- dashboard load (the one exception, round 133's 'movies_search', calls
-- TMDB live and never touches this table at all). One row per scope
-- ('movies' or 'webseries'); each refresh overwrites that scope's row in
-- place. items_json is a JSON object {items, coming_soon} (round 133 —
-- previously just a plain array; see 'my_movies' in api.php for how an
-- older plain-array row is still read as "items, no coming_soon yet"
-- until the next refresh). coming_soon is always [] for the webseries
-- scope. Each entry in either list is one enriched title —
-- {tmdb_id, media_type, title, language, language_label, overview,
-- poster_url, release_date, platform_label, platform_type
-- ('ott'|'theatrical'|null), genres, rating, vote_count, runtime_minutes,
-- trailer_key, cast} — built from The Movie Database's free API (an API
-- key you obtain yourself, no cost — see movies_config.php.example)
-- filtered to Hindi/Bengali/English. `items` is this week's new releases,
-- topped up with currently-popular titles in each language when a given
-- week has few or no brand-new ones (Bengali especially can have thin
-- weeks) so the screen is never left looking broken/empty. `coming_soon`
-- (movies only) is whatever's releasing in the next 30 days, with no such
-- top-up — a language genuinely having nothing coming up is left as-is.
CREATE TABLE IF NOT EXISTS movies_cache (
  id INT AUTO_INCREMENT PRIMARY KEY,
  scope ENUM('movies','webseries') NOT NULL,
  items_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  UNIQUE KEY scope_unique (scope)
) ENGINE=InnoDB;

-- Lightweight time-pass games for registered passengers (round 90; Connect
-- 4 and Rock-Paper-Scissors added round 141) — a 1v1 match two registered
-- passengers can play against each other, and a solo five-question Daily
-- Trivia quiz. None of this is core carpool functionality; it all lives
-- under the passenger dashboard's "More for you" tile alongside
-- Weather/Daily news. A challenge is sent the same way every other
-- passenger-to-passenger nudge in this app is (in-app only, notified via
-- push — see games_challenge in api.php), not a WhatsApp message; once
-- both are in the match, the dashboard polls games_state every couple of
-- seconds while the match screen is open so a move shows up on the other
-- player's screen almost immediately without needing a real
-- websocket/live-connection server (this app runs on plain shared
-- PHP/MySQL hosting, which typically can't host one) — see the round 90
-- Built section in the project doc for the full design and why polling
-- was chosen over true push here.
CREATE TABLE IF NOT EXISTS game_matches (
  id INT AUTO_INCREMENT PRIMARY KEY,
  -- Round 90's own comment already anticipated this: kept as an ENUM (not
  -- hardcoded to just Tic-Tac-Toe) specifically so a second game type
  -- could reuse this same match/turn/result shape later without a new
  -- table — round 141 added Connect 4/RPS, round 148 added Chess.
  game_type ENUM('tictactoe','connect4','rps','chess') NOT NULL DEFAULT 'tictactoe',
  -- player1 is always the challenger and always plays 'X'/red/goes-first;
  -- player2 is whoever was challenged and always plays 'O'/yellow. Rock-
  -- Paper-Scissors doesn't have a "goes first" (both choose at once each
  -- round) but keeps the same player1/player2 challenger/challenged
  -- convention for consistency.
  player1_id INT NOT NULL,
  player2_id INT NOT NULL,
  status ENUM('pending','active','completed','declined','cancelled') NOT NULL DEFAULT 'pending',
  -- Tic-Tac-Toe: 9 characters, left-to-right/top-to-bottom, each 'X', 'O',
  -- or '-' for an empty square. Connect 4: 42 characters (6 rows x 7
  -- columns, same left-to-right/top-to-bottom order, row 0 = top), each
  -- 'X'/'O'/'-'. Unused (stays at its default) for rps, which has no
  -- board at all.
  board VARCHAR(42) NOT NULL DEFAULT '------------------------------------------',
  -- Whose turn it is right now — NULL until the match is actually
  -- accepted (a 'pending' invite has no turn yet), then flips between
  -- player1_id/player2_id after every valid move, and goes back to NULL
  -- once the match is 'completed'/'declined'/'cancelled'. Meaningless for
  -- rps, which has both players act every round rather than alternating.
  turn_user_id INT NULL,
  result ENUM('player1_win','player2_win','draw') NULL,
  -- Rock-Paper-Scissors only (round 141) — best-of-3, decided one
  -- simultaneous round at a time. Each round: both choices land here,
  -- whoever doesn't already have a NULL choice waits for the other; the
  -- moment both are set the round is scored, *_rounds_won is bumped, both
  -- choice columns reset to NULL, and rps_round advances — until either
  -- side reaches 2 round wins, which completes the match the same way a
  -- Tic-Tac-Toe win does (status/result set, turn_user_id cleared).
  player1_choice VARCHAR(8) NULL,
  player2_choice VARCHAR(8) NULL,
  player1_rounds_won TINYINT NOT NULL DEFAULT 0,
  player2_rounds_won TINYINT NOT NULL DEFAULT 0,
  rps_round TINYINT NOT NULL DEFAULT 1,
  -- Whoever chose FIRST in a round is done and waiting the moment they
  -- submit — by the time they next poll games_state, the round may
  -- already be scored and player1_choice/player2_choice already reset to
  -- NULL for the next one, so they'd never see what either side actually
  -- played. These two hold the just-completed round's choices (overwritten
  -- every round, cleared to NULL only at the very start of a fresh match)
  -- purely so games_state can always show "what just happened" to both
  -- players, not only to whoever happened to be the second to choose.
  last_round_player1_choice VARCHAR(8) NULL,
  last_round_player2_choice VARCHAR(8) NULL,
  -- Chess only (round 148) — a full board position needs far more than
  -- `board`'s 42 characters, and the shape (piece placement, castling
  -- rights, en-passant target, move counters) is genuinely different from
  -- every other game type's, so it gets its own column entirely rather
  -- than trying to shoehorn it into `board`. One JSON object:
  -- {board, turn, castling, ep, halfmove, fullmove, last_move} — see
  -- chessInitialState()/chessApplyMoveToBoard() in api.php's own Chess
  -- section for the full shape and the legal-move engine that reads and
  -- writes it. NULL/unused for every other game type.
  chess_state MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (player1_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (player2_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Race (round 148) — a second solo, entirely client-side game (see 2048's
-- own comment just below for the shared reasoning): dodging lanes of
-- oncoming traffic needs no opponent and no per-frame server round trip,
-- so this is the exact same one-row-per-passenger best-score shape as
-- game_2048_scores, just for a different game.
CREATE TABLE IF NOT EXISTS game_race_scores (
  user_id INT PRIMARY KEY,
  best_score INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 2048 (round 141) — a solo puzzle, played entirely client-side (no
-- server round-trip needed per move, unlike every other game on this
-- page — there's no opponent or shared state to keep in sync mid-game),
-- so the only thing the server ever needs to know is each passenger's own
-- best score, to power a simple all-passengers leaderboard. One row per
-- passenger, updated only when a new game beats their own best.
CREATE TABLE IF NOT EXISTS game_2048_scores (
  user_id INT PRIMARY KEY,
  best_score INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- A small, fixed general-knowledge question bank (seeded below) — the
-- Daily Trivia quiz picks 5 of these deterministically by date (see
-- trivia_today in api.php) so every passenger who plays on a given day
-- gets the exact same 5 questions, the way a real "daily quiz" should.
-- `active` lets the admin retire a question later without a destructive
-- delete (nothing currently exposes an admin UI to toggle it, but the
-- column exists so a question can be turned off directly in the database
-- if one ever turns out to be wrong/ambiguous, without breaking any past
-- trivia_attempts row that already referenced it).
CREATE TABLE IF NOT EXISTS trivia_questions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  question VARCHAR(300) NOT NULL,
  option_a VARCHAR(150) NOT NULL,
  option_b VARCHAR(150) NOT NULL,
  option_c VARCHAR(150) NOT NULL,
  option_d VARCHAR(150) NOT NULL,
  correct_option ENUM('a','b','c','d') NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uniq_question (question)
) ENGINE=InnoDB;

-- One row per passenger per day they actually complete the quiz — the
-- UNIQUE key is what actually enforces "once a day," not just
-- application logic, so a race (e.g. a double-tap submit) can't create
-- two attempts for the same passenger on the same date.
CREATE TABLE IF NOT EXISTS trivia_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  quiz_date DATE NOT NULL,
  score INT NOT NULL DEFAULT 0,
  total INT NOT NULL DEFAULT 5,
  -- {questionId: 'a'/'b'/'c'/'d', ...} — kept so a passenger revisiting
  -- today's already-completed quiz can see exactly what they picked, not
  -- just their final score.
  answers_json MEDIUMTEXT NULL,
  completed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_date (user_id, quiz_date),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- A generic, append-only log of a passenger actually opening one of the
-- "More for you" sections (not counting the silent background
-- prefetches loadWeather()/loadNews() already do on every dashboard
-- load — this only logs when a passenger navigates INTO the Weather,
-- Daily news, or Games screen, or completes something inside Games) —
-- built at the admin's own request for visibility into how much this
-- whole non-carpool corner of the app actually gets used. `detail` is a
-- short free-text note (e.g. 'opened', 'tictactoe_challenge_sent',
-- 'tictactoe_match_completed:won', 'trivia_completed:4/5') meant to be
-- read by a human on the new admin Engagement tab, not parsed back out
-- by code — same spirit as admin_actions.details elsewhere in this file.
-- 'entertainment' added round 102 for the new Web series/Movies tile —
-- existing installs get this via migrate_v34.php's ALTER TABLE MODIFY,
-- a fresh install just gets it here directly.
-- `section` widened from an ENUM to a plain VARCHAR in round 110
-- (migrate_v37.php) — the admin's new "App Analytics" tab now logs every
-- top-level dashboard screen a passenger opens (Today's ride, Payment due,
-- Book/requests, Profile, etc.), not just the four "More for you" ones
-- above, so this needed to stop being a fixed, hand-maintained list of
-- allowed values. See dashboard.html's ENGAGEMENT_SECTIONS/
-- DASH_SCREEN_TITLES and api.php's log_engagement for the current set —
-- the column itself no longer enforces which strings are valid, api.php
-- still does.
CREATE TABLE IF NOT EXISTS engagement_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  section VARCHAR(40) NOT NULL,
  detail VARCHAR(191) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Per-visit time-in-app tracking (round 110, admin's own request: "who is
-- in app for how long time"). One row per browser tab's own visit — a
-- fresh `client_session_id` is minted into sessionStorage the moment a
-- passenger's dashboard finishes loading (see dashboard.html), so closing
-- the tab/app and reopening later always starts a new row rather than
-- resuming the old one. While the tab stays open and visible,
-- dashboard.html pings 'log_session_heartbeat' roughly every 30 seconds;
-- api.php adds the gap since the last ping to `duration_seconds` (capped
-- at 90s per ping so a laptop left asleep or a backgrounded tab can't
-- inflate the number), so this column is always a live, current answer to
-- "how long has this visit lasted so far" with no separate "session end"
-- signal needed (unreliable on mobile browsers anyway). The admin's own
-- "More for you" preview (round 107) never calls this — see
-- ADMIN_PREVIEW_MODE in dashboard.html — so it only ever reflects real
-- passenger time. SUM(duration_seconds) per user_id is the "running
-- total" half of the same request; each row on its own is the "per-visit"
-- half.
CREATE TABLE IF NOT EXISTS app_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  client_session_id VARCHAR(64) NOT NULL,
  started_at DATETIME NOT NULL,
  last_heartbeat_at DATETIME NOT NULL,
  duration_seconds INT NOT NULL DEFAULT 0,
  UNIQUE KEY uniq_user_session (user_id, client_session_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Every time this PWA actually gets installed (round 110, admin's own
-- request: "who has installed and total count"). Logged from both
-- index.html and dashboard.html's existing install-prompt code (round
-- 106): the real `appinstalled` event on Android/desktop Chrome, or —
-- since Safari on iOS never fires that event at all, an Apple platform
-- restriction, not a gap in this app — detected the first time the app is
-- actually opened already running installed
-- (`display-mode: standalone`/`navigator.standalone`) if that device
-- hasn't already been logged (a `localStorage` flag guards against
-- logging the same device twice). `user_id` is only ever set when
-- whoever installed happened to already be logged in as a passenger at
-- that moment — installing is possible straight from the public board
-- before any login, so a NULL row (shown to the admin as "not logged in
-- yet") is expected and still counts toward the total.
CREATE TABLE IF NOT EXISTS app_installs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  platform VARCHAR(20) NOT NULL DEFAULT 'unknown',
  source VARCHAR(20) NOT NULL DEFAULT 'unknown',
  installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ============ Round 113: in-app notifications feed ============
-- A durable, per-passenger record of every admin action that changes
-- something about THEM specifically — a booking going tentative/confirmed/
-- cancelled, a seat opening up off the waitlist, a payment being marked
-- received or a submitted reference being confirmed/rejected, a password
-- reset being approved/rejected. Most of these already sent a browser push
-- (see notifyUser()/sendPushToUser() in api.php), but push is invisible if
-- the passenger never enabled it or their subscription quietly expired —
-- this table means the event is never lost, just possibly not pushed in
-- real time. dashboard.html's bell icon reads this; read_at is set the
-- moment the passenger actually opens the notification list.
CREATE TABLE IF NOT EXISTS notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(120) NOT NULL,
  body VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  read_at DATETIME NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notifications_user (user_id, created_at)
) ENGINE=InnoDB;

-- ============ Round 113: login activity log ============
-- One row every time a passenger actually establishes a session — password
-- login, a fresh signup (which logs the new account straight in), or face
-- lock/WebAuthn — at the admin's own request to be able to see who's
-- logging in, how, and from where. Deliberately passenger logins only, not
-- the two admin slots' own — an admin already sees their own session
-- activity implicitly by being the one using it. user_agent is stored raw
-- (the admin's own Login activity tab does simple best-effort parsing for
-- display, e.g. "Android · Chrome" — there's no server-side dependency on
-- getting that parsing perfect since the raw string is always there too).
CREATE TABLE IF NOT EXISTS login_history (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  method VARCHAR(20) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_login_history_created (created_at)
) ENGINE=InnoDB;

INSERT INTO trivia_questions (question, option_a, option_b, option_c, option_d, correct_option) VALUES
('What is the capital of West Bengal?', 'Kolkata', 'Howrah', 'Durgapur', 'Siliguri', 'a'),
('Which river flows through Kolkata?', 'Yamuna', 'Hooghly', 'Godavari', 'Narmada', 'b'),
('What is the largest planet in our solar system?', 'Earth', 'Saturn', 'Jupiter', 'Neptune', 'c'),
('How many players are on a standard cricket team?', '9', '10', '11', '12', 'c'),
('What is the national animal of India?', 'Lion', 'Elephant', 'Bengal Tiger', 'Peacock', 'c'),
('Which gas do plants absorb from the air for photosynthesis?', 'Oxygen', 'Carbon dioxide', 'Nitrogen', 'Hydrogen', 'b'),
('What is the smallest prime number?', '0', '1', '2', '3', 'c'),
('Which festival is known as the "Festival of Lights"?', 'Holi', 'Diwali', 'Eid', 'Pongal', 'b'),
('What is the currency of Japan?', 'Won', 'Yuan', 'Yen', 'Ringgit', 'c'),
('Which is the longest river in the world?', 'Amazon', 'Nile', 'Ganges', 'Yangtze', 'b'),
('How many colors are there in a rainbow?', '5', '6', '7', '8', 'c'),
('What is the freezing point of water in Celsius?', '0', '32', '100', '-1', 'a'),
('Which Indian state is known as the "Land of Five Rivers"?', 'Punjab', 'Kerala', 'Rajasthan', 'Bihar', 'a'),
('What is the chemical symbol for gold?', 'Go', 'Gd', 'Au', 'Ag', 'c'),
('Which sport is associated with the term "checkmate"?', 'Carrom', 'Chess', 'Ludo', 'Cricket', 'b'),
('What is the tallest mountain in the world?', 'K2', 'Kangchenjunga', 'Mount Everest', 'Annapurna', 'c'),
('Which planet is known as the Red Planet?', 'Venus', 'Mars', 'Mercury', 'Saturn', 'b'),
('How many days are there in a leap year?', '364', '365', '366', '367', 'c')
ON DUPLICATE KEY UPDATE question = question;

-- ============ Group games (round 91; Poll replaced by Ludo, round 141) ============
-- Small invite-only (4-6 player) group games: Trivia Room, Word Chain, and
-- Ludo. game_rooms + game_room_players are shared across all three types;
-- the per-type detail tables hold the gameplay data specific to each.
-- Mirrors the Tic-Tac-Toe challenge flow (host invites specific
-- passengers, invited players accept/decline).
--
-- Round 141 removed the original Poll / "This or That" game (the user's
-- own words: "remove this or that") and replaced it with Ludo in the same
-- slot — see ludo_last_roll/ludo_last_roller_id below and
-- game_room_players.ludo_position for what that added. poll_prompts/
-- poll_votes are gone from a fresh install; migrate_v49.php drops them on
-- an existing one.
CREATE TABLE IF NOT EXISTS game_rooms (
  id INT AUTO_INCREMENT PRIMARY KEY,
  room_type ENUM('trivia','word_chain','ludo') NOT NULL,
  host_id INT NOT NULL,
  status ENUM('waiting','active','completed','cancelled') NOT NULL DEFAULT 'waiting',
  max_players INT NOT NULL DEFAULT 6,
  config_json MEDIUMTEXT NULL,
  turn_user_id INT NULL,
  -- Ludo only (round 141) — the most recent dice roll and who rolled it,
  -- so grouproom_state can show every player what just happened (not only
  -- the roller) without a separate dice-roll history table; a simplified
  -- single-token-per-player "race" Ludo (see ludo_position below) never
  -- needs more than the latest roll on screen.
  ludo_last_roll TINYINT NULL,
  ludo_last_roller_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at DATETIME NULL,
  completed_at DATETIME NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (host_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (turn_user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (ludo_last_roller_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS game_room_players (
  id INT AUTO_INCREMENT PRIMARY KEY,
  room_id INT NOT NULL,
  user_id INT NOT NULL,
  status ENUM('invited','joined','declined') NOT NULL DEFAULT 'invited',
  turn_order INT NULL,
  score INT NOT NULL DEFAULT 0,
  -- Ludo only (round 141) — this player's own progress along their own
  -- private lane: -1 = still waiting to enter (needs to roll a 6), 0-49 =
  -- steps taken, 50 = reached home and finished. Real Ludo shares one
  -- board with 4 fixed colour-coded corners and lets a token capture an
  -- opponent's when they land on the same square; this app's own group
  -- rooms already support 4-6 players (not capped at 4), so this instead
  -- gives every player their own private lane racing in parallel — same
  -- dice, same "roll a 6 to start / roll again on a 6 / exact roll to
  -- finish" rules real Ludo players already know, just without a shared
  -- board or captures. Disclosed to the user as "Ludo Race" up front
  -- rather than silently passing off a simplified build as the full game.
  ludo_position SMALLINT NOT NULL DEFAULT -1,
  responded_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_room_user (room_id, user_id),
  FOREIGN KEY (room_id) REFERENCES game_rooms(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS trivia_room_answers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  room_id INT NOT NULL,
  user_id INT NOT NULL,
  question_id INT NOT NULL,
  picked_option CHAR(1) NOT NULL,
  is_correct TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_room_user_question (room_id, user_id, question_id),
  FOREIGN KEY (room_id) REFERENCES game_rooms(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (question_id) REFERENCES trivia_questions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS word_chain_words (
  id INT AUTO_INCREMENT PRIMARY KEY,
  room_id INT NOT NULL,
  user_id INT NOT NULL,
  word VARCHAR(60) NOT NULL,
  position INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_room_position (room_id, position),
  FOREIGN KEY (room_id) REFERENCES game_rooms(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS weekday_defaults (
  weekday VARCHAR(3) PRIMARY KEY,
  active TINYINT(1) NOT NULL DEFAULT 1,
  kc_time VARCHAR(50) NOT NULL DEFAULT '8.30 - 6.00',
  ck_time VARCHAR(50) NOT NULL DEFAULT '8.30 - 6.00'
) ENGINE=InnoDB;

INSERT INTO weekday_defaults (weekday, active, kc_time, ck_time) VALUES
('Sun', 0, '8.30 - 6.00', '8.30 - 6.00'),
('Mon', 1, '8.30 - 6.00', '8.30 - 6.00'),
('Tue', 1, '8.30 - 6.00', '8.30 - 6.00'),
('Wed', 1, '8.30 - 6.00', '8.30 - 6.00'),
('Thu', 1, '8.30 - 6.00', '8.30 - 6.00'),
('Fri', 1, '8.30 - 6.00', '8.30 - 6.00'),
('Sat', 0, '8.30 - 6.00', '8.30 - 6.00')
ON DUPLICATE KEY UPDATE weekday = weekday;

-- Round 114 — a shared, same-for-everyone daily Sudoku puzzle, generated
-- once server-side (no external API — the grid is built and solved by
-- this app's own PHP, purely CPU work) and cached here so every passenger
-- who opens it on a given date gets the exact same puzzle, same as
-- todaysTriviaQuestionIds() already does for Daily Trivia. grid_json holds
-- the puzzle as dealt (0/'' for a blank cell); solution_json holds the
-- full solved grid, never sent to the client — only used server-side to
-- check a submitted attempt. Round 150 added Word Sudoku as a second
-- puzzle type sharing this same table: puzzle_type distinguishes the two
-- ('sudoku' stays the default so every pre-round-150 row is still valid
-- with no backfill needed), and word holds that date's Word Sudoku theme
-- word (NULL for a plain 'sudoku' row) — see generateDailyWordSudoku() in
-- api.php for how the word's own letters map onto the grid.
CREATE TABLE IF NOT EXISTS daily_puzzles (
  puzzle_date DATE NOT NULL,
  puzzle_type ENUM('sudoku','word_sudoku') NOT NULL DEFAULT 'sudoku',
  grid_json MEDIUMTEXT NOT NULL,
  solution_json MEDIUMTEXT NOT NULL,
  word VARCHAR(20) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (puzzle_date, puzzle_type)
) ENGINE=InnoDB;

-- One row per passenger per date+type once they've correctly solved that
-- one — mirrors trivia_attempts' uniq_user_date shape. Only records a
-- genuine correct solve (see 'puzzle_submit' in api.php); an in-progress
-- or wrong attempt isn't stored anywhere, so there's nothing to resume
-- mid-puzzle if the app is closed and reopened. Round 150 added
-- puzzle_type to the primary key (default 'sudoku', so every
-- pre-round-150 row still means exactly what it always meant) — solving
-- one puzzle type on a given date no longer marks the OTHER type solved
-- too; a passenger can solve both.
CREATE TABLE IF NOT EXISTS puzzle_progress (
  user_id INT NOT NULL,
  puzzle_date DATE NOT NULL,
  puzzle_type ENUM('sudoku','word_sudoku') NOT NULL DEFAULT 'sudoku',
  solved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, puzzle_date, puzzle_type),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Round 134 — a shared "Recipe of the Day," pulled from TheMealDB's free
-- API (no signup needed for reasonable use). Round 146 redesigned this
-- from one same-for-everyone pick into several recipes a day scoped to
-- each passenger's own current state (resolved from their live location,
-- same as Destination of the Day just below) — so the cache key is now
-- (date, state), not just date, and the JSON column holds an array of
-- enriched recipes, not one. Each entry is {mealdb_id, title, category,
-- area, image_url, instructions, video_url, source_url, ingredients:
-- [{name, measure}], matched_region} — matched_region is true when that
-- specific recipe came from the passenger's own state's signature-dish
-- list (see STATE_SIGNATURE_DISHES in api.php), false when it's a
-- general-Indian top-up used because TheMealDB's small library didn't
-- have that state's own dish — see mealdbShapeRecipe()/
-- fetchDailyRecipesFromMealDb()/getOrCreateDailyRecipes() in api.php.
-- state_key is a plain state display name (e.g. 'West Bengal'), the same
-- convention STATE_EPAPERS/daily_destinations already use.
CREATE TABLE IF NOT EXISTS daily_recipes (
  recipe_date DATE NOT NULL,
  state_key VARCHAR(60) NOT NULL,
  recipes_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  PRIMARY KEY (recipe_date, state_key)
) ENGINE=InnoDB;

-- Round 136 — a shared, same-for-everyone "Destination of the Day,"
-- pulled from Wikipedia's free REST API (no signup, no key). Round 140
-- redesigned this from one same-for-everyone pan-India pick into several
-- off-the-beaten-path spots scoped to each passenger's own current state
-- (resolved from their live location, same as the Daily news card) — so
-- the cache key is now (date, state), not just date, and the JSON column
-- holds an array of enriched destinations, not one. Each entry is
-- {title, tagline, extract, image_url, source_url} — see
-- wikipediaShapeDestination()/getOrCreateDailyDestinations() in api.php.
-- state_key is a plain state display name (e.g. 'West Bengal'), the same
-- convention STATE_EPAPERS above already uses — there's no separate
-- states table in this app.
CREATE TABLE IF NOT EXISTS daily_destinations (
  destination_date DATE NOT NULL,
  state_key VARCHAR(60) NOT NULL,
  destinations_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL,
  PRIMARY KEY (destination_date, state_key)
) ENGINE=InnoDB;

-- Round 147 — daily Trending Reels, pulled from the YouTube Data API v3
-- (an API key you obtain yourself, no cost — see
-- youtube_config.php.example) once a day by the refresh_reels cron
-- action and served read-only from here by my_reels_today — the same
-- refresh-then-serve-from-cache pattern movies_cache above uses, just
-- with a single always-latest row instead of one row per scope. Round
-- 147's own same-day follow-up ("no adult content... regional
-- language(as per geo location) and Hindi and English... which is
-- popular") reshaped items_json from one flat array into a JSON OBJECT
-- keyed by ISO 639-1 language code (e.g. {"bn": [...], "hi": [...],
-- "en": [...], ...} — one bucket per language refresh_reels searched,
-- see allReelsLanguageCodes()/fetchTrendingReelsByLanguage() in api.php),
-- so my_reels_today can resolve the passenger's own state (same GPS→state
-- resolution Recipes/Destinations/News already share) and lead with that
-- state's own regional language, filling out the rest from Hindi then
-- English. Each entry within a language's array is {video_id, title,
-- channel_title, thumbnail_url, view_count, view_count_label,
-- published_at, watch_url, language} — the app links out to watch_url
-- rather than embedding a player, same convention as Recipe of the Day's
-- video_url and Entertainment's trailer_key.
CREATE TABLE IF NOT EXISTS reels_cache (
  id INT AUTO_INCREMENT PRIMARY KEY,
  items_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL
) ENGINE=InnoDB;

-- Round 169 — daily Trending Songs. The user's own words: "can you add
-- free songs api to add in more for you." Unlike Trending Reels above,
-- this needs no API key/config at all — it's pulled from two free,
-- keyless Apple endpoints (the "most-played" chart feed at
-- rss.marketingtools.apple.com, enriched with a batched itunes.apple.com/
-- lookup call for each track's 30-second preview clip) fetched live on
-- first request for a given date and cached here, the same
-- fetch-once-per-date-then-serve-from-cache shape daily_recipes/
-- daily_destinations above use — one row per calendar date, no state_key,
-- since "trending" is one same-for-everyone India chart. See
-- fetchTrendingSongsFromApple()/getOrCreateDailySongs() in api.php. Each
-- entry in songs_json is {id, name, artist_name, artwork_url,
-- apple_music_url, preview_url} — the app streams preview_url in place
-- (never downloaded/cached client-side) and links out to apple_music_url,
-- the same "stream, link back to the source" convention Recipe of the
-- Day's video link and Trending Reels' watch link already use.
CREATE TABLE IF NOT EXISTS daily_songs (
  song_date DATE NOT NULL PRIMARY KEY,
  songs_json MEDIUMTEXT NOT NULL,
  fetched_at DATETIME NOT NULL
) ENGINE=InnoDB;

-- Round 172 — "play, pause, next, previous option and play list creation
-- option will be there." Play/pause/next/previous need no storage at all
-- (see songsQueue/songsQueueIndex in dashboard.html) — this is only for
-- playlist creation, one passenger-owned playlist per row plus its songs.
-- Each song_playlist_items row stores a full SNAPSHOT of the song (name,
-- artist, artwork, Apple Music link, preview URL) rather than pointing
-- back into daily_songs, since that table's contents rotate daily — a
-- song saved into a playlist has to keep working long after it's fallen
-- out of "today's" default list. Scoped by user_id exactly like every
-- other piece of per-passenger More-for-you data (see
-- currentMoreForYouUserId() in auth.php), so this also works for the
-- admin's own preview identity, same as playing any song already does.
CREATE TABLE IF NOT EXISTS song_playlists (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS song_playlist_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  playlist_id INT NOT NULL,
  song_id VARCHAR(32) NOT NULL,
  name VARCHAR(255) NOT NULL,
  artist_name VARCHAR(255) NOT NULL,
  artwork_url VARCHAR(500) NULL,
  apple_music_url VARCHAR(500) NULL,
  preview_url VARCHAR(500) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (playlist_id) REFERENCES song_playlists(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Round 173 — "add YouTube free API for full length songs." Apple's own
-- Search API (used for everything else on this screen) only ever returns
-- a 30-second preview, so a passenger who wants the WHOLE song now has a
-- second, separate "Play full song" option that resolves to a YouTube
-- video id and plays it through YouTube's own embedded player (see
-- 'song_youtube_link' in api.php and youtube_config.php.example for the
-- free API key setup). This table is a permanent, one-time-per-song
-- cache: a given song (identified by Apple's own stable track id, the
-- same `id` every song object already carries everywhere on this screen)
-- is only ever searched for on YouTube ONCE, the first time any passenger
-- taps "Play full song" on it — after that, every future tap for that
-- same song, by anyone, is a free cache read with zero YouTube API quota
-- spent. `not_found` is cached too (not just a successful match) so a
-- song YouTube genuinely has no good match for doesn't get re-searched
-- (and re-billed against the free daily quota) every time it's tapped.
CREATE TABLE IF NOT EXISTS song_youtube_links (
  apple_track_id VARCHAR(32) NOT NULL PRIMARY KEY,
  video_id VARCHAR(20) NULL,
  not_found TINYINT(1) NOT NULL DEFAULT 0,
  resolved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Round 158 — admin-managed "Feature Banners" strip: a narrow, auto-
-- rotating row of images on the passenger dashboard advertising the app's
-- own features, fully controlled from admin.html (More > Feature
-- Banners). One row per image; image_path is a relative path under
-- uploads/banners/ (the actual file, uploaded as base64 JSON through
-- banner_upload same as every other api.php action — see api.php's own
-- comment on that action for why there's no multipart/form-data path in
-- this app). title is an optional caption/alt text, link_url an optional
-- tap-through destination (opened in a new tab; banners with no link_url
-- are just informational). sort_order controls display order (lowest
-- first); enabled lets the admin hide one without deleting it. Only
-- enabled=1 rows, ordered by sort_order, are ever sent to passengers (see
-- my_feature_banners in api.php).
CREATE TABLE IF NOT EXISTS feature_banners (
  id INT AUTO_INCREMENT PRIMARY KEY,
  image_path VARCHAR(255) NOT NULL,
  title VARCHAR(255) NULL,
  link_url VARCHAR(500) NULL,
  sort_order INT NOT NULL DEFAULT 0,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
