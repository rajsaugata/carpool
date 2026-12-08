<?php
// push_helper.php — sends browser push notifications using VAPID, so no
// paid account or third-party API is involved.
//
// Round 115: rewritten to use webpush.php, a from-scratch pure-PHP
// implementation (OpenSSL + hash only) instead of the minishlink/web-push
// Composer package this used to depend on. That dependency turned out to
// be the actual reason push never worked on the live site — the one-time
// `composer require` step it needed was never run there. See webpush.php's
// own header comment for the full story and how the crypto was verified.
//
// This file is still defensive on purpose: if vapid_config.php hasn't
// been generated yet (via vapid_setup.php), push notifications are simply
// skipped everywhere they'd otherwise fire — nothing else in the app
// (accounts, requests, the dashboard) depends on this working.

require_once __DIR__ . '/webpush.php';

$GLOBALS['__PUSH_ENABLED'] = false;

$vapidConfigPath = __DIR__ . '/vapid_config.php';

if (file_exists($vapidConfigPath)) {
    require $vapidConfigPath; // defines $VAPID_SUBJECT, $VAPID_PUBLIC_KEY, $VAPID_PRIVATE_KEY (base64url strings)

    if (!empty($VAPID_PUBLIC_KEY) && !empty($VAPID_PRIVATE_KEY) && strpos($VAPID_PUBLIC_KEY, 'REPLACE_WITH_GENERATED') === false) {
        $GLOBALS['__PUSH_ENABLED'] = true;
        $GLOBALS['__VAPID_SUBJECT'] = $VAPID_SUBJECT;
        $GLOBALS['__VAPID_PUBLIC_KEY'] = $VAPID_PUBLIC_KEY;
        $GLOBALS['__VAPID_PRIVATE_KEY'] = $VAPID_PRIVATE_KEY;
        $GLOBALS['__VAPID_PUBLIC_RAW'] = wp_b64url_decode($VAPID_PUBLIC_KEY);
        $GLOBALS['__VAPID_PRIVATE_RAW'] = wp_b64url_decode($VAPID_PRIVATE_KEY);
    }
}

function pushIsEnabled() {
    return !empty($GLOBALS['__PUSH_ENABLED']);
}

function pushPublicKey() {
    return pushIsEnabled() ? $GLOBALS['__VAPID_PUBLIC_KEY'] : null;
}

/**
 * Sends one push message to every row in $subs (each with endpoint/p256dh/
 * auth), deleting any the push service reports as gone. Shared by all
 * three send*() functions below — they only differ in which table they
 * read subscriptions from and which table to clean up.
 */
function pushSendToSubscriptionRows($pdo, $subs, $title, $body, $deleteTable) {
    if (!$subs) return 0;
    $payload = json_encode(['title' => $title, 'body' => $body]);
    $sent = 0;
    foreach ($subs as $sub) {
        $result = wpSendToSubscription(
            $sub['endpoint'],
            $sub['p256dh'],
            $sub['auth'],
            $GLOBALS['__VAPID_SUBJECT'],
            $GLOBALS['__VAPID_PUBLIC_RAW'],
            $GLOBALS['__VAPID_PRIVATE_RAW'],
            $payload
        );
        if ($result['success']) {
            $sent++;
        } elseif ($result['expired']) {
            $del = $pdo->prepare("DELETE FROM $deleteTable WHERE endpoint = ?");
            $del->execute([$sub['endpoint']]);
        }
    }
    return $sent;
}

/**
 * Send a push notification to every device a user has subscribed on.
 * Silently does nothing if push isn't configured, or the user has no
 * subscriptions. Never throws — a push failure should never break the
 * admin action (assign/decline/etc.) that triggered it.
 */
function sendPushToUser($pdo, $userId, $title, $body) {
    if (!pushIsEnabled()) return;
    try {
        $rows = $pdo->prepare('SELECT endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
        $rows->execute([$userId]);
        pushSendToSubscriptionRows($pdo, $rows->fetchAll(), $title, $body, 'push_subscriptions');
    } catch (\Throwable $e) {
        // Never let a push failure break the caller.
    }
}

/**
 * Broadcast a push notification to every device anyone has ever
 * subscribed on — for announcements that aren't about any one passenger's
 * own booking, unlike sendPushToUser() above which only ever targets one
 * person. Returns how many notifications were actually delivered
 * successfully, so the caller can tell the admin something meaningful
 * ("sent to 3 devices" vs. "no one has push turned on yet").
 */
function sendPushToAllUsers($pdo, $title, $body) {
    if (!pushIsEnabled()) return 0;
    try {
        $subs = $pdo->query('SELECT endpoint, p256dh, auth FROM push_subscriptions')->fetchAll();
        return pushSendToSubscriptionRows($pdo, $subs, $title, $body, 'push_subscriptions');
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Send a push notification to every device the admin has subscribed on
 * (admin_push_subscriptions — a separate table from push_subscriptions
 * above, since the admin has no `users` row to key a subscription off
 * of). Used for the admin<->passenger chat, so the admin can find out
 * about a new message without admin.html open. Same defensive contract
 * as sendPushToUser(): silently does nothing if push isn't configured or
 * the admin has no subscriptions, never throws.
 */
function sendPushToAdmin($pdo, $title, $body) {
    if (!pushIsEnabled()) return;
    try {
        $subs = $pdo->query('SELECT endpoint, p256dh, auth FROM admin_push_subscriptions')->fetchAll();
        pushSendToSubscriptionRows($pdo, $subs, $title, $body, 'admin_push_subscriptions');
    } catch (\Throwable $e) {
        // Never let a push failure break the caller.
    }
}
