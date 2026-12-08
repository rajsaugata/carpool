// Round 152 — bumped from v146. index.html is precached as part of
// APP_SHELL below with a cache-first, no-revalidation strategy (see the
// fetch handler), so a returning visitor's browser would otherwise go on
// serving the pre-round-152 index.html forever regardless of what's
// actually on the server — this is what actually makes a change to
// index.html (or the other APP_SHELL entries) reach anyone who has
// already installed the service worker: bumping this string is what
// triggers 'install'/'activate' to fetch the new app shell and delete the
// old cache. Any round that changes index.html (or an icon) needs to bump
// this again, the same way this round should have and didn't the first
// time — dashboard.html/admin.html aren't in APP_SHELL, so they're on the
// more forgiving stale-while-revalidate path below instead (one stale
// load, then fresh from the next one), which is why this bug only ever
// showed up on the public board and not the admin/passenger dashboards.
// Bumped again for the static info-banner added to index.html right after
// v147 shipped — same reasoning as the comment above applies to every
// subsequent index.html change, not just the one that prompted writing it.
//
// Round 157 — bumped from v148 for exactly the reason spelled out above,
// forgotten again the same way: the public board's seat-count fix ("Full"
// instead of an "extra booked" count) only ever touched index.html, so
// nothing about that change would have reached anyone with the service
// worker already installed without this bump. Reported back as "update is
// not working" — that report is this bug, not a new one; there's nothing
// else to fix once this ships. Please, next round: bumping this is not
// optional for an index.html-only change, however small the diff looks.
//
// Round 160 — bumped from v149: index.html gained the Feature Banners
// strip (same one already on the passenger dashboard), so per every
// comment above, this bump is required in the same round as that change,
// not a follow-up fix.
//
// Round 161 — bumped from v150: index.html's logged-out "Request a seat"
// note (the "You'll need an account... Log in or sign up" line) was
// removed, another index.html-only change that needs this bump for the
// same reason as every entry above.
//
// Round 162 — bumped from v151: index.html's static "Booking status..."
// info banner was reworded to be shorter and catchier. Same reasoning as
// every entry above — an index.html-only text change still needs this.
//
// Round 163 — bumped from v152: index.html's Feature Banners strip moved
// from above the "Request a seat" bar to below it. Same reasoning as
// every entry above — an index.html-only layout change still needs this.
//
// Round 178 — bumped from v153: index.html gained the entire registration-
// banner splash overlay (markup, CSS, and the maybeShowRegBanner()/
// dismissRegBanner() JS). This is exactly the mistake every comment above
// already warns about, made again anyway — the bump was missed when that
// feature shipped, which is exactly why it reportedly "wasn't showing up"
// for a returning visitor: their browser kept serving the pre-round-178
// index.html from cache, banner markup and all, no matter how many times
// the app was reopened. There is nothing else to fix beyond this bump —
// the overlay code itself was already correct.
//
// Round 180 — bumped from v154: index.html's registration banner dropped
// its "seen it once, don't show again" localStorage gating (removed
// REG_BANNER_SEEN_KEY/getRegBannerSeenVersion()/REG_BANNER_VERSION
// entirely) so it now shows on every visit to any not-logged-in visitor,
// per the user's own instruction. An index.html-only JS change, same
// bump-it-anyway rule as every entry above.
//
// Round 184 — bumped from v155: the rebrand to "SMARTY" replaced all four
// files under ./icons/ (icon-192.png, icon-512.png, icon-maskable-512.png)
// with new artwork — same filenames, different bytes. Those exact paths
// are precached below (APP_SHELL), so without this bump a browser that
// already installed the app would keep serving the old two-arrow icon
// forever: a byte-for-byte content change behind an unchanged URL is
// invisible to the cache unless the version key itself changes, same as
// every index.html-only entry above.
//
// Round 185 — bumped from v156: reported as "splash screen still shows
// KC" right after the SMARTY rebrand shipped — the branding in index.html
// and dashboard.html was already correct on the server by then, so this
// was the update-propagation half of the same recurring problem, not a
// leftover "KC" anywhere in the markup. index.html's own service-worker
// registration block also changed this round (it now calls reg.update()
// and reloads once a new worker takes over — see its own comment), so
// this bump is required for that reason alone regardless.
//
// Round 187 — bumped from v157: index.html's "Request a seat" button now
// refuses an Entertainment-only account before opening the form (see its
// own comment) — closing off the one path that account type had left to
// reach a real ride request, alongside api.php's my_request_create/
// recurring_set now refusing the same thing server-side regardless of how
// it's reached. An index.html-only JS change, same bump-it-anyway rule as
// every entry above.
const CACHE_VERSION = 'kc-carpool-v158';
const APP_SHELL = [
  './',
  './index.html',
  './icons/icon-192.png',
  './icons/icon-512.png',
  './icons/icon-maskable-512.png'
];

self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_VERSION).then(cache => cache.addAll(APP_SHELL))
  );
  self.skipWaiting();
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys().then(keys =>
      Promise.all(keys.filter(k => k !== CACHE_VERSION).map(k => caches.delete(k)))
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', event => {
  const req = event.request;
  if (req.method !== 'GET') return;

  // Live data always goes to the network — the page itself handles the
  // offline fallback (via localStorage) so the service worker shouldn't
  // serve a stale cached schedule. manifest.php is the same story: it's
  // now a database-backed, admin-editable resource (the app name), not
  // static app-shell content, so it's deliberately not precached or
  // cache-first either — always fetched fresh, same as api.php.
  if (req.url.includes('api.php') || req.url.includes('manifest.php')) return;

  const isAppShell = APP_SHELL.some(path => req.url.endsWith(path.replace('./', '/')));

  if (isAppShell) {
    event.respondWith(
      caches.match(req).then(cached => cached || fetch(req))
    );
    return;
  }

  event.respondWith(
    caches.open(CACHE_VERSION).then(cache =>
      cache.match(req).then(cached => {
        const network = fetch(req)
          .then(res => {
            if (res && res.status === 200) cache.put(req, res.clone());
            return res;
          })
          .catch(() => cached);
        return cached || network;
      })
    )
  );
});

// ---------- push notifications ----------
// The server sends a small JSON payload ({title, body}) — see
// push_helper.php. This just has to turn that into a system notification;
// all the account/subscription logic lives in dashboard.html and api.php.
self.addEventListener('push', event => {
  // The real title always comes from the server (api.php builds one that
  // uses the current app name for every push it sends) — this default only
  // fires if a payload somehow arrives empty or unparseable, so it's kept
  // generic on purpose rather than hardcoding a name that could go stale
  // the moment the admin renames the app.
  let data = { title: 'Carpool update', body: 'You have an update.' };
  try { if (event.data) data = Object.assign(data, event.data.json()); } catch (e) {}
  event.waitUntil(
    self.registration.showNotification(data.title, {
      body: data.body,
      icon: './icons/icon-192.png',
      badge: './icons/icon-192.png',
    })
  );
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil(
    self.clients.matchAll({ type: 'window' }).then(clients => {
      for (const client of clients) {
        if (client.url.includes('dashboard.html') && 'focus' in client) return client.focus();
      }
      if (self.clients.openWindow) return self.clients.openWindow('./dashboard.html');
    })
  );
});
