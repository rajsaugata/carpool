<?php
// migrate_v24.php — adds the schema for the second "face lock" login
// option: an actual camera-based face match (face-api.js), separate from
// migrate_v23.php's device-biometric (Face ID/Windows Hello) option:
//
//   face_credentials   new table
//
// Safe to run more than once. If this is a brand-new install, skip this
// and just import schema.sql directly.
//
// Open this file in your browser once (e.g.
// http://localhost/xampp/carpool/migrate_v24.php?confirm=1), read the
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
    echo "  face_credentials   new table — one row per enrolled camera face\n";
    echo "                     match, storing a 128-number \"descriptor\" (a\n";
    echo "                     mathematical fingerprint of face geometry) —\n";
    echo "                     never a photo or video, which never leaves the\n";
    echo "                     browser either way.\n\n";
    echo "Existing data is untouched — this just adds one new, empty table.\n";
    echo "Nothing changes for anyone until someone actually enrolls camera face\n";
    echo "match from the Face lock section on their dashboard/admin Profile.\n\n";
    echo "Worth knowing before you announce this to passengers: unlike this\n";
    echo "app's other \"face lock\" option (migrate_v23.php's Face ID/Windows\n";
    echo "Hello/Android unlock, which stores nothing biometric at all), this\n";
    echo "one does store something derived from a person's face — the\n";
    echo "descriptor above — and without expensive liveness detection it can\n";
    echo "potentially be fooled by a held-up photo. Treat it as a convenience,\n";
    echo "not a strong security control — the password always still works.\n\n";
    echo "To run it, open this URL with ?confirm=1 added, e.g.:\n";
    echo "  migrate_v24.php?confirm=1\n";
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
    if (!tableExists($pdo, 'face_credentials')) {
        $pdo->exec(
            "CREATE TABLE face_credentials (
                id INT AUTO_INCREMENT PRIMARY KEY,
                owner_type ENUM('admin','passenger') NOT NULL,
                owner_ref VARCHAR(32) NOT NULL,
                descriptor MEDIUMTEXT NOT NULL,
                label VARCHAR(100) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME NULL,
                INDEX idx_owner (owner_type, owner_ref)
            ) ENGINE=InnoDB"
        );
        $log[] = "Created table: face_credentials";
    } else {
        $log[] = "Table face_credentials already exists — skipped.";
    }

    echo "Migration complete.\n\n" . implode("\n", $log) . "\n\n";
    echo "Next steps:\n";
    echo "  - Nothing extra to configure — the \"Camera face match\" section on\n";
    echo "    the admin's Profile tab and the passenger dashboard's Face lock\n";
    echo "    card will just show \"no faces enrolled yet\" until someone taps\n";
    echo "    \"Set up camera face match\" there.\n";
} catch (PDOException $e) {
    http_response_code(500);
    echo "Migration failed: " . $e->getMessage() . "\n\nNothing after this point ran — safe to fix the issue and reload this page.\n";
}
