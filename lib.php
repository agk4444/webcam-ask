<?php
/**
 * Ask a Cam — shared frame fetching.
 *
 * fetch_frame($cam) returns:
 *   array('ok'=>true, 'bytes'=>..., 'source'=>'still'|'liveframe'|'thumbnail',
 *         'age_minutes'=>int|null, 'frame_url'=>string)
 * or array('ok'=>false, 'error'=>...).
 *
 * Frame sources, in order of freshness:
 *  - 'still': the camera's own still JPEG (NPS ARD cams refresh every
 *    ~15 min; Last-Modified gives the true frame age).
 *  - 'liveframe': a frame grabbed seconds ago from the YouTube live
 *    stream with yt-dlp + ffmpeg (bin/yt-dlp). Works only when the
 *    stream is actually live under that video ID right now — YouTube
 *    rotates live-stream IDs, so this fails often; see below.
 *  - 'thumbnail': the YouTube thumbnail (i.ytimg.com). A recent still,
 *    NOT a guaranteed live frame — it can lag by minutes or be a fixed
 *    poster. The UI must label it as such.
 *
 * yt-dlp frame grabs sit outside YouTube's ToS (downloading not
 * expressly authorised). It is best-effort here, with thumbnail
 * fallback, and is NOT the production backbone — still-image sources
 * are. See live-cam-sources-research.md §6.
 */

// yt-dlp: local bin/ copy first, else the box/system install on PATH
// (the box already has yt-dlp), else the YT_DLP env var.
$ytdlp = getenv('YT_DLP');
if (!$ytdlp) {
    $ytdlp = file_exists(__DIR__ . '/bin/yt-dlp') ? __DIR__ . '/bin/yt-dlp' : 'yt-dlp';
}
define('YTDLP', $ytdlp);
define('FFMPEG', '/usr/bin/ffmpeg');

function http_get($url, &$last_modified = null, $timeout = 25)
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Ask-a-Cam prototype)');
    curl_setopt($ch, CURLOPT_HEADER, true);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $header_size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    if ($raw === false || $code !== 200) {
        return false;
    }
    $headers = substr($raw, 0, $header_size);
    if (preg_match('/^Last-Modified:\s*(.+)$/mi', $headers, $m)) {
        $last_modified = trim($m[1]);
    }
    $body = substr($raw, $header_size);
    return (strlen($body) > 1000) ? $body : false;
}

function downscale($bytes, $max_side = 1024)
{
    if (!function_exists('imagecreatefromstring')) {
        return $bytes;
    }
    $info = @getimagesizefromstring($bytes);
    if ($info === false || max($info[0], $info[1]) <= $max_side) {
        return $bytes;
    }
    $img = @imagecreatefromstring($bytes);
    if ($img === false) {
        return $bytes;
    }
    $scale = $max_side / max($info[0], $info[1]);
    $nw = (int) round($info[0] * $scale);
    $nh = (int) round($info[1] * $scale);
    $small = imagecreatetruecolor($nw, $nh);
    imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
    ob_start();
    imagejpeg($small, null, 85);
    $bytes = ob_get_clean();
    imagedestroy($img);
    imagedestroy($small);
    return $bytes;
}

function age_minutes($last_modified)
{
    if ($last_modified === null) {
        return null;
    }
    $t = strtotime($last_modified);
    if ($t === false) {
        return null;
    }
    return max(0, (int) round((time() - $t) / 60));
}

function yt_live_frame($video_id)
{
    if (!is_executable(YTDLP) || !is_executable(FFMPEG)) {
        return false;
    }
    $url = 'https://www.youtube.com/watch?v=' . $video_id;
    $cmd = 'timeout 45 ' . escapeshellarg(YTDLP)
        . ' -g --no-warnings ' . escapeshellarg($url) . ' 2>/dev/null';
    $out = shell_exec($cmd);
    $out = ($out === null) ? '' : trim($out);
    if ($out === '') {
        return false;
    }
    $lines = explode("\n", $out);
    $stream = trim($lines[0]);
    if (strpos($stream, 'http') !== 0) {
        return false;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'askcam') . '.jpg';
    $cmd2 = 'timeout 60 ' . escapeshellarg(FFMPEG)
        . ' -y -v error -i ' . escapeshellarg($stream)
        . ' -frames:v 1 ' . escapeshellarg($tmp) . ' 2>/dev/null';
    shell_exec($cmd2);
    if (!is_file($tmp) || filesize($tmp) < 5000) {
        @unlink($tmp);
        return false;
    }
    $bytes = file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
}

function hls_frame($stream_url)
{
    // Grab one frame from a direct HLS (.m3u8) stream — same shape as
    // yt_live_frame, minus the yt-dlp step: the stream URL is already
    // in cams.json. Used for type "video" cams (WV511, Caltrans).
    if (!is_executable(FFMPEG)) {
        return false;
    }
    if (strpos($stream_url, 'http') !== 0) {
        return false;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'askcam') . '.jpg';
    $cmd = 'timeout 60 ' . escapeshellarg(FFMPEG)
        . ' -y -v error -i ' . escapeshellarg($stream_url)
        . ' -frames:v 1 ' . escapeshellarg($tmp) . ' 2>/dev/null';
    shell_exec($cmd);
    if (!is_file($tmp) || filesize($tmp) < 5000) {
        @unlink($tmp);
        return false;
    }
    $bytes = file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
}

function fetch_frame($cam)
{
    if ($cam['type'] === 'video' && !empty($cam['streamUrl'])) {
        $live = hls_frame($cam['streamUrl']);
        if ($live !== false) {
            return array(
                'ok' => true,
                'bytes' => downscale($live),
                'source' => 'liveframe',
                'age_minutes' => 0,
                'frame_url' => $cam['streamUrl'],
            );
        }
        // Fall through to the still image if this cam has one
        // (Caltrans video cams keep their stillUrl); WV video cams
        // have none, so the error below is the answer for them.
        if (empty($cam['stillUrl'])) {
            return array('ok' => false, 'error' => 'Live video frame unavailable for this camera right now.');
        }
    }

    if (($cam['type'] === 'still' || $cam['type'] === 'video') && !empty($cam['stillUrl'])) {
        $lm = null;
        $bytes = http_get($cam['stillUrl'], $lm, 25);
        if ($bytes !== false) {
            return array(
                'ok' => true,
                'bytes' => downscale($bytes),
                'source' => 'still',
                'age_minutes' => age_minutes($lm),
                'frame_url' => $cam['stillUrl'],
            );
        }
        return array('ok' => false, 'error' => 'Still image unavailable for this camera right now.');
    }

    if ($cam['type'] === 'youtube' && !empty($cam['videoId'])) {
        // Best effort: a true live frame. Falls back to thumbnail.
        $live = yt_live_frame($cam['videoId']);
        if ($live !== false) {
            return array(
                'ok' => true,
                'bytes' => downscale($live),
                'source' => 'liveframe',
                'age_minutes' => 0,
                'frame_url' => 'https://www.youtube.com/watch?v=' . $cam['videoId'],
            );
        }
        foreach (array('maxresdefault', 'hqdefault') as $size) {
            $url = 'https://i.ytimg.com/vi/' . $cam['videoId'] . '/' . $size . '.jpg';
            $lm = null;
            $bytes = http_get($url, $lm, 20);
            if ($bytes !== false) {
                return array(
                    'ok' => true,
                    'bytes' => downscale($bytes),
                    'source' => 'thumbnail',
                    'age_minutes' => null,
                    'frame_url' => $url,
                );
            }
        }
        return array('ok' => false, 'error' => 'Could not fetch a current frame for this camera (thumbnail unavailable).');
    }

    return array('ok' => false, 'error' => 'Unknown camera type.');
}

function load_cams()
{
    $cams = json_decode(file_get_contents(__DIR__ . '/cams.json'), true);
    return is_array($cams) ? $cams : array();
}

function find_cam($id)
{
    foreach (load_cams() as $c) {
        if ($c['id'] === $id) {
            return $c;
        }
    }
    return null;
}
