<?php
// webauthn_helper.php — thin wrapper around the vendored lbuchs/WebAuthn
// library (lib/webauthn/, MIT licensed, from
// https://github.com/lbuchs/WebAuthn — copied in directly rather than via
// Composer/Packagist, which this sandbox's network can't reach, but the
// library itself needs nothing beyond PHP's own OpenSSL/Mbstring
// extensions, so vendoring the source is all "installing" it ever meant
// here). This is what makes "face lock" possible without this app ever
// touching a photo of anyone's face: the actual biometric check (Face ID,
// Windows Hello, Android face/fingerprint unlock) happens entirely inside
// the user's own device. All this server ever sees is a public key and a
// cryptographic signature proving "the device that has the matching
// private key says its owner just verified themselves" — the standard
// WebAuthn/FIDO2/passkey model used for "Sign in with your fingerprint"
// on most real sites. See face_helper.php (a later round) for the other,
// very different "face lock" option — an actual camera-based face match.

spl_autoload_register(function ($class) {
    $prefix = 'lbuchs\\WebAuthn\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/lib/webauthn/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) require $file;
});

// The "relying party ID" WebAuthn ties every registered credential to —
// must be the exact domain the page is served from (a bare IP address, or
// mismatched domain, makes the browser refuse the whole operation). Reading
// it from the actual request rather than hardcoding it is what lets the
// same code work on smartyonline.in in production and on localhost while
// testing, with nothing to keep in sync by hand.
function webAuthnRpId() {
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return explode(':', $host)[0];
}

// One shared instance, configured the same way everywhere it's used.
// $useBase64UrlEncoding=true (the 4th constructor arg) makes every binary
// field in the JSON this emits (challenge, credential ids, ...) a plain
// base64url string instead of the library's own custom serialization
// format — simpler for dashboard.html/admin.html's own small, dependency-
// free JS to encode/decode by hand.
function webAuthnInstance() {
    return new \lbuchs\WebAuthn\WebAuthn('SMARTY', webAuthnRpId(), null, true);
}

// Who a WebAuthn action is being registered/verified for, from the
// existing session — admin and passenger sessions already coexist
// independently (see auth.php), so this just names whichever is active.
// owner_ref is a plain string either way: the admin "slot" (1 or 2 — see
// $_SESSION['admin_slot'], set at login) for the shared/second admin
// password, or the passenger's own users.id.
function currentWebAuthnOwner() {
    if (isAdmin()) {
        return ['type' => 'admin', 'ref' => (string)($_SESSION['admin_slot'] ?? 1)];
    }
    if (currentUserId()) {
        return ['type' => 'passenger', 'ref' => (string)currentUserId()];
    }
    return null;
}
