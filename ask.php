<?php
/**
 * Ask a Cam — vision Q&A endpoint (v1).
 *
 * GET /ask.php?cam=<id>&q=<question>
 * -> JSON {"answer": "...", "model": "...", "cost": 0.000x,
 *          "frame_source": "still|liveframe|thumbnail|windy",
 *          "frame_age_minutes": N|null, "camera": "..."}
 *
 * The frame comes from lib.php fetch_frame(): the camera's own fresh
 * still where available, else a true live frame grabbed from the
 * YouTube stream (yt-dlp + ffmpeg, best effort), else the YouTube
 * thumbnail with the stale caveat, else a Windy still fetched just
 * now from the tokenised URL the Windy API returned (age unknown).
 * The response says which one it was, so answers are never presented
 * as "live" when the frame wasn't.
 *
 * Model call, two paths (same models, same prompt, same response):
 *  - Local dev: ~/workspace/custom-connectors/custom.openrouter/bin/or_chat.py
 *    attaches the registered custom.openrouter credential at request time.
 *  - On the box (no helper present): a direct OpenRouter POST. The key
 *    resolves the palm/tharoor way — env OPENROUTER_API_KEY, then
 *    config.php next to this file, then the WordPress option
 *    wprag_openrouter_key read via wp-config.php. No key is stored here.
 */

header('Content-Type: application/json; charset=utf-8');
ini_set('display_errors', '0'); // never leak PHP warnings into the JSON
set_time_limit(240);

require_once __DIR__ . '/lib.php';

define('OR_CHAT', '/home/hatch/workspace/custom-connectors/custom.openrouter/bin/or_chat.py');
define('WP_ROOT', '/var/www/vhosts/socialnews.xyz/httpdocs/specpals.com/clickandbuilds/SocialNewsXYZ');
define('CHAT_URL', 'https://openrouter.ai/api/v1/chat/completions');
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

// ------------------------------------------------------- box path: direct OpenRouter

function openrouter_key()
{
    $key = getenv('OPENROUTER_API_KEY');
    if (!$key && file_exists(__DIR__ . '/config.php')) {
        include __DIR__ . '/config.php';
        if (defined('OPENROUTER_API_KEY')) {
            $key = OPENROUTER_API_KEY;
        }
    }
    if (!$key) {
        $wp_config = WP_ROOT . '/wp-config.php';
        $text = @file_get_contents($wp_config);
        if ($text !== false) {
            $get = function ($k) use ($text) {
                return preg_match("/define\(\s*'" . $k . "'\s*,\s*'([^']+)'/", $text, $m) ? $m[1] : null;
            };
            $prefix = preg_match("/\\\$table_prefix\s*=\s*'([^']+)'/", $text, $m) ? $m[1] : 'l9huvwhjjm';
            try {
                $pdo = new PDO(
                    'mysql:host=' . ($get('DB_HOST') ?: '127.0.0.1') . ';dbname=' . $get('DB_NAME') . ';charset=utf8mb4',
                    $get('DB_USER'),
                    $get('DB_PASSWORD'),
                    array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false)
                );
                $stmt = $pdo->prepare('SELECT option_value FROM ' . $prefix . 'options WHERE option_name = :name LIMIT 1');
                $stmt->execute(array(':name' => 'wprag_openrouter_key'));
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && !empty($row['option_value'])) {
                    $key = trim($row['option_value']);
                }
            } catch (Exception $e) {
                // fall through to the not-configured error below
            }
        }
    }
    return $key ? trim($key) : '';
}

function http_post_json($url, $payload, $headers, $timeout)
{
    if (!function_exists('curl_init')) {
        return array(null, 'PHP curl is not available on this server.', 0);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    $out = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false) {
        return array(null, 'Request failed: ' . $err, $code);
    }
    $data = json_decode($out, true);
    if ($code >= 400) {
        $detail = isset($data['error']['message']) ? $data['error']['message'] : ('HTTP ' . $code);
        return array(null, $detail, $code);
    }
    return array($data, null, $code);
}

function vision_payload($model, $prompt, $data_url)
{
    return array(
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
}

function call_model_direct($model, $prompt, $data_url)
{
    $key = openrouter_key();
    if ($key === '') {
        return array(null, 'The answer service is not configured on this server yet.', null, null);
    }
    list($data, $err, $code) = http_post_json(
        CHAT_URL,
        vision_payload($model, $prompt, $data_url),
        array('Content-Type: application/json', 'Authorization: Bearer ' . $key),
        90
    );
    if ($err !== null) {
        return array(null, $err, null, null);
    }
    $text = extract_text($data);
    if ($text === '') {
        return array(null, 'Model returned an empty answer.', $model, null);
    }
    return array($text, null, $model, null);
}

// ------------------------------------------------------- local path: or_chat.py helper

function call_model_helper($model, $prompt, $data_url)
{
    $desc = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    $proc = proc_open('python3 ' . escapeshellarg(OR_CHAT), $desc, $pipes);
    if (!is_resource($proc)) {
        return array(null, 'Could not start the model helper.', null, null);
    }
    fwrite($pipes[0], json_encode(vision_payload($model, $prompt, $data_url)));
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

function call_model($model, $prompt, $data_url)
{
    if (file_exists(OR_CHAT)) {
        return call_model_helper($model, $prompt, $data_url);
    }
    return call_model_direct($model, $prompt, $data_url);
}

$frame_note = $frame['source'] === 'still'
    ? 'This is the camera\'s own still image, captured '
        . ($frame['age_minutes'] === null ? 'recently' : $frame['age_minutes'] . ' minute(s) ago')
        . '.'
    : ($frame['source'] === 'liveframe'
        ? 'This frame was grabbed from the live stream seconds ago.'
        : ($frame['source'] === 'windy'
            ? 'This is a still image from Windy Webcams, fetched just now.'
            : 'This is the stream\'s thumbnail still, which may lag the live picture by minutes — describe only what you can see in it.'));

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
