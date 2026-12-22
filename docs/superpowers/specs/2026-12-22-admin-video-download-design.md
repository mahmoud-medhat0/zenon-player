# Admin video download — design

Date: 2026-12-22
Status: design approved in conversation; this document writes it down.

## Intent

Let a platform admin download any tenant's video as an MP4 file from the admin
panel (`/admin`). The user did not say what the files are for. The design
assumes the admin needs a copy of a customer's video, for example as a backup
or because the customer asked for the file.

## What exists today (constraints)

- The admin panel has Users, Tenants and Plans pages. It has no list of
  videos. The tenant detail modal only shows `videos_count`.
- Production runs `VIDEO_PROCESSOR=bunny`. After `UploadToBunny` sends the
  file, it deletes the local MP4.
- The Bunny library has `KeepOriginalFiles=false` and
  `EnableMP4Fallback=false`. None of the 876 Bunny videos has an original or an
  MP4 rendition (`/original` and `/play_720p.mp4` return 404). All that exists
  is HLS: `playlist.m3u8`, then `{res}/video.m3u8`, then `{res}/videoN.ts`.
- The pull zone blocks requests without an allowed Referer (403). If the
  request sends `Referer: {APP_URL}/`, Bunny serves the master playlist
  (signed), the variant playlists and the `.ts` segments (signed or not).
- The master playlist lists its variants in no particular order (360p, 480p,
  720p, 240p...). The code has to pick the highest one itself.
- Some videos that Bunny marks as finished return 404 even for
  `playlist.m3u8`. Preparing those must fail cleanly.
- `QUEUE_CONNECTION=database` and `CACHE_STORE=database`. The scheduler already
  runs (`bunny:sync`, `bunny:sync-bandwidth`).
- `pbmedia/laravel-ffmpeg` is in composer, but nobody has checked that an
  `ffmpeg` binary exists on the production server.
- Videos made by the local processor keep their original at
  `storage/app/private/videos/{tenant_id}/{video_id}.mp4`.

## Goals

- From a tenant's detail view in `/admin`, the admin sees that tenant's videos
  and can download any ready video as an MP4.
- This works for the existing Bunny videos now, without changing Bunny
  settings or re-encoding.
- The file is the highest-quality rendition Bunny has for that video, with
  the video's title as its file name.

## Non-goals

- Self-service download for tenants from their Library page.
- A quality picker.
- Original-quality files. Bunny does not keep them, so they cannot be
  recovered.
- Changing Bunny library settings. Keeping originals for future uploads is a
  separate decision.
- Cloudflare Stream videos. The button is disabled for them.
- Bulk or zip download of every video a tenant has.

## Anti-goals (failure even if it "works")

- A non-admin can reach a prepared file, or the browser receives a Bunny URL
  it could share.
- Prepared files pile up and fill the server disk.
- A web request stays blocked for minutes while a video is remuxed.

## Approaches

1. **Remux HLS to MP4 on our server in a queued job. (Picked)** FFmpeg reads
   the top HLS variant from Bunny and copies the streams into an MP4 without
   re-encoding. This works for all 876 existing videos today, at the best
   quality available (up to 1080p), with no Bunny changes. Costs: temporary
   disk space for 24h, one full CDN read per prepare, and it needs ffmpeg and
   a queue worker in production.
2. **Turn on Bunny MP4 fallback and link to `play_720p.mp4`.** No server work.
   But the files are capped at 720p, it only applies to new uploads unless all
   876 videos are re-encoded, and it adds Bunny storage.
3. **Remux on the fly while streaming to the browser.** Needs no disk. But a
   PHP request stays open for minutes and dies on timeouts. The response has
   no Content-Length, so the download has no progress bar and cannot resume.

The user approved approach 1.

## Design

### Admin UI (`resources/js/pages/admin/Tenants.tsx`, tenant detail modal)

- A new "Videos" section in the tenant detail modal. Each row shows title,
  duration, size, date, status and a download button. The list has 10 rows
  per page and a search box, and it is loaded from the new endpoint below.
- Button states:
  - **تحميل / Download** (idle). Clicking it calls `POST .../download`.
  - **جاري التجهيز… / Preparing…** with a spinner. While in this state the
    page polls `GET .../download` every 5 seconds.
  - When the state becomes `ready`, the browser starts the download by
    navigating to the web file route. The button goes back to "Download".
    Clicking it again while the file is cached downloads right away.
  - **failed**: an error toast, and the button reads "Retry".
- The button is disabled for videos that are not `ready`, and for Cloudflare
  videos, which get a tooltip saying download isn't supported.
- Both `ar` and `en` get new i18n keys under `admin.tenants.videoList.*`.
  `admin.tenants.videos` already exists as a plain string, so the new keys
  can't nest under it.

### API (`auth:sanctum` + `admin`, in `routes/api/admin.php`)

- `GET /api/admin/tenants/{id}/videos?page=&search=` returns
  `{ videos: [...], pagination }`. Each video has `id`, `title`, `status`,
  `duration_seconds`, `size_bytes`, `created_at`,
  `source` (`bunny`|`local`|`cloudflare`), `can_download` (bool) and
  `download: { status: none|preparing|ready|failed, error? }`.
- Every admin query on `Video` must call `withoutGlobalScope('tenant')`. The
  `BelongsToTenant` scope filters by the logged-in user's tenant, and the admin
  belongs to a different tenant from the videos.
- `POST /api/admin/videos/{id}/download` is idempotent:
  - If a file is ready, it returns `200 { status: 'ready', url }`.
  - If a prepare is already running, it returns `202 { status: 'preparing' }`.
  - Otherwise it dispatches the job and returns `202 { status: 'preparing' }`.
  - For a video that is not ready, or a Cloudflare video, it returns `422`.
- `GET /api/admin/videos/{id}/download` returns the current state, for
  polling.

### File route (web session, `auth` + `admin`, in `routes/web/admin.php`)

- `GET /admin/videos/{id}/download/file` streams the prepared file with
  `response()->download()`, which also covers UTF-8 file names. The file is
  named after the video title, keeping Arabic letters, with the characters
  `/\:*?"<>|` and control characters removed and `.mp4` added. If nothing is
  left of the title, the name falls back to `video-{id}.mp4`. If no file is
  ready, the route returns 404.
- This is a web route, not an API route. The browser reaches it by
  navigating, so the session cookie authenticates the request.

### Backend

- **`App\Services\VideoDownloadService`** owns the state and the paths.
  - It keeps the state in cache under `video_download:{video_id}` for 24h, as
    `{ status, started_at, prepared_at, error }`.
  - Prepared files go to `storage/app/private/downloads/{video_id}.mp4`. The
    job writes to `{video_id}.mp4.part` and renames it when it finishes.
  - A **local-processor** video whose original MP4 exists is always `ready`
    and is served from the original path. No job runs for it.
  - A cached `ready` state whose file is missing counts as `none`. So does a
    `preparing` state older than 2h, which means the worker died. In both
    cases the admin can start again.
- **`App\Jobs\PrepareVideoDownload`** implements `ShouldQueue` and
  `ShouldBeUnique` keyed by video id, with `tries = 1` and `timeout = 3600`.
  1. Fetch `bunnySignedUrl('playlist.m3u8')` with
     `Referer: {APP_URL}/`.
  2. Parse the `#EXT-X-STREAM-INF` lines and pick the variant with the highest
     `BANDWIDTH`. If two tie, the higher `RESOLUTION` height wins.
  3. Run ffmpeg through Laravel's `Process` facade:
     `ffmpeg -nostdin -y -headers "Referer: {APP_URL}/\r\n" -i {variant URL}
     -c copy -bsf:a aac_adtstoasc -movflags +faststart {part file}`.
     The binary is `config('laravel-ffmpeg.ffmpeg.binaries', 'ffmpeg')`.
  4. On success, rename the part file to the final name and set the state to
     `ready`. On any failure (playlist 404, ffmpeg exits non-zero, timeout),
     delete the part file, set the state to `failed` with a short error, and
     log the details.
  - The job takes the video id, not the model. The tenant scope would hide
    the model when a sync queue restores it under an admin session.
  - There is no `failed()` hook. The database queue's `retry_after` is 90s,
    so a long remux can get reserved a second time. With `tries = 1`, that
    second reservation only calls `failed()`, and the hook must not mark the
    state failed or delete the part file while the first run is still
    writing. All cleanup happens inside `handle()`.
  - The Bunny part (fetch the playlist, pick the variant, run ffmpeg) lives in
    `App\Services\BunnyHlsRemuxer`, so it can be smoke-tested against real
    Bunny without a database.
- **`downloads:prune`** runs hourly from `routes/console.php`. It deletes
  prepared files older than 24h and part files older than 3h.

### Access

- Both admin roles can download: the `admin` middleware lets in `admin` and
  `super_admin`, the same as viewing tenants. Regular users get 403 on every
  endpoint and on the file route.

## Known side effects

- Every prepare reads the whole top rendition from the Bunny CDN once. The
  read shows up in Bunny's CDN logs under the video's guid, so
  `BunnyBandwidthSyncService` counts it in that tenant's monthly bandwidth,
  like one full view at top quality. This version doesn't exclude it. The
  user accepted this on 2026-12-22.
- Each prepared file takes disk space equal to the top rendition's size, and
  stays for 24h.

## Deployment requirements

The user confirmed on 2026-12-22 that production already has ffmpeg and a
running queue worker.

- `ffmpeg` must be installed on the production server and reachable on PATH,
  or at the path set in `FFMPEG_BINARIES`.
- A queue worker must be running for the database queue
  (`php artisan queue:work`), as the Vimeo import already needs.
- The scheduler is already running. It will also run `downloads:prune`.

## Tests

- Feature tests for the endpoints:
  - Regular users get 403. Admins get 200 or 202.
  - The listing is scoped to the tenant.
  - The state goes from none to preparing to ready, and to failed.
  - The local-original shortcut works.
  - A not-ready or Cloudflare video gets 422.
  - The file route serves the file with an attachment disposition and the
    title-based name, and returns 404 when the file isn't ready.
- Job tests with `Http::fake` and `Process::fake`:
  - It picks the highest variant from an unordered master playlist.
  - The ffmpeg arguments include the Referer header.
  - On success the part file is renamed.
  - A playlist 404 and an ffmpeg failure both leave the state `failed` with no
    leftover files.
- A prune command test with files of different ages.

## Left to the builder

- The exact layout of the videos section in the modal. Widening the modal is
  fine if it gets cramped.
- The i18n key names, the polling interval (about 5s), and the details of
  file-name cleanup beyond the rules above.
