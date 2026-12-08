# Setting up shared sync for KC Carpool

This turns the board from "one device's private copy" into a shared schedule
that everyone hits over the network, backed by MySQL. Do this once.

## 1. Import the database

Open phpMyAdmin (usually `http://localhost/phpmyadmin`) → **Import** tab →
choose `schema.sql` → Go. Or from a terminal:

```
mysql -u root < schema.sql
```

This creates a `kc_carpool` database with three tables (`days`, `passengers`,
`weekday_defaults`) and seeds sensible weekday defaults (Mon–Fri on,
Sat/Sun off, all at "8.30 - 6.00" — edit later from the app's Weekly
Timings sheet).

## 2. Check `db.php`

It's pre-filled for a stock XAMPP install: host `127.0.0.1`, database
`kc_carpool`, user `root`, no password. If your MySQL has a root password
or different credentials, edit those four lines at the top of `db.php`.

## 3. Start Apache + MySQL

From the XAMPP control panel, make sure both **Apache** and **MySQL** are
running (not just MySQL — `api.php` needs Apache/PHP to serve it).

## 4. Open it from your own machine

`http://localhost/xampp/carpool/index.html` (adjust the path if your XAMPP
htdocs layout differs) should now load a schedule pulled from MySQL instead
of the browser's local storage. Try adding a day and a passenger, then
reload the page — if they're still there, it's reading from the database
correctly.

## 5. Open it from other people's phones/laptops — the part that makes it "shared"

`localhost` only ever means "this machine," so a phone on the same Wi-Fi
needs your PC's actual network address instead. On the machine running
XAMPP:

- Find your local IP: open Command Prompt and run `ipconfig`, look for
  something like `IPv4 Address: 192.168.1.42`.
- On any other device on the **same Wi-Fi/network**, open
  `http://192.168.1.42/xampp/carpool/index.html` (swap in your real IP).
- If it doesn't load, Windows Firewall is probably blocking inbound
  connections to Apache — allow "Apache HTTP Server" (or `httpd.exe`) through
  the firewall for private networks, then try again.

This only works while your PC is on and XAMPP is running, and only for
devices on the same local network — it isn't reachable from the outside
internet. If you want it reachable from anywhere (e.g. someone checking it
from mobile data), that needs actual hosting, which is a separate step I can
help with if it becomes useful.

## What changed from the old version

- `index.html` now reads and writes through `api.php` instead of
  `localStorage`, so every device sees the same board. It still keeps a
  local cache so the page still shows *something* (the last-synced state) if
  the server is briefly unreachable, and it polls every 20 seconds so
  changes from other people's devices show up without a manual refresh.
- `carpool.html` and `index.html` were previously byte-identical duplicates.
  `carpool.html` is now just a redirect to `index.html`, which is the one
  file to edit going forward.
- `sw.js`'s cache version was bumped (`v1` → `v2`) so people who'd already
  installed the PWA actually pick up this update, and it no longer caches
  `api.php` responses — those should always come from the network so nobody
  gets stuck looking at a stale cached schedule.
- Passenger and day identity is now a real database ID rather than an array
  position, which is what makes concurrent edits from different devices
  behave correctly instead of quietly overwriting each other.

## New files

- `db.php` — database connection settings.
- `api.php` — the backend: one file, all the read/write actions the board
  needs (`?action=schedule`, `add_day`, `add_passenger`, `generate_week`,
  etc.), talking JSON in and out.
- `schema.sql` — run once to create the database.

---

# Admin window, requests, and payment rates (second update)

The board is no longer directly editable by whoever opens the app. Instead:

- **`index.html`** (the link everyone else uses) is now view-only, plus a
  "+ Request a seat" button — pick your name from the list, pick a date and
  a leg (K→C or C→K), and submit. That just files a request; it doesn't put
  anyone on the board yet.
- **`admin.html`** (a new page, linked from the top-right "Admin" button on
  the public page) is where you review requests, assign them into the
  actual day/leg, add or remove passengers directly, set up each regular
  passenger's rate, and see day-by-day collection totals. It's behind a
  password.

## If you already had the app running (v1 or the first sync update)

Your existing days/passengers are safe — nothing here deletes them — but
the database needs three new pieces (a `users` table, a `requests` table,
and rate columns on `passengers`) that a re-import of `schema.sql` won't
add to an existing database. Instead:

1. Open `http://localhost/xampp/carpool/migrate_v2.php?confirm=1` in your
   browser once. It only adds things and is safe to run more than once.
2. Set your own password in `admin_config.php` (see below) — it currently
   defaults to `changeme`.
3. Open `admin.html`, log in, and add your regular passengers under
   **Users & rates** with their usual fare, since the old passenger chips
   didn't carry that information.

If this is a brand-new install instead, just import the current
`schema.sql` directly — it already includes everything, no migration
needed.

## Setting your admin password

Open `admin_config.php` and change:

```php
$ADMIN_PASSWORD = 'changeme';
```

to something only you know, save, and reload `admin.html`. This is a
single shared password (not per-person accounts) stored in plain text in
that file, the same way `db.php` stores your database credentials — fine
for an app that's only reachable on your home network, not something
exposed to the internet.

## How the pieces fit together

- **Users & rates** (in admin.html) is your saved roster — add each
  regular passenger once with their usual fare. That's also the list
  people pick from when they file a request on the public page. Deleting
  a person only works if they have no history; otherwise use the
  "Active/Inactive" toggle instead — deactivating hides them from the
  public request list without losing past trips or rates.
- **Requests** shows everything pending. Assigning one creates the actual
  passenger entry on that day/leg (auto-creating the day itself, using
  your weekly default time, if it isn't on the board yet) at that
  person's usual rate — which you can override right there before
  confirming, for a one-off discount or surcharge. Declining just removes
  it from the pending list.
- **Board** works like the app used to for you specifically: add a day,
  add a passenger directly (either picking someone from the roster or
  typing a one-off guest name), edit or remove anyone, manage weekly
  timings. Guests (not in your roster) can have a rate too — it just
  won't be tied to a saved person for next time.
- **Collection** totals every assigned passenger's rate per day, plus a
  running grand total. It only counts people who've actually been
  assigned a seat, not pending requests.

The public page never sees rates or the requests list — only the board
itself (names and seat counts) and the "who are you" list for filing a
request.

---

# Publish/finalize workflow and the corporate redesign (third update)

Two changes: the public page now hides a day entirely until you deliberately
publish it, and even after publishing, it hides *who's* on it until you
finalize the roster — showing anonymous seat icons instead of names. The
whole app also got a visual overhaul (light, professional look, no more
dark theme).

## If you already had the app running

The database needs two new columns on the `days` table (`published` and
`roster_finalized`) that a re-import of `schema.sql` won't add to an
existing database. Instead:

1. Open `http://localhost/xampp/carpool/migrate_v3.php?confirm=1` in your
   browser once. It only adds things, and it automatically marks every day
   that already existed as published + finalized, so nothing already on
   your board suddenly disappears. Safe to run more than once.
2. That's it — any day you add from now on starts as a draft.

If this is a brand-new install instead, just import the current
`schema.sql` directly — it already includes the publish/finalize columns,
no migration needed.

## How it works

Each day on the **Board** tab in admin.html now has two toggle pills:

- **Draft / Published** — a draft day is completely invisible on the public
  page, not even its date or time shows up. Publish it once you've opened
  it up for requests. People can only file a request against a date that's
  already published.
- **Finalized** — even after publishing, the public page shows the date,
  time, and a "Reviewing requests..." note but no seat counts, until you
  finalize. Once finalized, the public page shows a row of generic person
  icons per leg — one per confirmed seat, colored blue (K→C), teal (C→K),
  or violet for anyone past the 4th seat — but never names. You can keep
  assigning/removing passengers and re-finalize as often as you like; there's
  no seat limit and no lock-in.
- **Publish all drafts** / **Finalize all published** (toolbar buttons at
  the top of the Board tab) do the same thing in bulk, for when you've set
  up a whole week at once.

Passengers themselves still can't cancel their own request or remove
themselves from a finalized day — only you can modify or delete a
passenger, from the Board tab, at any time, published/finalized or not.

## Visual redesign

Both `index.html` and `admin.html` were restyled to a light, corporate
look — white cards on a soft gray background, a blue/teal color system, and
the Inter font throughout. No functional changes came with this beyond
what's described above; it's the same data and the same actions, just
restyled.

## "Booking not started" state (fourth update)

If you haven't published any days yet — for instance, between weeks, before
you've opened up the next batch — the public page now says so explicitly:
"Booking has not started for next week", with the "Request a seat" button
greyed out and disabled rather than sitting there looking clickable. As soon
as you publish at least one day, the button re-enables automatically.

---

# Default boarding point and drop point (fifth update)

Each person in your roster (**admin.html → Users & rates**) can now have a
default **boarding point** and **drop point** saved against their name —
e.g. "Kalyani Ghoshpara" and "Candor Business Park Gate 2". Both are
optional and free text.

## If you already had the app running

The database needs two new columns on the `users` table that a re-import of
`schema.sql` won't add to an existing database. Instead:

1. Open `http://localhost/xampp/carpool/migrate_v4.php?confirm=1` in your
   browser once. It only adds the two new columns — nobody's name, rate, or
   trip history is touched, and every existing person just starts with both
   fields empty until you fill them in. Safe to run more than once.
2. Go to **Users & rates** and fill in boarding/drop points for whoever you
   want — it's entirely optional per person.

If this is a brand-new install instead, just import the current
`schema.sql` directly — it already includes these columns, no migration
needed.

## Where you'll see it

- **Users & rates** — each person's card now has Boarding point and Drop
  point fields under their name/rate row, saved automatically as you type
  (same debounced-save behavior as the name and rate fields already had).
- **Requests tab** — when someone files a request, their boarding point
  shows right under their name on the request card, so you have that
  context before assigning them.
- **Board tab** — hover over any passenger's chip to see a tooltip with
  their boarding and drop point, if set.

This information is never sent to the public page — same as rates, it's
admin-only, consistent with how the rest of the app keeps payment and
logistics details out of what regular users see.

---

# WhatsApp numbers and "Start trip" messages (sixth update)

You asked for WhatsApp login and automatic live-location sharing to
finalized passengers. Here's what's actually possible and what got built,
because two parts of that aren't things any app can do:

- **WhatsApp has no API for automatic login or automatic sending.** Doing
  either for real requires signing up for Meta's WhatsApp Business API (or
  a paid provider like Twilio/Gupshup) — Meta business verification, a
  dedicated phone number, approved message templates, and a small
  per-message cost. It's real setup, not a toggle.
- **"Live location" (the continuously-updating share) can only be started
  by a person tapping Share in their own WhatsApp app.** There is no API,
  paid or free, that can start it on someone's behalf — Meta doesn't
  expose that capability at all, only a one-time static location pin.

Given that, this update does the two things that are actually
buildable without a paid account:

## If you already had the app running

Run `http://localhost/xampp/carpool/migrate_v5.php?confirm=1` once — it
adds a `whatsapp_number` column to `users`, doesn't touch anything else,
and every existing person just starts with it empty. Safe to run more than
once. Brand-new installs already have it via `schema.sql`.

## What's there now

- **Users & rates** — each person now has a WhatsApp number field (with
  country code, digits only — e.g. `91XXXXXXXXXX` for an Indian number).
  Optional, saved automatically as you type.
- **Board tab → "🚀 Start trip"** — once a day is finalized and a leg has
  passengers, a Start trip button appears under that leg. Tapping it opens
  a dialog with an editable message (use `{name}` and it's filled in per
  person) and a "Send via WhatsApp" link for each passenger who has a
  number on file — tapping one opens WhatsApp with that message ready to
  go, addressed to that person. You still tap Send yourself, one at a
  time; there's no bulk send without the paid API mentioned above. A
  passenger with no number on file shows "No WhatsApp number on file"
  instead of a send link.
- The dialog also reminds you to share your live location the normal way,
  from your own WhatsApp, once you're actually driving — that part has to
  stay manual no matter what.

## What this deliberately doesn't do

- No WhatsApp-based login — the existing pick-your-name request flow is
  unchanged. The number is stored purely as contact info for the Start
  trip messages.
- No automatic or bulk sending — every message still needs a tap from you.
- No live-location automation — WhatsApp doesn't allow that for anyone,
  API or not.

If you later do want real automatic sending (bulk trip-start messages, or
a proper WhatsApp OTP login), that's possible but needs the paid WhatsApp
Business API account described above — let me know and I can walk you
through what's involved.

WhatsApp numbers are never sent to the public page, same as rates and
boarding/drop points.

---

# Passenger accounts, a personal dashboard, and push notifications (seventh update)

You asked how a passenger actually creates an account to send requests or
get notifications on their own page, instead of just picking their name
from a list. This adds real accounts:

- **`dashboard.html`** — a new page, linked from "My dashboard" in the
  public page's header. Anyone can create their own account there (name +
  WhatsApp number + a password they choose), or log in if they already
  have one. If the admin already added them to the roster with that same
  WhatsApp number, signing up just sets a password on that existing entry
  — their rate, boarding/drop point, and history all stay put, nothing
  duplicates.
- Once logged in, their dashboard shows: a "Request a seat" form (tied
  automatically to them — no more picking a name from a dropdown), **My
  requests** with a live status per request (Pending review / Confirmed /
  Declined), and their own editable boarding/drop point.
- **The old pick-your-name request flow on `index.html` still works
  exactly as before** — this is additive, not a replacement. Nobody is
  forced to make an account.

## If you already had the app running

Run `http://localhost/xampp/carpool/migrate_v6.php?confirm=1` once. It
adds a password column and a uniqueness rule on WhatsApp numbers (since a
number is now effectively a username) plus a new table for push
subscriptions. If two people on your existing roster happen to share the
same WhatsApp number (or both have one blank — blanks are fine), it will
tell you exactly which ones and stop cleanly without changing anything,
so you can fix that in Users & rates first, then re-run it. Brand-new
installs already have all of this via `schema.sql`.

## Push notifications — what's free and what needs one extra step

You asked for notifications to reach a passenger's dashboard automatically.
Browser push notifications do exactly that — no WhatsApp, no paid API —
but unlike everything else in this app, they need one piece of well-tested
outside code to work correctly: sending an encrypted push message is a
real cryptographic protocol (the browser and the app's server have to
agree on it precisely), and getting that wrong silently means
notifications just never arrive with no clear error. Rather than writing
that by hand and risking exactly that, this app uses the standard,
widely-used `web-push` library for the sending part — everything else
(accounts, the dashboard, requests) stays plain PHP with zero
dependencies, same as before.

**Setup (optional — the rest of the app works fine without it):**

1. Install [Composer](https://getcomposer.org/download/) if you don't
   already have it (free, one-time, a few minutes).
2. Open a command prompt in the carpool folder and run:
   ```
   composer require minishlink/web-push
   ```
3. Open `http://localhost/xampp/carpool/vapid_setup.php?confirm=1` once —
   this generates the keypair push needs and writes it to
   `vapid_config.php`.
4. Open `vapid_config.php` in a text editor and change `$VAPID_SUBJECT` to
   your own email address.

That's it — from then on, anyone who logs into `dashboard.html` sees an
"Enable" banner for notifications, and gets pushed a message when: their
request is confirmed or declined, or the admin taps the new "🔔
Push-notify everyone now" button in the Board tab's Start Trip dialog
(alongside the existing WhatsApp links — push goes to everyone who's
enabled it in one tap, since unlike WhatsApp, push genuinely can be sent
in bulk without a paid account).

**Important honesty note:** I built and tested the account/login/dashboard
parts of this update against a real database and a real browser, and they
all work as described. I could **not** end-to-end test the actual push
*sending* — my sandbox has no route to the package registry Composer
needs, or to the real push services (Google's, etc.) a live notification
would travel through. The subscribe/store side (a passenger's browser
registering for notifications) is tested and works; the send side is
written correctly against the library's documented API but hasn't been
verified against a real delivered notification. If it doesn't work after
you complete the setup above, tell me what you're seeing and I'll help
debug it against your real setup.

> **Update (round 115) — the Composer step above is no longer needed.**
> Checking the live site directly confirmed push had never actually been
> turned on there (`vapid_public_key` returned `enabled: false`) — the
> Composer step was never completed, likely because it needed a command
> line on whatever machine hosts the live site. Rather than ask for that
> again, `push_helper.php` and `vapid_setup.php` were rewritten to
> generate keys and send push messages using nothing but PHP's built-in
> `openssl` extension — no Composer, no `vendor/` folder to deploy. The
> encryption logic was verified by reproducing RFC 8291's own published
> test vector byte-for-byte (the same reference example real browsers and
> push services are tested against), and the signing logic was verified
> by a sign/verify round trip. **Setup is now just step 3 above**: open
> `vapid_setup.php?confirm=1` once while logged into `admin.html`, then
> edit `$VAPID_SUBJECT` in the new `vapid_config.php`. `composer.json` and
> the `minishlink/web-push` dependency are no longer used by this app.

## New files this round

- `migrate_v6.php` — the upgrade script described above.
- `dashboard.html` — the passenger-facing login/signup/personal page.
- `push_helper.php` — sends push notifications when configured; does
  nothing (safely) when it isn't.
- `vapid_setup.php` — one-time key generator for push, run after the
  Composer step.
- `composer.json` — declares the one optional dependency (`web-push`).
  Nothing else in the app uses Composer.

## What this deliberately doesn't do

- Passwords are hashed properly (`password_hash`/`password_verify`,
  bcrypt) — unlike the admin's single shared password, this is a
  per-person credential, so it gets real hashing rather than the
  plain-text-config-file approach used elsewhere in this app.
- No password reset flow yet — if someone forgets their password, the
  admin's only recourse today is to clear their `password_hash` in the
  database directly (there's no UI for it yet) so they can sign up fresh
  on that same WhatsApp number. Ask if you want a proper "forgot password"
  flow added.
- A passenger can't change their own WhatsApp number after signing up
  through the dashboard yet (it's their login identity, so changing it
  needs a bit more care than a normal field) — the admin can still edit it
  from Users & rates.
