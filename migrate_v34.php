<?php
// migrate_v34.php — adds the schema for the passenger dashboard's new
// "Entertainment" tile under "More for you" (round 102):
//
//   movies_cache        — one row per scope ('movies', 'webseries'), each
//                          holding that scope's currently cached picks
//                          (title, poster, brief, language, OTT/cinema)
//                          as JSON plus when they were last fetched.
//   engagement_log.section — widened to also accept 'entertainment', so
//                          the admin's existing Engagement tab can count
//                          these opens the same way it already counts
//                          Weather/Daily news/Games.
//
// Titles are fetched from The Movie Database (TMDB)'s free API by a new
// secret-gated action — see cron_config.php for the "refresh_movies"
// entry and movies_config.php.example for the one-time free API key
// setup this needs — once a day, never live on a passenger's own
// dashboard load.
//
// Safe to run more than once. If this is a brand-new install, skip this
// and just import schema.sql directly.
//
// Open this file in your browser once (e.g.
// http://localhost/xampp/carpool/migrate_v34.php?confirm=1), read the
// output, then you're done.

require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';

// Admin-only — see admin_config.php's own comment for why every migration
// script requires a logged-in admin session now. Log into admin.html in
// this browser first, then reload this page.
if (!isAdmin()) {
    header('Content-Type: text/plain');
    http_response_code(401);
    echo "Admin login required — log into admin.html in this browser, then reload this page.\n";
    exit;
}

if (($_GET['confirm'] ?? '') !== '1') {
    header('Content-Type: text/plain');
    echo "This adds:\n\n";
    echo "  movies_cache table — one row per scope (movies/webseries),\n";
    echo "                       holding that scope's cached picks as JSON\n";
    echo "                       plus when they were last fetched. Starts\n";
    echo "                       completely empty — every passenger's new\n";
    echo "                       \"Entertainment\" tile just shows \"No picks\n";
    echo "                       yet\" until this week's titles are actually\n";
    echo "                       fetched for the first time.\n\n";
    echo "  engagement_log.section — widened to also accept 'entertainment'\n";
    echo "                       (existing rows, and the weather/news/games\n";
    echo "                       values, are completely untouched).\n\n";
    echo "This migration only creates the table and widens that one column —\n";
    echo "it does NOT fetch any movies/web series by itself, and it does NOT\n";
    echo "need a TMDB API key to run. After running this:\n\n";
    echo "  1. Copy movies_config.php.example to movies_config.php and set\n";
    echo "     your own free TMDB API key (sign up at themoviedb.org — no\n";
    echo "     cost, usually approved instantly). See that file for the\n";
    echo "     exact steps.\n";
    echo "  2. Point a free external scheduler at:\n\n";
    echo "       .../api.php?action=refresh_movies&secret=YOUR-CRON-SECRET\n\n";
    echo "     once a day (see cron_config.php — the same secret and\n";
    echo "     scheduler setup the existing reminder/news actions already\n";
    echo "     use), or open that URL yourself once right now to populate\n";
    echo "     this week's picks immediately.\n\n";
    echo "To run this migration, open this URL with ?confirm=1 added, e.g.:\n";
    echo "  migrate_v34.php?confirm=1\n";
    exit;
}

header('Content-Type: text/plain');
$log = [];

function tableExists($pdo, $table) {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
    );
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

try {
    if (!tableExists($pdo, 'movies_cache')) {
        $pdo->exec(
            "CREATE TABLE movies_cache (
                id INT AUTO_INCREMENT PRIMARY KEY,
                scope ENUM('movies','webseries') NOT NULL,
                items_json MEDIUMTEXT NOT NULL,
                fetched_at DATETIME NOT NULL,
                UNIQUE KEY scope_unique (scope)
            ) ENGINE=InnoDB"
        );
        $log[] = "Created table: movies_cache";
    } else {
        $log[] = "Table movies_cache already exists — skipped.";
    }

    // Widening an ENUM is safe to re-run — MODIFY COLUMN just redefines
    // the allowed set, existing row values are untouched either way.
    $pdo->exec(
        "ALTER TABLE engagement_log MODIFY section ENUM('weather','news','games','entertainment') NOT NULL"
    );
    $log[] = "Widened engagement_log.section to also accept 'entertainment'.";

    echo "Migration complete.\n\n" . implode("\n", $log) . "\n\n";
    echo "Next steps:\n";
    echo "  - Copy movies_config.php.example to movies_config.php and set\n";
    echo "    your own free TMDB API key (see that file for exact steps).\n";
    echo "  - Set \$CRON_SECRET in cron_config.php if you haven't already\n";
    echo "    (needed for the existing reminder/news actions too, if you\n";
    echo "    use those).\n";
    echo "  - Point a free external scheduler at\n";
    echo "    .../api.php?action=refresh_movies&secret=YOUR-CRON-SECRET once\n";
    echo "    a day, or open that URL yourself once now to fetch this\n";
    echo "    week's picks immediately.\n";
} catch (PDOException $e) {
    http_response_code(500);
    echo "Migration failed: " . $e->getMessage() . "\n\nNothing after this point ran — safe to fix the issue and reload this page.\n";
}
