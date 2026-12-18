<?php
/**
 * Windy Webcams API (v3) integration — behind a key.
 *
 * GET /windy.php?action=list&categories=beach&limit=10&offset=0
 * GET /windy.php?action=get&id=<webcamId>
 * GET /windy.php?action=categories
 * GET /windy.php?action=nearby&lat=..&lon=..&radius=50
 * GET /windy.php?action=geocode&q=<address>[&limit=5] — Nominatim; needs
 *   no Windy key. limit defaults to 1 (single {lat, lon, display_name});
 *   limit>1 returns {results: [{lat, lon, display_name}, ...]} for the
 *   address autocomplete dropdown.
 *
 * Endpoints per the public Windy Webcams API v3 docs
 * (https://api.windy.com/webcams/docs and the v2→v3 migration guide):
 *   GET https://api.windy.com/webcams/api/v3/webcams
 *   GET https://api.windy.com/webcams/api/v3/webcams/{webcamId}
 *   GET https://api.windy.com/webcams/api/v3/categories
 *   GET https://api.windy.com/webcams/api/v3/countries
 *   GET https://api.windy.com/webcams/api/v3/regions
 *   GET https://api.windy.com/webcams/api/v3/cities
 *   GET https://api.windy.com/webcams/api/v3/map/clusters
 * Auth: header `x-windy-api-key: <key>`.
 * List filters: ?categories=a,b&categoryOperation=or&limit=0-50
 *   &offset=0&include=location,images,urls,player,categories&lang=en
 *   &nearby=lat,lon,radiusKm (max 250) or bbox via /map/clusters.
 * Image URLs are tokenised and expire after 10 minutes on the free
 * tier (24h on Pro) — re-request on every page load, never cache
 * them. Free-tier listing offset is capped at 1,000; enumerate by
 * region/bounding box instead of paging the whole catalogue.
 *
 * This code was TESTED against the live API on Dec 17, 2026 (free key):
 * categories and list return real data. One live-API quirk is handled
 * in windy_numeric_id(): the list endpoint returns no numeric `id`
 * field — the id only appears inside the record's detail/player URLs.
 * Response shapes are otherwise handled defensively: the normaliser
 * reads the documented v3 fields and falls back gracefully.
 */

header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/windy-config.php';

// Geocode runs before the Windy key check: it needs no Windy key.
// Server-side (not browser) so the request carries a proper
// identifying User-Agent, per Nominatim's usage policy — browsers
// cannot set one. limit defaults to 1 and returns a single
// {lat, lon, display_name}; limit>1 returns {results: [...]} with up
// to `limit` candidates, for the address autocomplete dropdown.
// Errors are the same either way: 400 empty query, 404 no match,
// 502 Nominatim down.
if (isset($_GET['action']) && $_GET['action'] === 'geocode') {
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    if ($q === '') {
        http_response_code(400);
        echo json_encode(array('error' => 'Missing address (q).'));
        exit;
    }
    $limit = isset($_GET['limit']) ? max(1, min(10, intval($_GET['limit']))) : 1;
    $url = 'https://nominatim.openstreetmap.org/search?format=json&limit=' . $limit . '&addressdetails=0&q=' . urlencode($q);
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_USERAGENT, 'webcam-ask/1.0 (https://webcams.socialnews.xyz/)');
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) {
        http_response_code(502);
        echo json_encode(array('error' => 'Address lookup failed — please try again.'));
        exit;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data)) {
        http_response_code(404);
        echo json_encode(array('error' => 'Address not found — try a place name, city, or full address.'));
        exit;
    }
    if ($limit === 1) {
        $hit = $data[0];
        echo json_encode(array(
            'lat' => (float) $hit['lat'],
            'lon' => (float) $hit['lon'],
            'display_name' => isset($hit['display_name']) ? $hit['display_name'] : $q,
        ));
        exit;
    }
    $out = array();
    foreach ($data as $hit) {
        $out[] = array(
            'lat' => (float) $hit['lat'],
            'lon' => (float) $hit['lon'],
            'display_name' => isset($hit['display_name']) ? $hit['display_name'] : $q,
        );
    }
    echo json_encode(array('results' => $out));
    exit;
}

$key = getenv('WINDY_API_KEY');
if ($key === false || $key === '') {
    $key = defined('WINDY_API_KEY') ? WINDY_API_KEY : '';
}
if ($key === '') {
    http_response_code(501);
    echo json_encode(array(
        'error' => 'Windy API key not configured.',
        'how' => 'Get a free key at https://api.windy.com/keys and paste it into windy-config.php (WINDY_API_KEY) or set the WINDY_API_KEY environment variable. See README.md.',
    ));
    exit;
}

define('WINDY_BASE', 'https://api.windy.com/webcams/api/v3');

function windy_get($path, $params = array())
{
    global $key;
    $url = WINDY_BASE . $path;
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 25);
    curl_setopt($ch, CURLOPT_HTTPHEADER, array('x-windy-api-key: ' . $key));
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) {
        return array(null, $code, 'Request to Windy failed.');
    }
    $data = json_decode($raw, true);
    if ($code !== 200) {
        $msg = isset($data['message']) ? $data['message'] : ('Windy API returned HTTP ' . $code);
        return array(null, $code, $msg);
    }
    return array($data, $code, null);
}

// Normalise one v3 webcam record to the app's cam shape.
// Documented v3 fields: id, title, location {city, region, country,
//   latitude, longitude}, images {current {preview, ...}, ...},
//   player {live, day}, urls {detail, ...}, categories [{id, name}].
// Live-API note (Dec 17, 2026): the list endpoint does NOT return a
// numeric `id` field — the id only appears inside the record's URLs
// (detail / player). Resolve it from there so `id`/`windy_id` are
// real and `?action=get&id=<id>` works off list results.
function windy_numeric_id($w)
{
    if (isset($w['id']) && preg_match('/^\d+$/', (string) $w['id'])) {
        return (string) $w['id'];
    }
    if (isset($w['webcamId']) && is_numeric($w['webcamId'])) {
        return (string) $w['webcamId'];
    }
    $urls = array();
    if (isset($w['urls']['detail'])) {
        $urls[] = $w['urls']['detail'];
    }
    if (isset($w['player']['live'])) {
        $urls[] = $w['player']['live'];
    }
    if (isset($w['player']['day'])) {
        $urls[] = $w['player']['day'];
    }
    foreach ($urls as $u) {
        if (preg_match('#/webcams/(\d+)#', $u, $m)) {
            return $m[1];
        }
    }
    foreach ($urls as $u) {
        if (preg_match('/(\d{6,})/', $u, $m)) {
            return $m[1];
        }
    }
    return null;
}
function normalise_cam($w)
{
    $img = null;
    if (isset($w['images']['current']['preview'])) {
        $img = $w['images']['current']['preview'];
    } elseif (isset($w['images']['current']['url'])) {
        $img = $w['images']['current']['url'];
    } elseif (isset($w['images'][0]['preview'])) {
        $img = $w['images'][0]['preview'];
    }
    $cats = array();
    if (isset($w['categories']) && is_array($w['categories'])) {
        foreach ($w['categories'] as $c) {
            $cats[] = isset($c['name']) ? $c['name'] : (isset($c['id']) ? $c['id'] : '');
        }
    }
    $loc = isset($w['location']) ? $w['location'] : array();
    $place = trim(implode(', ', array_filter(array(
        isset($loc['city']) ? $loc['city'] : '',
        isset($loc['region']) ? $loc['region'] : '',
        isset($loc['country']) ? $loc['country'] : '',
    ))));
    $wid = windy_numeric_id($w);
    return array(
        'id' => 'windy-' . ($wid !== null ? $wid : ''),
        'windy_id' => $wid,
        'name' => isset($w['title']) ? $w['title'] : 'Windy webcam',
        'location' => $place,
        'latitude' => isset($loc['latitude']) ? $loc['latitude'] : null,
        'longitude' => isset($loc['longitude']) ? $loc['longitude'] : null,
        'category' => isset($cats[0]) ? $cats[0] : 'windy',
        'categories' => $cats,
        'source' => 'Windy Webcams',
        'type' => 'windy',
        'stillUrl' => $img, // tokenised; expires in 10 min (free tier)
        'player' => isset($w['player']) ? $w['player'] : null,
        'pageUrl' => isset($w['urls']['detail']) ? $w['urls']['detail']
            : ($wid !== null ? 'https://www.windy.com/webcams/' . $wid : null),
    );
}

$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$include = 'location,images,urls,player,categories';

if ($action === 'get') {
    $id = isset($_GET['id']) ? preg_replace('/[^0-9]/', '', $_GET['id']) : '';
    if ($id === '') {
        http_response_code(400);
        echo json_encode(array('error' => 'Missing id.'));
        exit;
    }
    list($data, $code, $err) = windy_get('/webcams/' . $id, array('include' => $include, 'lang' => 'en'));
    if ($err !== null) {
        http_response_code($code === 200 ? 502 : $code);
        echo json_encode(array('error' => $err));
        exit;
    }
    $w = isset($data['result']) ? $data['result'] : $data;
    echo json_encode(array('camera' => normalise_cam($w)));
    exit;
}

if ($action === 'categories' || $action === 'countries' || $action === 'regions' || $action === 'cities') {
    list($data, $code, $err) = windy_get('/' . $action, array('lang' => 'en'));
    if ($err !== null) {
        http_response_code($code === 200 ? 502 : $code);
        echo json_encode(array('error' => $err));
        exit;
    }
    echo json_encode($data);
    exit;
}

if ($action === 'nearby') {
    $lat = isset($_GET['lat']) ? floatval($_GET['lat']) : null;
    $lon = isset($_GET['lon']) ? floatval($_GET['lon']) : null;
    $radius = isset($_GET['radius']) ? min(250, intval($_GET['radius'])) : 50;
    if ($lat === null || $lon === null) {
        http_response_code(400);
        echo json_encode(array('error' => 'Missing lat/lon.'));
        exit;
    }
    $params = array(
        'nearby' => $lat . ',' . $lon . ',' . $radius,
        'limit' => isset($_GET['limit']) ? min(50, intval($_GET['limit'])) : 20,
        'offset' => isset($_GET['offset']) ? intval($_GET['offset']) : 0,
        'include' => $include, 'lang' => 'en',
    );
    list($data, $code, $err) = windy_get('/webcams', $params);
    if ($err !== null) {
        http_response_code($code === 200 ? 502 : $code);
        echo json_encode(array('error' => $err));
        exit;
    }
    $items = isset($data['result']['webcams']) ? $data['result']['webcams']
        : (isset($data['webcams']) ? $data['webcams'] : array());
    echo json_encode(array('cameras' => array_map('normalise_cam', $items)));
    exit;
}

// default: list
$params = array(
    'limit' => isset($_GET['limit']) ? min(50, intval($_GET['limit'])) : 20,
    'offset' => isset($_GET['offset']) ? intval($_GET['offset']) : 0,
    'include' => $include, 'lang' => 'en',
);
if (!empty($_GET['categories'])) {
    $params['categories'] = $_GET['categories'];
    $params['categoryOperation'] = isset($_GET['categoryOperation']) ? $_GET['categoryOperation'] : 'or';
}
if (!empty($_GET['country'])) {
    $params['country'] = $_GET['country'];
}
if (!empty($_GET['continent'])) {
    $params['continent'] = $_GET['continent'];
}
list($data, $code, $err) = windy_get('/webcams', $params);
if ($err !== null) {
    http_response_code($code === 200 ? 502 : $code);
    echo json_encode(array('error' => $err));
    exit;
}
$items = isset($data['result']['webcams']) ? $data['result']['webcams']
    : (isset($data['webcams']) ? $data['webcams'] : array());
$total = isset($data['result']['total']) ? $data['result']['total'] : null;
echo json_encode(array('cameras' => array_map('normalise_cam', $items), 'total' => $total));
