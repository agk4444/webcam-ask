<?php
/**
 * Ask a Cam — vision Q&A endpoint (v1).
 *
 * GET /ask.php?cam=<id>&q=<question>
 * -> JSON {"answer": "...", "model": "...", "cost": 0.000x,
 *          "frame_source": "still|liveframe|thumbnail",
 *          "frame_age_minutes": N|null, "camera": "..."}
 *
 * The frame comes from lib.php fetch_frame(): the camera's own fresh
 * still where available, else a true live frame grabbed from the
 * YouTube stream (yt-dlp + ffmpeg, best effort), else the YouTube
 * thumbnail with the stale caveat. The response says which one it was,
 * so answers are never presented as "live" when the frame wasn't.
 *
 * Auth: no key is stored or printed here. The model call goes through
 * ~/workspace/custom-connectors/custom.openrouter/bin/or_chat.py, which
 * attaches the registered custom.openrouter credential at request time.
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0'); // never leak PHP warnings into the JSON
set_time_limit(240);

require_once __DIR__ . '/lib.php';

define('OR_CHAT', '/home/hatch/workspace/custom-connectors/custom.openrouter/bin/or_chat.py');
define('MODELS', array('qwen/qwen4-35b-a3b', 'openrouter/free'));

function fail($code, $msg)
{
    http_response_code($code);
    echo json_encode(array('error' => $msg));
    exit;
}

$cam = find_cam(isset($_GET['cam']) ? $_GET['cam'] : '');
$q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';
if ($cam === null) {
    fail(400, 'Unknown camera id.');
}
if ($q === '' || mb_strlen($q) > 300) {
    fail(400, 'Ask a question (up to 300 characters).');
}

$frame = fetch_frame($cam);
if (!$frame['ok']) {
    fail(502, $frame['error']);
}
$data_url = 'data:image/jpeg;base64,' . base64_encode($frame['bytes']);

function extract_text($data)
{
    if (!isset($data['choices'][0]['message'])) {
        return '';
    }
    $msg = $data['choices'][0]['message'];
    $c = isset($msg['content']) ? $msg['content'] : '';
    if (is_array($c)) {
        $parts = array();
        foreach ($c as $p) {
            if (isset($p['text'])) {
                $parts[] = $p['text'];
            }
        }
        $c = implode('', $parts);
    }
    return trim((string) $c);
}

function call_model($model, $prompt, $data_url)
{
    $payload = array(
        'model' => $model,
        'messages' => array(array(
            'role' => 'user',
            'content' => array(
                array('type' => 'text', 'text' => $prompt),
                array('type' => 'image_url', 'image_url' => array('url' => $data_url)),
            ),
        )),
        'max_tokens' => 500,
        'temperature' => 0.3,
        // Qwen4 is a reasoning model: thinking can eat the token budget
        // and return empty content unless reasoning is disabled (palm.php).
        'reasoning' => array('enabled' => false),
    );
    $desc = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $proc = proc_open('python3 ' . escapeshellarg(OR_CHAT), $desc, $pipes);
    if (!is_resource($proc)) {
        return array(null, 'Could not start the model helper.', null, null);
    }
    fwrite($pipes[0], json_encode($payload));
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $data = json_decode($out, true);
    if (!is_array($data) || isset($data['ok']) && $data['ok'] === false) {
        $err = isset($data['error']) ? $data['error'] : 'Model call failed.';
        return array(null, $err, null, null);
    }
    $text = extract_text($data);
    $cost = isset($data['usage']['cost']) ? (float) $data['usage']['cost'] : null;
    $used_model = isset($data['model']) ? $data['model'] : $model;
    if ($text === '') {
        return array(null, 'Model returned an empty answer.', $used_model, $cost);
    }
    return array($text, null, $used_model, $cost);
}

$frame_note = $frame['source'] === 'still'
    ? 'This is the camera\'s own still image, captured '
        . ($frame['age_minutes'] === null ? 'recently' : $frame['age_minutes'] . ' minute(s) ago')
        . '.'
    : ($frame['source'] === 'liveframe'
        ? 'This frame was grabbed from the live stream seconds ago.'
        : 'This is the stream\'s thumbnail still, which may lag the live picture by minutes — describe only what you can see in it.');

$prompt = "You are looking at a still frame from a live webcam: {$cam['name']}, {$cam['location']} (source: {$cam['source']}). "
    . $frame_note . ' '
    . "Answer this question about what is actually visible in the image, in 1-3 short sentences: {$q} "
    . "If the image does not show what the question asks about, say so plainly instead of guessing. "
    . "Do not describe anything you cannot see in the frame.";

$answer = null;
$err = null;
$model_used = null;
$cost = null;
foreach (MODELS as $model) {
    list($answer, $err, $model_used, $cost) = call_model($model, $prompt, $data_url);
    if ($answer !== null) {
        break;
    }
}
if ($answer === null) {
    fail(502, 'The vision service is busy right now — please try again in a minute. (' . $err . ')');
}

echo json_encode(array(
    'answer' => $answer,
    'model' => $model_used,
    'cost' => $cost,
    'frame_source' => $frame['source'],
    'frame_age_minutes' => $frame['age_minutes'],
    'camera' => $cam['name'],
));
