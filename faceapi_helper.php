<?php
// faceapi_helper.php — small support code for the second "face lock"
// option: an actual camera-based face match, using face-api.js running
// entirely in the browser (lib/faceapi/, models/ — vendored the same way
// as lib/webauthn/, see webauthn_helper.php for that precedent and why
// vendoring beats a CDN dependency here). This file only ever handles a
// face *descriptor* — 128 floating-point numbers describing face
// geometry, computed client-side — never a photo or video frame; nothing
// here can turn a descriptor back into an image.
//
// Ownership (which admin slot or passenger a face credential belongs to)
// reuses currentWebAuthnOwner() from webauthn_helper.php — the model is
// identical for both "face lock" options (an admin "slot" 1/2, or a
// passenger's own users.id), so there's no reason for a second version
// of that logic to exist.

// Euclidean distance between two equal-length numeric vectors — the
// standard way to compare two face-api.js descriptors. Smaller = more
// similar; face-api.js's own docs suggest ~0.6 as a same-person cutoff
// for its recognition model. FACE_MATCH_THRESHOLD below is deliberately
// stricter than that default, since this app has no liveness detection
// to lean on as a second line of defense.
function faceDescriptorDistance($a, $b) {
    $sum = 0.0;
    $n = min(count($a), count($b));
    for ($i = 0; $i < $n; $i++) {
        $diff = (float)$a[$i] - (float)$b[$i];
        $sum += $diff * $diff;
    }
    return sqrt($sum);
}

const FACE_DESCRIPTOR_LENGTH = 128;
const FACE_MATCH_THRESHOLD = 0.5;
// A login is only accepted if the best match also beats the second-best
// match by at least this much — guards against a borderline case where
// two different enrolled people are both close to the presented face
// (e.g. two thresholds-away matches on a small, closely-related roster
// like a family carpool) from being resolved by whichever happened to be
// scanned first in the database.
const FACE_MATCH_MARGIN = 0.07;

function validFaceDescriptor($d) {
    if (!is_array($d) || count($d) !== FACE_DESCRIPTOR_LENGTH) return false;
    foreach ($d as $v) {
        if (!is_numeric($v)) return false;
    }
    return true;
}
