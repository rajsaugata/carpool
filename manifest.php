<?php
// manifest.php — the PWA install manifest, generated instead of a static
// manifest.json so the "name"/"short_name" the browser shows on someone's
// home screen after "Add to Home Screen" reflects whatever the admin has
// set in Profile > App name, instead of being permanently stuck as
// "SMARTY". Everything else here (icons, colors, start_url) is exactly
// what the old static manifest.json had.
//
// Note: this only affects NEW installs. A browser that already installed
// the app with the old name keeps showing that name on the home screen
// until it's removed and re-added — there's no API for a PWA to rename an
// icon that's already on someone's device.
//
// index.html/dashboard.html link here via <link rel="manifest"
// href="./manifest.php">, and sw.js precaches this same URL as part of the
// app shell — both were updated to point at manifest.php instead of the
// old manifest.json when this file was added. The old manifest.json file
// itself (if still present) is no longer referenced anywhere and can be
// deleted; it's harmless to leave in place too.

require __DIR__ . '/db.php';

$appName = 'SMARTY';
try {
    $row = $pdo->query('SELECT app_name FROM admin_profile WHERE id = 1')->fetchColumn();
    if ($row !== false && trim((string)$row) !== '') $appName = $row;
} catch (PDOException $e) {
    // Pre-migration database (app_name column doesn't exist yet) — fall
    // back to the default name rather than breaking the install manifest.
}

// Android's home-screen label gets cramped past ~12-15 characters; a
// longer chosen name still shows in full wherever there's room (the
// browser's install prompt, iOS's under-icon label), just not squeezed
// under a home-screen icon.
$shortName = mb_strlen($appName) > 20 ? mb_substr($appName, 0, 19) . '…' : $appName;

header('Content-Type: application/manifest+json');
// Manifest changes are rare (an admin renaming the app is a one-off
// event, not routine traffic) — a short cache still lets a rename show up
// for new installs within the hour without this being refetched on every
// single page load.
header('Cache-Control: public, max-age=3600');

echo json_encode([
    'name' => $appName,
    'short_name' => $shortName,
    'description' => 'Your daily companion — carpool booking for the Kalyani-Candor route, plus games, music, news & more.',
    'id' => '/',
    'start_url' => './index.html',
    'scope' => './',
    'display' => 'standalone',
    'display_override' => ['standalone', 'minimal-ui'],
    'orientation' => 'portrait',
    'background_color' => '#10151F',
    'theme_color' => '#10151F',
    'lang' => 'en',
    'icons' => [
        ['src' => 'icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => 'icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_UNESCAPED_SLASHES);
