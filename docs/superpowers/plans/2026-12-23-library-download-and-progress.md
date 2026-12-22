# Library Download + Prepare Progress Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tenant users download videos from the Library, and both the Library and the admin modal show prepare progress as a percentage, then a download link.

**Architecture:**
- The remuxer reports ffmpeg `-progress` against the playlist's total duration.
- The download state gains `progress`, and the job sets it.
- New tenant-scoped endpoints are gated by the `video_download` plan feature and by the bandwidth check.
- A shared React hook drives polling for both UIs. The Library shows progress in a downloads tray.

**Tech Stack:** Laravel 13, PHPUnit (sqlite memory, sync queue), React + i18next + DataTables, Vite.

**Spec:** `docs/superpowers/specs/2026-12-23-library-download-and-progress-design.md` (builds on `2026-12-22-admin-video-download-design.md`)

All paths are under `laravel-api/`, and all commands run from `laravel-api/`.

## Global Constraints

- State shape everywhere: `['status' => …, 'error' => ?string, 'progress' => ?int]`, in that key order. `progress` is null until the job starts, then 0–99.
- The feature key is exactly `video_download`.
- Bandwidth refusal: 403 `{message, code: 'BANDWIDTH_LIMIT_REACHED'}` when `PlanService::canStreamVideo($tenant)` is false.
- Tenant lookups use `Video::where('tenant_id', $request->user()->tenant_id)->findOrFail($id)`.
- Admin lookups keep `withoutGlobalScope('tenant')`.
- Polling interval: 2000ms.
- `downloads/` is 0755 and prepared files are 0644.
- Built assets in `public/build` are committed, and every commit ends with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **A tenant asks for another tenant's video id.** It must get 404 from status, start and file. Test: Task 3 `test_other_tenants_video_is_404`.
2. **A plan without `video_download`.** It gets 403 on every endpoint, and the Library hides the button. Test: Task 3 `test_without_the_feature_everything_is_403`.
3. **Bandwidth exhausted.** No prepare is started, and the message is readable. Test: Task 3 `test_start_is_refused_when_bandwidth_is_exhausted`.
4. **A poll answers `none` after `preparing`.** The UI shows an error toast instead of silently resetting. Covered in the Task 4 hook; verified with tsc, the build and a code read.
5. **ffmpeg progress output split mid-line across callback chunks.** The percent parse must not crash or jump backwards. Test: Task 1 `test_progress_percent_reads_the_last_out_time_in_a_chunk`.

---

### Task 1: Remuxer progress

**Files:**
- Modify: `app/Services/BunnyHlsRemuxer.php`
- Test: `tests/Feature/BunnyHlsRemuxerTest.php`

**Interfaces:**
- Produces:
  - `remux(Video $video, string $outputPath, ?callable $onProgress = null): void`, where `$onProgress` receives `int` percent values 0–99, called only when the value increases.
  - `public static function progressPercent(string $chunk, float $totalSeconds): ?int`. It reads the last `out_time_us=(\d+)` in the chunk, returns `min(99, max(0, floor(us/1e6/total*100)))`, or null when there's no match or `total <= 0`.
- The remuxer now fetches the variant playlist, with Referer and a 30s timeout, and sums `#EXTINF:` durations. A non-2xx response throws "Bunny has no playlist for this rendition".
- The ffmpeg command adds `-progress`, `pipe:1` and `-nostats`.

- [ ] **Step 1: Failing tests**

```php
test_progress_percent_reads_the_last_out_time_in_a_chunk:
    assertSame(50, BunnyHlsRemuxer::progressPercent("out_time_us=10000000\nprogress=continue\nout_time_us=50000000\n", 100.0));
    assertNull(BunnyHlsRemuxer::progressPercent("progress=continue\n", 100.0));
    assertSame(99, BunnyHlsRemuxer::progressPercent("out_time_us=200000000\n", 100.0));
    assertNull(BunnyHlsRemuxer::progressPercent("out_time_us=5\n", 0.0));

test_remux_reports_progress_against_the_playlist_duration:
    // Http fake: master → MASTER; 'https://vz.test/bunny-guid/720p/video.m3u8*' → "#EXTM3U\n#EXTINF:60.0,\nv0.ts\n#EXTINF:40.0,\nv1.ts\n#EXT-X-ENDLIST\n"
    Process::fake(['*' => Process::result(output: "out_time_us=25000000\nprogress=continue\nout_time_us=50000000\nprogress=continue\nout_time_us=50000000\nprogress=end\n")]);
    $seen = []; remux($video, '/tmp/x/out.mp4.part', function (int $p) use (&$seen) { $seen[] = $p; });
    assertSame([25, 50], $seen);
    Process::assertRan(fn ($p) => in_array('-progress', $p->command, true) && in_array('pipe:1', $p->command, true));

test_remux_throws_when_the_rendition_playlist_is_missing:
    // master OK, variant 404 → RuntimeException; Process::assertNothingRan()
```

The existing remux tests also need an Http fake for `https://vz.test/bunny-guid/720p/video.m3u8*`, or a `*` fallback, so they keep passing.

- [ ] **Step 2:** `php artisan test --filter=BunnyHlsRemuxerTest` → the new tests FAIL.
- [ ] **Step 3: Implement.** Run with `Process::timeout(3500)->run($cmd, fn ($type, $out) => …)`. Only parse `$type === 'out'`, and only call back when the percent increases.
- [ ] **Step 4:** `php artisan test --filter=BunnyHlsRemuxerTest` → PASS.
- [ ] **Step 5:** Smoke-test the remuxer with real Bunny (a short video). Print the progress values: expect a growing sequence and a valid MP4. Then commit `feat: report remux progress from ffmpeg`.

### Task 2: Progress in state, job start marker, file permissions

**Files:**
- Modify: `app/Services/VideoDownloadService.php`, `app/Jobs/PrepareVideoDownload.php`
- Test: `tests/Feature/VideoDownloadServiceTest.php`, `tests/Feature/PrepareVideoDownloadTest.php`

**Interfaces:**
- Consumes: Task 1 `remux(..., $onProgress)`.
- Produces:
  - `state()` and `start()` return `{status, error, progress}`.
  - `markProgress(Video $v, int $percent): void` keeps the status `preparing` and the existing `started_at`.
  - `markStarted(Video $v): void` sets `{status: preparing, started_at: now, progress: 0}`.
- The job calls `markStarted` before the remux and passes `fn ($p) => $downloads->markProgress($video, $p)`.
  - It ensures `downloads/` exists with `File::ensureDirectoryExists($dir, 0755)`, then calls `@chmod($dir, 0755)`.
  - It calls `@chmod($final, 0644)` after the rename.

- [ ] **Step 1: Failing tests**

```php
// service
test_state_reports_null_progress_while_queued_and_the_percent_once_running:
    start($v)['progress'] === null; markStarted($v); state($v) === ['status'=>'preparing','error'=>null,'progress'=>0];
    markProgress($v, 42); state($v)['progress'] === 42
test_mark_started_resets_the_stale_clock:
    start($v); travel(119)->minutes(); markStarted($v); travel(119)->minutes(); state($v)['status'] === 'preparing'
// update existing exact-array assertions to include 'progress' => null

// job
test_job_records_progress_while_remuxing:
    remux mock: calls $onProgress(30) and checks the state reads progress 30 at that moment (capture inside the closure), then writes the file
    → captured progress 30; final state ready
test_prepared_file_and_folder_are_readable_by_other_users:   // markTestSkipped on Windows
    run job → decoct(fileperms(dir) & 0777) === '755', file === '644'
```

- [ ] **Step 2:** `php artisan test --filter="VideoDownloadServiceTest|PrepareVideoDownloadTest"` → the new tests FAIL.
- [ ] **Step 3: Implement.** Also add `'progress' => …` to the admin API test expectations if any compare whole arrays.
- [ ] **Step 4:** Run `php artisan test`; the whole suite should PASS.
- [ ] **Step 5:** Commit `feat: track remux progress in the download state`.

### Task 3: Tenant download endpoints, plan feature, DataTables columns

**Files:**
- Create: `app/Http/Controllers/VideoDownloadController.php`, with `status(Request, string $id)`, `start(Request, string $id)` and `file(Request, string $id)`.
- Modify:
  - `routes/api/videos.php`: inside `auth:sanctum`, add a `->middleware('feature:video_download')` group.
  - `routes/web/pages.php`: add `Route::middleware(['auth', 'feature:video_download'])->get('/videos/{id}/download/file', …)->name('videos.download')` **before** the `/{any}` catch-all.
  - `app/Http/Controllers/VideoController.php` (`index`): add the columns `can_download` and `download`.
- Test: `tests/Feature/LibraryVideoDownloadTest.php`

**Interfaces:**
- Consumes: `VideoDownloadService` (Task 2), and `PlanService::canStreamVideo(Tenant): bool`.
- Produces:
  - `GET /api/videos/{id}/download` returns 200 `{status, error, progress, url?}`.
  - `POST` returns 200 (ready, with `url`), 202 (preparing), 422 (`!canDownload`) or 403 (`BANDWIDTH_LIMIT_REACHED`).
  - `url = route('videos.download', $id)`.

- [ ] **Step 1: Failing tests**

Setup:
- A plan with `features: ['basic_upload', 'video_download']`, `max_bandwidth_gb: 100`, `is_active: true`.
- Tenant A on that plan, with an owner and a `user` member.
- A Bunny ready video in A, and a video in tenant B.

```php
test_tenant_member_starts_a_prepare_and_gets_the_file:
    Queue::fake(); actingAs(member) POST → 202 status preparing, progress null; Queue pushed 1
    put downloads/{id}.mp4 + markReady → GET → ready + url route('videos.download', id)
    get('/videos/{id}/download/file') → 200, attachment, streamedContent 'mp4'
test_without_the_feature_everything_is_403:
    plan features ['basic_upload'] → GET 403, POST 403, file 403
test_start_is_refused_when_bandwidth_is_exhausted:
    insert tenant_bandwidth_usages row so usage >= max (mirror the BunnyBandwidthSyncTest setup) → POST 403 code BANDWIDTH_LIMIT_REACHED; Queue::assertNothingPushed()
test_other_tenants_video_is_404:
    actingAs(owner A) GET/POST/file for tenant B's video → 404
test_cloudflare_or_unready_video_is_422:
    POST → 422
test_library_listing_includes_download_columns:
    getJson('/api/videos?draw=1&start=0&length=10') → data.0.can_download true, data.0.download.status 'none'
```

- [ ] **Step 2:** `php artisan test --filter=LibraryVideoDownloadTest` → FAIL.
- [ ] **Step 3: Implement.** Check how `PlanService::getBandwidthUsageGb` reads usage, and seed the test to match it.
- [ ] **Step 4:** Run `php artisan test`; the whole suite should PASS.
- [ ] **Step 5:** Commit `feat: video download from the tenant library, gated by plan`.

### Task 4: Frontend: shared hook, progress UI, Library tray, plan toggle

**Files:**
- Create: `resources/js/hooks/useVideoDownloads.ts`
- Create: `resources/js/components/DownloadsTray.tsx`
- Modify:
  - `resources/js/components/admin/TenantVideos.tsx`, to use the hook and show the percent.
  - `resources/js/pages/Library.tsx`, adding the action button `data-action="download"` and the tray.
  - `resources/js/pages/admin/Plans.tsx`, adding `{ key: 'video_download', label: 'Video Download', category: 'Features' }`.
  - `resources/js/i18n/locales/en.json` and `ar.json`.
  - `public/build`.

**Interfaces:**
- Consumes: the Task 3 and admin API shapes.
- Hook:

```ts
useVideoDownloads(urls: { status: (id: string) => string; start: (id: string) => string })
  → { downloads: Record<string, DownloadState>, start: (id: string, title?: string) => Promise<void>, seed: (rows: {id: string; download: DownloadState}[]) => void }
  DownloadState = { status: 'none'|'preparing'|'ready'|'failed'; error: string|null; progress: number|null; url?: string; title?: string }
```

  - It polls every 2000ms while anything is `preparing`.
  - It auto-navigates to `url` only for ids started in this mount.
  - `preparing → failed` shows the toast `prepareFailed`.
  - `preparing → none` shows the toast `prepareStopped`.
  - A 403 on start shows the server message.

- i18n, under `videoDownload` (shared, top level), en / ar:

| key | en | ar |
|---|---|---|
| download | Download | تحميل |
| queued | Waiting… | في الانتظار… |
| preparing | Preparing {{progress}}% | جاري التجهيز {{progress}}% |
| ready | Download file | تحميل الملف |
| retry | Retry | إعادة المحاولة |
| prepareFailed | Couldn't prepare the file: {{error}} | فشل تجهيز الملف: {{error}} |
| prepareStopped | Preparing stopped, try again | التجهيز اتوقف، حاول تاني |
| startFailed | Couldn't start the download. | تعذر بدء التحميل. |
| trayTitle | Downloads | التحميلات |

  Also add `admin.plans.featuresList.video_download`: "Video Download" / "تحميل الفيديو".

- Admin rows show the percent or "Waiting…" plus a thin bar. A ready row's button becomes an `<a href={url}>` reading "Download file".
- Library:
  - The download icon shows when `hasFeature('video_download') && row.can_download && row.status === 'ready'`.
  - Clicking it calls `start(id, row.title)`.
  - The tray (fixed at the bottom end, RTL-aware) lists every row being prepared, ready or failed from this mount: title, bar or percent, then the link, or Retry.
  - Tray items can be dismissed with ×.

- [ ] **Step 1:** Add the i18n keys, and check that both JSON files parse.
- [ ] **Step 2:** Write the hook and the tray, refactor `TenantVideos`, and wire up the Library and Plans.
- [ ] **Step 3:** `npx tsc --noEmit -p resources/js/tsconfig.json --ignoreDeprecations 6.0` → exit 0.
- [ ] **Step 4:** `npm run build` → exit 0.
- [ ] **Step 5:** Run `php artisan test` → PASS, then commit `feat: download progress UI and library downloads tray`.
