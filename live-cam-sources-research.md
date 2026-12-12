# Live public webcams: how many can we realistically get?

Research date: 2026-12-12. Goal: size the supply of public live cameras for a
"world live cams + ask the LLM" app. Baseline today: our own curated list is
**12 cameras**, all YouTube live streams
(`~/workspace/webcam-explorer/server/data/cams.json`).

## The headline number

There are **tens of thousands** of public live cameras we could list, but the
number depends heavily on what counts as a "camera":

| Source | Cameras | What it is | Access | Still snapshot? |
|---|---|---|---|---|
| **Windy Webcams API** | ~65,000–67,000 | Largest webcam repository; scenic/tourist/weather cams worldwide | Free API key; Pro €9,990/yr | **Yes** — tokenised still image per cam, plus timelapse player embed |
| **WorldEye (aggregator)** | 86,114 (Dec 9, 2026 snapshot) | Index of public feeds from 269 networks (DOTs, river agencies, cities) | Free to browse; **no public API found** | Mostly stills/video via source |
| **Argos Atlas (aggregator)** | 200,000+ claimed, ~25,000 with video | Map of public cameras + flights/ships | Free to browse; **no public API found** | Mixed |
| **US DOT / 511 traffic cams** | ~45,000–50,000 (US only) | State DOT + 511 road cameras | Public, per-state APIs/portals, mostly free | **Yes** — still images, refreshed every few minutes |
| **EarthCam** | ~4,500 points on its map (Oct 2026 count); "several thousand" per its CEO | Own network of landmark cams | No public API; embeds via YouTube for some cams | Video + snapshots on its site |
| **SkylineWebcams** | 3,323 camera pages | Travel directory, strong in Italy/tourist spots | No public API; Premium $9.99/yr unlocks map/search | Video (many are YouTube embeds) |
| **explore.org** | 200+ live nature cams (~88 live at a check) | Wildlife cams (bears, eagles, aurora) | Free to watch; no public API; also on YouTube | Video |
| **USGS volcano cams** | 41 listed (Volcano Hazards Program) | Volcano monitoring stills/video | Public, free | **Yes** — stills, some live video |
| **NPS webcams** | 212 webcams at 60 park units | National Park Service | Public, free | Mostly stills, some live video |
| **YouTube live streams** | Unbounded in principle; discovery is the bottleneck | Any live stream | Data API v3, free quota 10,000 units/day; `search.list` capped at 100 calls/day | Thumbnails (often stale) + video |

Sources: Windy API docs (api.windy.com/webcams/docs, api.windy.com/webcams/pricing);
WorldEye live-camera index (worldeye.app/live-camera-index, Dec 9, 2026) and camera
sources page (worldeye.app/camera-sources); Argos Atlas comparisons
(argosatlas.com, Oct–Nov 2026); livetrafficcam.com traffic-camera statistics
(Dec 12, 2026: 24,098 verified DOT cams in 21 states); RoadSigns.com (Oct 2026:
45,000+ US traffic cameras); Road511 (Aug 2026: 50,493 live cameras, 59
jurisdictions); USGS webcams page (usgs.gov, 41 items); whentovisitparks.com
(Dec 10, 2026: 212 NPS webcams); explore.org via argosatlas.com (Nov 28, 2026).

## Source-by-source detail

### 1. Windy Webcams API — the clear #1 source
- **Count:** ~65,000 cameras worldwide (Windy calls it "the largest repository
  of webcams worldwide"; third-party checks put it at 65k–67k+).
- **Free tier:** free API key at api.windy.com. Limits: image size limited,
  image URLs valid **10–15 minutes** (docs say 10 min; pricing page says 15),
  listing offset capped at **1,000**. Attribution required.
- **Professional tier:** €9,990/year — full-size images, 24-hour image URLs,
  offsets to 10,000, and a "list all webcams" single-call export.
- **What you get per cam:** location, category, country, preview still image,
  timelapse player embed. Stills are fetched fresh per page load — this is
  exactly the "current frame" the ask-the-LLM feature needs, with no
  downloading involved.
- **Catch:** the 1,000-offset cap means the free tier cannot enumerate all
  65k by simple pagination. Workaround used by others: bounding-box queries
  with adaptive quadrant splitting (fetch per region, split dense regions).
  Realistic free-tier yield: a few thousand curated cameras, or a seeded
  index built region-by-region over time.
- **Terms:** link images to windy.com or embed their timelapse player; images
  are tokenised and expire, so re-request per page load. This is the
  intended, authorised use — no scraping grey area.

### 2. YouTube live streams — huge, but discovery is the bottleneck
- **Discovery via Data API v3:** `search.list` with `eventType=live` finds
  live streams, but costs **100 quota per call** and the default quota is
  **100 search calls/day** — so at most ~100 search queries/day (each returns
  up to 50 results). `videos.list` / `channels.list` cost 1 unit each from
  the 10,000-unit daily pool, so checking known channels is cheap; broad
  discovery is expensive.
- **Practical approach:** curate by channel, not by search. Known webcam
  channels (EarthCam, SkylineWebcams, explore.org, NPS, city/tourism boards)
  publish their live streams on a schedule; polling their uploads/playlists
  costs ~1 unit per call. A few hundred to a few thousand live webcam streams
  is realistic this way; tens of thousands is not, without a quota increase
  from Google (requires a compliance audit).
- **Frame problem (already hit in the prototype):** `i.ytimg.com` thumbnails
  are often hours stale. A genuinely current frame needs the live HLS/DASH
  stream itself — see §6.

### 3. EarthCam / SkylineWebcams / WorldCam / Angelcam
- **EarthCam:** no published total; its map showed **4,531 points** (Oct 2026
  count by Argos Atlas). No public API. Some cams are shared as YouTube live
  streams with embedding enabled — those are usable via YouTube. Its app
  subscription is $4.99/yr for hundreds of streams; the site itself is free
  to watch. Best used as a *source of YouTube channel IDs*, not as an API.
- **SkylineWebcams:** **3,323 camera pages**, ~half (1,532) are other sites'
  YouTube streams. No public API; interactive map/search are Premium
  ($9.99/yr). Same approach: harvest the YouTube IDs.
- **WorldCam:** directory/map/search, operating since 2004, free to browse,
  no API, no published count.
- **Angelcam:** cloud camera platform, not a directory. Its Public Camera API
  exists but is **partner-only** (contact support for access); the main API is
  for your own cameras. Not a source of cameras for us.

### 4. Government / public sources (the cleanest, most reliable stills)
- **US DOT / 511 traffic cameras:** **45,000–50,000+** in the US alone
  (RoadSigns.com counted 43,835 on official maps of 44 states + DC, Oct 2026;
  livetrafficcam.com verified 24,098 in 21 states; Road511's API reports
  50,493 live cameras across 59 US/Canadian jurisdictions). Almost all serve
  **still JPEG snapshots** refreshed every few minutes — perfect for
  ask-the-LLM, and explicitly public. Per-state 511 APIs/portals (free).
  Downside: roads are visually boring; great for "what's the weather/traffic
  like" but not for scenic browsing.
- **FAA aviation weather cameras:** ~1,177 more (counted separately).
- **USGS volcano webcams:** **41** listed; stills + some live video, public
  domain (US federal work).
- **National Park Service:** **212 webcams at 60 park units** (Dec 10, 2026);
  mostly stills, a few live video (Old Faithful etc.), public domain.
- **explore.org:** **200+** nature cams, ~88 live at a spot check; free to
  watch, also on YouTube. Great "wow" cameras (bears, eagles, aurora).
- **International equivalents:** GeoNet (NZ volcano cams), Japan river
  network river.go.jp (**10,012 cameras** — the single largest publisher in
  WorldEye's index), Iceland road/weather cams, etc. Mostly stills.
- **Voyaggora's** curated list (Dec 12, 2026) shows the pattern: 110 of 126
  official still-image cameras passed a freshness test, median newest file
  **2 minutes old** — government stills are genuinely current.

### 5. Aggregators / open datasets
- **WorldEye:** 86,114 cameras (Dec 9, 2026), 114 countries, 269 source
  networks, with a downloadable dataset and per-country/per-publisher tables.
  Free to browse, but **no public API** — the index is a reference, not a
  feed. Could be used to *discover* source networks, then go to the sources.
- **Argos Atlas:** 200,000+ cameras claimed, ~25,000 with video. Same story:
  a map to browse, no public API found.
- **OpenStreetMap webcam tags:** small (hundreds to low thousands of tagged
  `man_made=surveillance`/`webcam` nodes, many not public-facing). Not a
  serious source.
- **OpenWebcamDB:** ~2,052 curated cameras; free tier 50 requests/day.
- **Insecam: EXCLUDED.** It lists unsecured private cameras (people's home
  security cams). Using it would be an ethics and legality problem — do not
  touch it.

## 6. Getting a genuinely current frame (the thumbnail problem)

What we learned in the prototype: YouTube thumbnails can be hours stale.
Options, in order of cleanliness:

1. **Use sources that serve stills natively (best).** Windy image URLs,
   DOT/511/NPS/USGS still JPEGs — these are the publisher's own current
   image, fetched with a plain HTTP GET. No ToS issue, no extra tooling,
   freshness measured in minutes.
2. **yt-dlp + ffmpeg (works, grey area).** `yt-dlp -g <url>` resolves the
   live HLS/DASH stream URL; pipe it to ffmpeg and grab one frame
   (`ffmpeg -i <stream> -frames:v 1 out.jpg`). This gives a true live frame
   in seconds. Downsides: YouTube's ToS forbids downloading/accessing content
   except as expressly authorised or with written permission, and its API terms
   forbid using the API to facilitate downloading. Enforcement is aimed at
   tool operators and re-uploaders, but running it at scale from a datacentre
   IP also hits throttling, bot-checks, and "proof-of-origin token" gating;
   yt-dlp breaks regularly when YouTube changes its player. Fine for a
   prototype; risky as the production backbone.
3. **Browser-side capture (limited).** Playing the YouTube embed in the user's
   browser and screenshotting it works for a human, but the video element is
   cross-origin-tainted, so JavaScript cannot read the pixels to send to a
   model. Not viable for an automated "ask" flow.
4. **HLS segment fetch (same grey area as #2).** Fetching the latest .ts
   segment from the stream playlist directly is the same thing yt-dlp does,
   just hand-rolled — same ToS position, more maintenance.

**Recommendation:** build on still-image sources (#1) for the frame the LLM
sees; keep YouTube embeds for *watching*, and use YouTube thumbnails only as
a fallback with a "frame may be stale" label.

## Realistic totals

- **Scenic/tourist/nature (the fun ones):** Windy ~65,000 listed, of which a
  free-tier app can practically index **a few thousand curated** (or all of
  them with the €9,990 Pro export). Plus ~500–1,000 from YouTube channels,
  explore.org (200+), USGS (41), NPS (212).
- **Traffic/road (boring but vast and reliable):** ~45,000–50,000 in the US
  alone, ~10,000 in Japan's river network.
- **Honest headline for the app:** "tens of thousands of public cameras"
  is true if traffic cams count; **"thousands of scenic live cameras"** is
  the honest claim for the browsing experience people actually want. A
  sensible v1 catalogue: **~1,000–2,000 curated scenic/nature/city cameras**
  (Windy + YouTube + explore.org + USGS/NPS), with traffic cams as an
  optional later layer.

## Terms-of-service / legal notes

- **YouTube ToS:** downloading or accessing content other than as expressly
  authorised (or with YouTube's + rights-holder's written permission) is
  prohibited; automated access/scraping is also restricted. yt-dlp frame
  grabs sit outside the ToS. Embedding via the official player and using the
  Data API are the authorised routes.
- **Windy:** free tier requires attribution and linking/embedding; image
  tokens expire — re-request per load, don't hotlink-and-cache.
- **Government sources (USGS, NPS, DOTs, FAA):** US federal work is public
  domain; state 511 feeds are published for public use. Attribute the
  source. These are the safest feeds to build on.
- **EarthCam/SkylineWebcams:** their content is proprietary; use only their
  YouTube streams (embed/authorised) or link out — don't re-host their
  streams or frames.
- **Insecam: excluded** — unsecured private cameras, not public webcams.
- **Privacy:** stick to cameras whose operators publish them for public
  viewing. A camera pointed at a public place by its owner is fine; a camera
  that happens to be reachable is not the same thing.

## Recommendation (best 2–3 sources to build on)

1. **Windy Webcams API (primary).** The only source that gives, in one free
   API: a huge directory (65k), search/filter by place/category, and fresh
   still images per camera. Build the catalogue and the "ask" frame pipeline
   on this. Get a free key, seed a curated index region-by-region (bounding
   boxes) to work around the 1,000-offset cap.
2. **YouTube live streams (secondary, for watching + famous cams).** Curate
   by channel (EarthCam, SkylineWebcams, explore.org, NPS, city boards).
   Use the official embed for viewing and the Data API (1 unit/call) for
   liveness checks. Don't rely on thumbnails for the LLM frame — use Windy
   stills or the cam's own still where available.
3. **Government stills (quality + reliability layer).** USGS volcano cams,
   NPS (212), explore.org (200+), and a small set of DOT/511 cams for
   weather/traffic questions. All free, public-domain or public-use, with
   genuinely fresh stills. These are also the best demo cameras: volcanoes,
   bears, Old Faithful.
