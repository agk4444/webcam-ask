# Ask a Cam — v1

Browse live cameras around the world, pick one, ask a question in plain
English — a vision model looks at its current frame and answers.

## Run it (local only)

```bash
cd ~/workspace/webcam-ask
~/workspace/tools/phpbin/php -S 127.0.0.1:8899
# open http://127.0.0.1:8899/
```

No model key to configure: `ask.php` calls the model through
`~/workspace/custom-connectors/custom.openrouter/bin/or_chat.py`, which
attaches the registered `custom.openrouter` credential at request time.
Nothing is deployed anywhere; nothing is scheduled.

## Deploy to the box (webcams.socialnews.xyz)

The app is plain PHP — clone it into the
subdomain docroot (Plesk docroots are never empty, so clone to a temp
dir and move it in):

```bash
cd /var/www/vhosts/socialnews.xyz/webcams.socialnews.xyz
git clone https://github.com/agk4444/webcam-ask.git tmp && mv tmp/.git . && mv tmp/* . && mv tmp/.htaccess . && mv tmp/.gitignore . && rmdir tmp
```

`ask.php` picks its model path automatically: on this machine it uses
the `or_chat.py` helper; on the box (no helper present) it calls
OpenRouter directly, with the key resolved the palm/tharoor way — env
`OPENROUTER_API_KEY`, then `config.php` next to `ask.php`, then the
WordPress option `wprag_openrouter_key`. Nothing to configure if that
option is already set. `.htaccess` turns ModPagespeed off (the box's
ModPagespeed can otherwise serve an empty page).

Box checks before first use:

```bash
which ffmpeg yt-dlp   # yt-dlp is already on the box; ffmpeg decides
                      # whether live-frame grabs work — without it the
                      # YouTube cams fall back to thumbnails, the rest
                      # of the app is unaffected
```

Windy (65,000 cameras) is live since Dec 17, 2026: the free key is in
`windy-config.php` on the box, and the page has a Windy browser
(category search, player, Ask). The 63 built-in cameras work without
it.

## Cameras in v1 — 27 verified

| Source | Count | Frame type |
|---|---|---|
| NPS Air Resources Division (national parks) | 13 | Fresh still, ~15 min refresh |
| YouTube — EarthCam / FOX 5 / Ozolio / USGS | 7 | Live-frame grab or thumbnail |
| explore.org (wildlife / oceans) | 7 | Live-frame grab or thumbnail |
| **Total** | **27** | |

- **National parks (13):** Acadia, Yosemite, Olympic, Mount Rainier,
  Sequoia & Kings Canyon, Shenandoah, Joshua Tree, Great Smoky
  Mountains, Point Reyes, Hawaii Volcanoes, Mammoth Cave, North
  Cascades, Denali. Still JPEGs at
  `nps.gov/featurecontent/ard/webcams/images/{code}large.jpg`, verified
  returning 200 with a `Last-Modified` minutes old (e.g. Acadia 4 min
  old at test time). The page shows the frame's age.
- **YouTube (7):** Waikiki Beach, Times Square, Times Square North 4K,
  NYC Live Cam, Kilauea Summit, Kilauea V3, Anan Bear Cam.
- **explore.org (7):** Decorah Eagles, Tau Waterhole, Tembe Elephant
  Park, Stony Point Penguin Colony, Manatee Cam (above water), OrcaLab,
  Shark Lagoon. Video IDs verified against explore.org's live omega API
  (`omega.explore.org/api/get_livecam_info.json`) — the README table in
  the reverse-engineering repo is stale for several (Tembe, Stony Point,
  Manatee, West End), so the API is the source of truth.

## How the frame is fetched (freshness first)

`lib.php` `fetch_frame()` tries, in order:

1. **`still`** — the camera's own still JPEG (NPS). Freshness from the
   `Last-Modified` header, shown in the UI as "captured X minutes ago".
2. **`liveframe`** — a frame grabbed seconds ago from the YouTube live
   stream with `bin/yt-dlp` + `ffmpeg`. Works when the stream is
   actually live under that video ID right now. Verified working for
   Waikiki, Decorah Eagles and Tau Waterhole in testing.
3. **`thumbnail`** — the YouTube thumbnail (`i.ytimg.com`). A recent
   still, NOT a guaranteed live frame — it can lag by minutes or be a
   fixed poster. The UI and the answer both label it as such.

Every answer says which kind of frame it came from, so a thumbnail
answer is never presented as "live". Model: `qwen/qwen4-35b-a3b`
primary, `openrouter/free` backup, `reasoning: {enabled: false}`
(Qwen reasoning models return empty content otherwise — same trap as
palm.php). Cost measured in testing: ~$0.00004–0.00006 per question
(about 0.005¢).

## Files

- `index.html` — two tabs at the top (Built-in cameras / Windy
  Webcams) + camera detail: live YouTube player for video cams
  (official embed, autoplay muted) and an HLS player (hls.js, native
  on Safari) for traffic video cams, the frame the model answers about
  underneath it, auto-refreshing stills on their refresh schedule, Ask
  box, watch links — the Windy Webcams browser (category + address
  search, paging, player/still detail, Ask) lives on the Windy tab
- `cams.json` — the 63 cameras
- `lib.php` — shared frame fetching (still / liveframe / thumbnail /
  windy), plus `hls_frame()` — one ffmpeg frame grab from an HLS stream for
  type "video" cams — plus `windy_get_cam()` — resolves `windy-<id>`
  live from the Windy API for Ask/frame
- `frame.php` — serves the current frame as JPEG with
  `X-Frame-Source` / `X-Frame-Age-Minutes` headers
- `ask.php` — vision Q&A endpoint
- `windy.php` + `windy-config.php (copy from windy-config.example.php)` — Windy Webcams API v3 integration
  (needs a key; see below)
- `bin/yt-dlp` — standalone yt-dlp binary used for live-frame grabs (not committed to the repo; on the box it is already installed, so no download is needed there — point `YT_DLP` at the box binary if it is not on PATH)
- `live-cam-sources-research.md` — the source research behind v1

## Live video traffic cams (Dec 17, 2026)

25 of the traffic cams play live HLS video in the detail view
(`type: "video"`, `streamUrl` = the `.m3u8`, hls.js 1.6.10 from CDN,
native HLS on Safari). `ask.php`/`frame.php` get their frame from the
same stream with one ffmpeg grab (`hls_frame()` in `lib.php`).

- **West Virginia WV511 — 14 cams** (Charleston I-64/I-77, Turnpike,
  New River Gorge Bridge, I-81 Martinsburg, Huntington, Clarksburg,
  plus I-81 King St, I-79 Braxton, I-64 Dunbar, I-77 miles 66 and
  130). Unauthenticated HLS at
  `vtc1.roadsummary.com/rtplive/CAM###/playlist.m3u8`; the inventory
  (132 cams, all flagged streaming) comes from the public
  `wv511.org/wsvc/gmap.asmx/buildCamerasJSONjs` endpoint. Caveat: the
  flag lies — several inventory cams' playlists fail (camera hardware
  offline), so every cam added here was verified live twice over, and
  frame grabs were tested with ffmpeg. Re-check before adding more.
  Of the 132 probed Dec 17, 38 playlists were live; the rest (incl.
  CAM130 East River Mountain Tunnel, CAM092 I-79/I-68, CAM041 I-77
  Beckley) still return 204/empty playlists.
- **Caltrans — 11 cams with video** (Bay Bridge east/west, I-280/US-101,
  I-10 Santa Monica, I-405 Long Beach, plus I-5 at Hwy 50 and I-80 at
  Truxel in Sacramento, I-10 at I-15 Ontario, I-15 at SR-91 Corona,
  I-5 at SR-55 Tustin, I-580 at Flynn Rd over Altamont Pass). Streams
  from the public per-district `cctv/cctvStatusDXX.json`
  (`imageData.streamingVideoURL`, `wzmedia.dot.ca.gov` — note the
  `/cctv/` path segment; the bare `cctvStatusDXX.json` 500s). Their
  `stillUrl` stays as the fallback when a frame grab fails. US-101
  downtown LA stays a still: its stream (`CCTV-595`) returned an
  empty playlist on two checks.
- **Traffic stills — 11 cams:** Oregon TripCheck 6 (I-5 Portland
  Naito + Interstate Bridge, I-84 Multnomah Falls + Hood River, I-5
  Salem Exit 258, I-5 Medford Barnett Rd — inventory at
  `tripcheck.com/Scripts/map/data/cctvinventory.js`, images at
  `tripcheck.com/RoadCams/cams/<filename>`) and WSDOT 4 (I-5 Mercer +
  Roanoke Seattle, I-5 Pacific Ave Tacoma, I-405 at I-90 Factoria
  Bellevue — inventory at the public
  `wsdot.wa.gov/Traffic/api/HighwayCameras/rss.aspx`, images at
  `images.wsdot.wa.gov/<region>/<route>vc<milepost>.jpg`).
- **Not video:** Oregon TripCheck's TrafficLand URLs return 5-second
  refresh PNG stills, not HLS (tokens in `TrafficVideo.js` are stable
  across re-downloads, but the endpoint is a still). Florida FL511
  video needs a per-session secure-token exchange
  (`/Camera/GetVideoUrl` → POST to `divas.cloud`) — no static stream
  URL exists, so it cannot go in `cams.json` as-is; that would need a
  server-side token flow and is not built.

## Windy Webcams — 65,000 more cameras (needs a free key)

The Windy browser lives on the page: pick a category or search by
address, page through results with More, click a camera for its live
player (when the player URL is an embed) or still image, and Ask
about it like any other camera. The v3 list endpoint has no text
search, so category filtering is by category; address search
geocodes the address server-side via Nominatim
(`windy.php?action=geocode`, needs no Windy key) and then searches
the nearby endpoint, with each card showing its distance from the
searched address. The address box autocompletes as you type
(debounced, min 3 characters): up to 5 suggestions appear under
the input — click one (or arrow down + Enter) to search near that
place immediately. To enable it:

1. Create a free account at https://api.windy.com and generate a
   **Webcams API key** at https://api.windy.com/keys.
2. Paste the key into `windy-config.php (copy from windy-config.example.php)` (`WINDY_API_KEY`), or set the
   `WINDY_API_KEY` environment variable.
3. Reload the app — the Windy section will report the connection and
   offer the category search, and `windy.php` serves:
   - `?action=list&categories=beach&limit=20&offset=0` — list/search
   - `?action=get&id=<webcamId>` — one webcam
   - `?action=nearby&lat=..&lon=..&radius=50` — cameras near a place
   - `?action=geocode&q=<address>[&limit=5]` — Nominatim lookup,
     returns `{lat, lon, display_name}` (limit defaults to 1);
     with limit>1 returns `{results: [{lat, lon, display_name},
     ...]}` for the autocomplete dropdown. No Windy key needed,
     404 when nothing matches
   - `?action=categories|country|regions|cities` — reference data

Ask works for Windy cams too: `lib.php` resolves ids starting with
`windy-` live from the API (`windy_get_cam()`), fetches the tokenised
still immediately, and runs the same Ask flow. The frame is labelled
`windy` with age unknown — never 0. Without a key, `windy.php`
answers 501 and the section shows the not-enabled message instead
of the browser.

Notes: the v3 API authenticates with the `x-windy-api-key` header.
Image URLs are tokenised and expire after **10 minutes on the free
tier** — re-request on every page load, never cache them. The free
tier caps listing offset at 1,000, so enumerate by region/bounding
box rather than paging the whole 65k catalogue. Attribution to
windy.com is required. Tested against the live API Dec 17, 2026
(categories + list return real data; the list endpoint returns no
numeric `id` field — the id is taken from the record's detail/player
URLs, see `windy_numeric_id()` in `windy.php`). Response fields are
parsed defensively, and API errors are returned verbatim.

## Known caveats

- **YouTube thumbnails go stale.** The Times Square thumbnail showed
  night at 11:20 AM EST in one test; the answer correctly described
  the frame, not the present moment. That's why every answer labels
  its frame source.
- **yt-dlp live-frame is flaky.** It worked for 3 of 8 YouTube streams
  tested; the others fail with "live stream recording is not
  available" (YouTube rotates live-stream IDs, and googlevideo
  sometimes 403s the frame fetch). The thumbnail fallback covers
  those cases. yt-dlp grabs also sit outside YouTube's ToS — fine for
  this prototype, not the production backbone; still-image sources are.
- **USGS direct stills are blocked from this VM.** Both
  `volcview.wr.usgs.gov` and `volcanoes.usgs.gov` return 403 here
  (WAF blocks the datacentre IP), so Kilauea is in v1 via YouTube
  only. Worth retrying from the user's box later — the still URLs
  (`.../ashcam-api/images/webcams/<cam>/current.jpg`) are documented
  in the research file.
- **NPS cams can drop without warning.** Grand Canyon's ARD still
  returned 200 at 16:11 and 404 five minutes later; it was dropped
  from v1. The app reports "still unavailable" for a dead cam rather
  than showing a stale image.
- **explore.org video IDs rotate.** Always verify against the omega
  API, not the reverse-engineered README table — 4 of the IDs in the
  table were stale. Bear cams are seasonal (Brooks Falls shut down
  for the winter on Nov 20).
- **Day/night is the model's weak spot.** One of two Times Square
  answers got it wrong in the earlier prototype; asking directly
  ("Is it day or night?") got it right.
