# Library video download, prepare progress, and the "stuck on preparing" report — design

Date: 2026-12-23
Status: the user approved the Library design ("ماشي اعمل ده") and asked for a
progress percentage in the same message. This document writes both down,
along with the decisions I made.
Builds on: `2026-12-22-admin-video-download-design.md`.

## Intent

1. **Library download.** Tenant users get a download button in their own
   Library page. It works the same way as the admin download: the top
   rendition, named after the video, prepared once and shared for 24h.
2. **Progress.** While a file is being prepared, show how far along it is as
   a percentage. When it's done, start the download and also show a download
   link.
3. **The user's report.** They tried a download on production. It showed
   "Preparing…" and then nothing happened. Production logs aren't reachable
   from here, so the fixes below target the two causes in our code that
   produce exactly that, and make the UI tell the states apart.

## The report: what in our code produces "preparing, then nothing"

- **The browser treats `none` as idle and says nothing.** The polling code
  sets the row back to "Download" whenever the server answers `none`. The
  server answers `none` when the cache says `ready` but `is_file()` can't see
  the prepared file.
  - The job creates `downloads/` with `Storage::makeDirectory`. The `local`
    disk has no `visibility` setting, so directories get Flysystem's private
    permission, **0700**.
  - If the queue worker runs as a different OS user from PHP-FPM (for
    example root under supervisor), the web user can't look inside
    `downloads/`. The state then reads `none`, the button resets with no
    message, and the file route would return 404 anyway.
- **Waiting in the queue looks the same as remuxing.** If the worker is busy
  or not running, the row just says "Preparing…" with no end.

Fixes:
- Create `downloads/` as 0755 and the prepared file as 0644, and chmod an
  existing `downloads/` to 0755 when we own it.
- The UI never drops silently from `preparing` to `none`. It shows an error
  toast ("التجهيز اتوقف، حاول تاني").
- Queued and processing are separate states (see Progress).
- The user gets a short list of server checks: worker user, logs,
  `failed_jobs`, the `downloads/` permissions.

## Progress

- The remuxer fetches the chosen variant playlist itself and sums its
  `#EXTINF` durations to get the total seconds.
- ffmpeg runs with `-progress pipe:1 -nostats`, so it writes
  `out_time_us=<µs>` lines to stdout. The percent is
  `floor(out_time_us / 1e6 / total * 100)`, clamped to 0–99. The final 100% is
  the `ready` state itself.
- `remux(Video, string $outputPath, ?callable $onProgress = null)` calls
  `$onProgress(int $percent)` whenever the integer changes.
- The state gets a `progress` key, so the shape becomes
  `{status, error, progress}`:
  - `progress` is `null` while the job is still waiting in the queue.
  - The job sets `progress = 0` when it starts and resets `started_at` to
    that moment. That also fixes the deferred minor where the 2h stale clock
    started at dispatch.
- The UI:
  - Shows `في الانتظار…` while queued (`progress === null`), and
    `جاري التجهيز 45%` with a thin bar while processing.
  - Polls every **2s** instead of 5s, so the percentage visibly moves.
- When the file is ready, the browser downloads it automatically, but only if
  it was clicked in this page session, as now. The row also shows a
  highlighted **"تحميل الملف"** link (`<a href=url>`), so the user can still
  click it if the browser blocked the automatic download.

## Library download

- **Who:** every member of the tenant (`owner` and `user`), when the plan has
  the new feature **`video_download`**. This is the same gating pattern as
  `custom_thumbnail`.
  - The admin Plans page gets a "Video Download / تحميل الفيديو" toggle.
  - Existing plans don't have the feature, so the admin enables it on the
    plans that should get it after deploying.
- **Bandwidth:** starting a prepare is refused with 403 and
  `code: BANDWIDTH_LIMIT_REACHED` when `PlanService::canStreamVideo($tenant)`
  is false, which is the same gate streaming uses.
- **Isolation:** every lookup is scoped to `user->tenant_id`, so a tenant
  can't reach another tenant's video.
- **API** (`auth:sanctum` + `feature:video_download`):
  - `GET /api/videos/{id}/download` returns `{status, error, progress, url?}`.
  - `POST /api/videos/{id}/download`:
    - 200 when the file is ready.
    - 202 when a prepare is running or was just started.
    - 422 when the video can't be downloaded.
    - 403 when the bandwidth limit is reached.
- **File route:** web `GET /videos/{id}/download/file` (`auth` +
  `feature:video_download`), named `videos.download`, serving the same file.
  It must be registered **before** the `/{any}` catch-all in
  `routes/web/pages.php`.
- **List data:** the `/api/videos` DataTables response gains `can_download`
  and `download` columns.
- **UI:**
  - A download icon in the actions column for ready videos, when the plan
    has the feature and `can_download` is true. Cloudflare videos never show
    it.
  - Progress and the ready link appear in a small **downloads tray** pinned
    to the bottom of the page. The table cells are HTML strings rendered by
    DataTables, so React can't update them live; the tray is plain React.
- **Shared frontend logic:** a `useVideoDownloads` hook handles the state
  map, polling, automatic download and toasts. Both the admin
  `TenantVideos` and the Library use it, each with its own URLs.

## Deployment

1. Run `git pull`. Built assets are committed and there are no migrations.
2. **Run `php artisan queue:restart`.** A long-running worker keeps the old job
   code in memory. Without a restart it keeps creating `downloads/` as 0700,
   never reports progress, and the UI stays on "Waiting…".
3. If `storage/app/private/downloads` already exists as 0700 and is owned by
   a different user from the worker, remove it or `chmod 755` it.
4. In the admin Plans page, enable **Video Download** on the plans that should
   have it.
5. Optional checks if downloads still hang:
   - Which user runs the worker: `ps aux | grep queue:work`.
   - `ls -la storage/app/private/downloads`.
   - `php artisan queue:failed`.
   - `grep -i "download\|remux" storage/logs/laravel.log`.

**Limits (from the final review):**
- A tenant can have at most 3 prepares running at once. A further start is
  refused with 429 `TOO_MANY_DOWNLOADS`, because prepares share the default
  queue with imports and webhooks.
- Progress works with any ffmpeg version: before 4.1 ffmpeg only prints
  `out_time_ms`, and the parser reads it as well.

## Non-goals

- A quality picker.
- Downloading several videos at once (bulk or zip).
- Live progress inside the DataTables cells.

## Approaches considered (progress)

1. **ffmpeg `-progress` against the playlist's total duration (picked).** The
   number is accurate and costs nothing extra, apart from one more small
   playlist request.
2. **Compare the part file's size with an estimate (bitrate × length).**
   Needs no ffmpeg flags, but the estimate is rough and can pass 100%.
3. **Count downloaded segments by fetching them ourselves.** That means
   rewriting the remux. Too much work for the gain.

## Tests

- **Remuxer:**
  - Reads progress from fake ffmpeg stdout.
  - Total duration comes from the variant playlist.
  - The command includes `-progress pipe:1`.
- **Service and job:**
  - The progress state.
  - The job sets progress to 0 and resets `started_at` when it starts.
  - The `downloads/` permissions (skipped on Windows).
- **Tenant API:**
  - Without the feature: 403.
  - Over the bandwidth limit: 403 with the code.
  - Another tenant's video: 404.
  - 202, then ready with a `url`, and the file route.
  - The DataTables columns.
- **Frontend:** a type-check and a build. The project has no JS test setup.
