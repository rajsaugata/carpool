<?php
// webpush.php — round 115: a from-scratch, pure-PHP implementation of Web
// Push (RFC 8291 message encryption + RFC 8292 VAPID authentication), with
// NO Composer dependency and NO vendor/ folder to install or deploy.
//
// Why this exists: push notifications have never actually worked on the
// live site, because the previous approach (the minishlink/web-push
// Composer package) needed a one-time `composer require` command run on
// whichever machine hosts the live site, and that step was never
// completed there — confirmed this round by calling the live site's own
// `vapid_public_key` action and getting back {"enabled":false}. Getting
// push working the old way would mean running Composer somewhere with
// access to the live host and then deploying a vendor/ folder (dozens of
// files) alongside the app — awkward on a shared host, and not something
// this session's tools can do for you. This file needs nothing extra:
// every function below uses only PHP's built-in openssl/hash extensions,
// which are already present (they're what the rest of this app's crypto —
// WebAuthn, session tokens — already relies on).
//
// Every piece of non-trivial cryptography here (the aes128gcm payload
// encryption specifically) was verified before being written into this
// file by reproducing RFC 8291's own published Appendix A worked example
// byte-for-byte — the same reference vector real browsers and push
// services are tested against. See the round's write-up for the
// verification script. The VAPID JWT signing was verified by a
// sign-with-private-key / verify-with-public-key-only round trip, exactly
// mirroring what a push service does on receipt.
//
// No changes are needed anywhere else that already calls into
// push_helper.php — sendPushToUser(), sendPushToAllUsers(),
// sendPushToAdmin(), pushIsEnabled(), and pushPublicKey() all keep their
// exact same names and behavior; this file only replaces what used to
// happen *inside* them.

function wp_b64url_decode($s) {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    return base64_decode($s);
}
function wp_b64url_encode($bin) {
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

// ---- Minimal ASN.1 DER builders — just enough to hand OpenSSL a P-256 key
//      it already knows every coordinate of. No elliptic-curve math is
//      performed by this file anywhere: key generation uses OpenSSL's own
//      openssl_pkey_new(), and ECDH uses OpenSSL's own openssl_pkey_derive() —
//      these builders only repackage already-known bytes into the DER shape
//      OpenSSL's key-loading functions expect. ----
function wp_asn1_len($len) {
    if ($len < 128) return chr($len);
    $bytes = '';
    while ($len > 0) { $bytes = chr($len & 0xff) . $bytes; $len >>= 8; }
    return chr(0x80 | strlen($bytes)) . $bytes;
}
function wp_asn1_seq($body) { return "\x30" . wp_asn1_len(strlen($body)) . $body; }
function wp_asn1_octet($bin) { return "\x04" . wp_asn1_len(strlen($bin)) . $bin; }
function wp_asn1_bitstring($bin) { return "\x03" . wp_asn1_len(strlen($bin) + 1) . "\x00" . $bin; }
function wp_asn1_explicit($tagnum, $body) { return chr(0xA0 | $tagnum) . wp_asn1_len(strlen($body)) . $body; }

const WP_OID_EC_PUBLIC_KEY = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01";   // 1.2.840.10045.2.1
const WP_OID_PRIME256V1    = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07"; // 1.2.840.10045.3.1.7

// SEC1 "EC PRIVATE KEY" PEM from a known raw 32-byte scalar + known raw
// 65-byte uncompressed point (0x04||X||Y). Used to reload a VAPID private
// key from storage on each request (OpenSSL resources can't be persisted
// across PHP requests).
function wp_ec_private_pem($d_raw, $Q_raw) {
    $der = wp_asn1_seq(
        "\x02\x01\x01" .
        wp_asn1_octet($d_raw) .
        wp_asn1_explicit(0, WP_OID_PRIME256V1) .
        wp_asn1_explicit(1, wp_asn1_bitstring($Q_raw))
    );
    return "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
}

// SubjectPublicKeyInfo PEM from a known raw 65-byte uncompressed point.
// Used to load a subscriber's own public key (their p256dh) for ECDH.
function wp_ec_public_pem($Q_raw) {
    $der = wp_asn1_seq(wp_asn1_seq(WP_OID_EC_PUBLIC_KEY . WP_OID_PRIME256V1) . wp_asn1_bitstring($Q_raw));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// DER SEQUENCE{INTEGER r, INTEGER s} -> raw fixed-width r||s (JOSE format,
// what a JWS ES256 signature actually is).
function wp_der_sig_to_jose($der, $keysize = 32) {
    $offset = 1; // skip SEQUENCE tag
    $len = ord($der[$offset]); $offset++;
    if ($len & 0x80) { $offset += ($len & 0x7f); } // skip long-form length bytes
    $parts = [];
    for ($i = 0; $i < 2; $i++) {
        $offset++; // skip INTEGER tag (0x02)
        $ilen = ord($der[$offset]); $offset++;
        $bytes = substr($der, $offset, $ilen);
        $offset += $ilen;
        while (strlen($bytes) > $keysize && ord($bytes[0]) === 0) $bytes = substr($bytes, 1);
        $parts[] = str_pad($bytes, $keysize, "\x00", STR_PAD_LEFT);
    }
    return $parts[0] . $parts[1];
}

function wp_asn1_int_from_unsigned($bin) {
    while (strlen($bin) > 1 && ord($bin[0]) === 0 && (ord($bin[1]) & 0x80) === 0) $bin = substr($bin, 1);
    if (ord($bin[0]) & 0x80) $bin = "\x00" . $bin;
    return "\x02" . wp_asn1_len(strlen($bin)) . $bin;
}

// ---- Manual HKDF (RFC 5869) via HMAC-SHA256 ----
function wp_hkdf_extract($salt, $ikm) { return hash_hmac('sha256', $ikm, $salt, true); }
function wp_hkdf_expand($prk, $info, $length) {
    $t = ''; $out = ''; $i = 1;
    while (strlen($out) < $length) {
        $t = hash_hmac('sha256', $t . $info . chr($i), $prk, true);
        $out .= $t;
        $i++;
    }
    return substr($out, 0, $length);
}

/**
 * Generates a fresh VAPID/application-server EC keypair. Returns raw bytes,
 * NOT strings — the caller decides how to encode them for storage.
 */
function wpGenerateKeypair() {
    $res = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    if ($res === false) throw new \Exception('EC key generation failed: ' . openssl_error_string());
    $details = openssl_pkey_get_details($res);
    $d = str_pad($details['ec']['d'], 32, "\x00", STR_PAD_LEFT);
    $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
    $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
    return ['private' => $d, 'public' => "\x04" . $x . $y];
}

/**
 * Encrypts $plaintext per RFC 8291 (aes128gcm) for delivery to one
 * subscriber, identified by their p256dh (public key) and auth secret
 * (both raw bytes here — the caller base64url-decodes first). Returns the
 * full encrypted body ready to POST as-is, plus the ephemeral public key
 * used (not needed by the caller, kept for symmetry/debugging).
 */
function wpEncryptPayload($ua_public_raw, $auth_secret_raw, $plaintext) {
    $ephemeral = wpGenerateKeypair();
    $as_private_raw = $ephemeral['private'];
    $as_public_raw = $ephemeral['public'];
    $salt = random_bytes(16);

    $asPrivKey = openssl_pkey_get_private(wp_ec_private_pem($as_private_raw, $as_public_raw));
    if ($asPrivKey === false) throw new \Exception('ephemeral key load failed: ' . openssl_error_string());
    $uaPubKey = openssl_pkey_get_public(wp_ec_public_pem($ua_public_raw));
    if ($uaPubKey === false) throw new \Exception('subscriber public key invalid: ' . openssl_error_string());

    $ecdhSecret = openssl_pkey_derive($uaPubKey, $asPrivKey, 256);
    if ($ecdhSecret === false) throw new \Exception('ECDH derive failed: ' . openssl_error_string());

    $prkKey = wp_hkdf_extract($auth_secret_raw, $ecdhSecret);
    $keyInfo = "WebPush: info\x00" . $ua_public_raw . $as_public_raw;
    $ikm = wp_hkdf_expand($prkKey, $keyInfo, 32);

    $prk = wp_hkdf_extract($salt, $ikm);
    $cek = wp_hkdf_expand($prk, "Content-Encoding: aes128gcm\x00", 16);
    $nonce = wp_hkdf_expand($prk, "Content-Encoding: nonce\x00", 12);

    $record = $plaintext . "\x02"; // single-record padding delimiter

    $tag = '';
    $ciphertext = openssl_encrypt($record, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ciphertext === false) throw new \Exception('AES-GCM encrypt failed: ' . openssl_error_string());

    $header = $salt . pack('N', 4096) . chr(strlen($as_public_raw)) . $as_public_raw;
    return $header . $ciphertext . $tag;
}

/**
 * Builds the "Authorization: vapid t=..., k=..." header value (RFC 8292)
 * for a request to $audience (the push service's own origin, e.g.
 * "https://fcm.googleapis.com" — read from the subscription's own
 * endpoint, never hardcoded, since different browsers use different push
 * services).
 */
function wpVapidAuthHeader($audience, $subject, $vapidPublicRaw, $vapidPrivateRaw) {
    $header = wp_b64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $payload = wp_b64url_encode(json_encode([
        'aud' => $audience,
        'exp' => time() + 12 * 3600,
        'sub' => $subject,
    ]));
    $signingInput = $header . '.' . $payload;

    $privKey = openssl_pkey_get_private(wp_ec_private_pem($vapidPrivateRaw, $vapidPublicRaw));
    if ($privKey === false) throw new \Exception('VAPID private key invalid: ' . openssl_error_string());

    $derSig = '';
    if (!openssl_sign($signingInput, $derSig, $privKey, OPENSSL_ALGO_SHA256)) {
        throw new \Exception('VAPID signing failed: ' . openssl_error_string());
    }
    $jwt = $signingInput . '.' . wp_b64url_encode(wp_der_sig_to_jose($derSig, 32));

    return 'vapid t=' . $jwt . ', k=' . wp_b64url_encode($vapidPublicRaw);
}

/**
 * Sends one push message to one subscription. $endpoint/$p256dh_b64url/
 * $auth_b64url come straight from the push_subscriptions row (as the
 * browser gave them — base64url text). Returns an array:
 *   ['success' => bool, 'http_status' => int|null, 'expired' => bool]
 * 'expired' is true when the push service says this subscription is gone
 * (404/410) — the caller should delete that row. Never throws; any
 * failure (bad key data, network error, curl missing) comes back as
 * success=false rather than breaking whatever triggered the notification.
 */
function wpSendToSubscription($endpoint, $p256dh_b64url, $auth_b64url, $vapidSubject, $vapidPublicRaw, $vapidPrivateRaw, $payloadJson, $ttl = 2419200) {
    try {
        $uaPublicRaw = wp_b64url_decode($p256dh_b64url);
        $authSecretRaw = wp_b64url_decode($auth_b64url);
        if (strlen($uaPublicRaw) !== 65 || strlen($authSecretRaw) < 16) {
            return ['success' => false, 'http_status' => null, 'expired' => false];
        }

        $body = wpEncryptPayload($uaPublicRaw, $authSecretRaw, $payloadJson);

        $parsedHost = parse_url($endpoint);
        $audience = ($parsedHost['scheme'] ?? 'https') . '://' . ($parsedHost['host'] ?? '');
        $authHeader = wpVapidAuthHeader($audience, $vapidSubject, $vapidPublicRaw, $vapidPrivateRaw);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'TTL: ' . (int)$ttl,
                'Authorization: ' . $authHeader,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($ch);
        curl_close($ch);

        if ($curlError) return ['success' => false, 'http_status' => null, 'expired' => false];

        $success = $status >= 200 && $status < 300;
        $expired = $status === 404 || $status === 410;
        return ['success' => $success, 'http_status' => $status, 'expired' => $expired];
    } catch (\Throwable $e) {
        return ['success' => false, 'http_status' => null, 'expired' => false];
    }
}
