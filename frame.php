<?php
/**
 * GET /frame.php?cam=<id>
 * Serves the camera's current frame as a JPEG, with freshness headers:
 *   X-Frame-Source: still | liveframe | thumbnail | windy
 *   X-Frame-Age-Minutes: minutes since the still was captured (stills
 *     only; empty for thumbnails and Windy stills, whose age is unknown)
 *
 * Used by the UI so the user sees exactly the frame the model will see.
 * Stills are fetched fresh from the source on every request (no caching
 * — the NPS stills refresh every ~15 min and Windy/NPS terms want
 * fresh fetches, not stored copies).
 */
require_once __DIR__ . '/lib.php';
ini_set('display_errors', '0'); // never leak PHP warnings into the JPEG/JSON

$cam = find_cam(isset($_GET['cam']) ? $_GET['cam'] : '');
if ($cam === null) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(array('error' => 'Unknown camera id.'));
    exit;
}

$frame = fetch_frame($cam);
if (!$frame['ok']) {
    http_response_code(502);
    header('Content-Type: application/json');
    echo json_encode(array('error' => $frame['error']));
    exit;
}

header('Content-Type: image/jpeg');
header('X-Frame-Source: ' . $frame['source']);
header('X-Frame-Age-Minutes: ' . ($frame['age_minutes'] === null ? '' : $frame['age_minutes']));
header('Cache-Control: no-store');
echo $frame['bytes'];
