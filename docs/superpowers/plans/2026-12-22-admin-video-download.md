# Admin Video Download Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Platform admins download any tenant's video as an MP4 from the tenant detail modal in `/admin`.

**Architecture:** A queued job uses FFmpeg to remux the top Bunny HLS rendition into
`storage/app/private/downloads/{id}.mp4`, copying the streams without re-encoding.
The download state lives in cache for 24h. Admin API endpoints start a prepare and
report its state. A session-authenticated web route streams the finished file, and
an hourly command deletes old files.

**Tech Stack:** Laravel 13 (Process facade, database queue, scheduler), PHPUnit
feature tests (sqlite memory, sync queue), React + Inertia + i18next, Vite (built
assets in `public/build` are committed).

**Spec:** `docs/superpowers/specs/2026-12-22-admin-video-download-design.md`

All paths are under `laravel-api/`. Run every command from `laravel-api/`.

## Global Constraints

- Access: API routes go in the existing `auth:sanctum` + `admin` group in `routes/api/admin.php`, outside `super_admin`. The file route is a web route with `auth` + `admin`. The `admin` middleware allows the `admin` and `super_admin` roles.
- Every `Video` query in admin code and in the job uses `Video::withoutGlobalScope('tenant')`, because `BelongsToTenant` filters by the logged-in user's tenant.
- Storage: always use `Storage::disk('local')`, never `storage_path(...)`, so tests can fake the disk.
  - Prepared file: `downloads/{video_id}.mp4`
  - Part file: `downloads/{video_id}.mp4.part`
  - Local original: `videos/{tenant_id}/{video_id}.mp4`
- State: cache key `video_download:{video_id}`, TTL 24h. A `preparing` state older than 2h counts as `none`.
- Referer sent to Bunny: `rtrim(config('app.url'), '/').'/'`.
- FFmpeg binary: `config('laravel-ffmpeg.ffmpeg.binaries', 'ffmpeg')`.
- Job: `tries = 1`, `timeout = 3600`, `uniqueFor = 7200`, and **no `failed()` method**. The database queue's `retry_after` is 90s.
- Prune runs hourly. It deletes prepared files older than 24h and part files older than 3h.
- i18n: add keys to both `resources/js/i18n/locales/en.json` and `ar.json` under `admin.tenants.videoList`. `admin.tenants.videos` is already a string.
- UI changes ship with a rebuilt and committed `public/build` (`npm run build`).
- Every commit message ends with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. **The admin is in a different tenant from the video.** The tenant scope must not hide the video from the listing, the status, the file route, or the job when a sync queue restores it. Tests: Task 2 `test_job_finds_the_video_while_an_admin_of_another_tenant_is_logged_in`, and Task 3, where all tests act as an admin of a separate tenant.
2. **Double-clicks, or two admins at once.** There must be exactly one job and the state stays `preparing`. Test: Task 2 `test_bunny_video_starts_preparing_and_dispatches_once`, Task 3 `test_post_starts_preparing_then_reports_ready_with_url`.
3. **The cache says `ready` but prune already deleted the file.** That must count as `none`, and clicking Download must start a new prepare instead of returning 404. Test: Task 2 `test_ready_state_with_missing_file_counts_as_none`.
4. **Titles with Arabic, `/:?"`, only forbidden characters, trailing dots, or 300+ characters.** The file name must stay safe, and fall back to `video-{id}.mp4`. Test: Task 2 `test_download_name_cleans_the_title`.
5. **A remux that runs longer than the queue's 90s `retry_after`.** A second reservation must not mark the state failed or delete a part file that is still being written. Test: Task 2 `test_job_has_no_failed_hook`.

---

### Task 1: Bunny HLS remuxer

**Files:**
- Create: `app/Services/BunnyHlsRemuxer.php`
- Test: `tests/Feature/BunnyHlsRemuxerTest.php`

**Interfaces:**
- Produces:
  - `BunnyHlsRemuxer::pickHighestVariant(string $masterPlaylist): ?string` (static). Returns the variant URI from the playlist, e.g. `'720p/video.m3u8'`, or `null`.
  - `BunnyHlsRemuxer::remux(Video $video, string $outputPath): void`. Writes an MP4 to the absolute `$outputPath`. On any failure it throws `RuntimeException` with a short, admin-readable message.

- [ ] **Step 1: Write the failing tests** (extend `Tests\TestCase`, no database).

Setup: `config(['video.bunny.pull_zone' => 'vz.test', 'video.bunny.security_key' => 'secret', 'app.url' => 'https://player.test'])`, with an unsaved `new Video(['bunny_video_id' => 'bunny-guid'])`.

Use this fixture for `$master`:

```
#EXTM3U
#EXT-X-STREAM-INF:BANDWIDTH=800000,RESOLUTION=640x360
360p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=1142664,RESOLUTION=900x480
480p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=1940912,RESOLUTION=1350x720
720p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=486920,RESOLUTION=450x240
240p/video.m3u8
```

```php
test_picks_the_highest_bandwidth_variant_from_an_unordered_master:
    assertSame('720p/video.m3u8', BunnyHlsRemuxer::pickHighestVariant($master));

test_a_bandwidth_tie_goes_to_the_taller_resolution:
    // two entries, both BANDWIDTH=1000: RESOLUTION=640x360 → a.m3u8, RESOLUTION=1280x720 → b.m3u8
    assertSame('b.m3u8', ...);

test_returns_null_when_the_playlist_has_no_variants:
    assertNull(BunnyHlsRemuxer::pickHighestVariant('<html>404</html>'));

test_remux_fetches_the_master_with_our_referer_and_runs_ffmpeg_on_the_top_variant:
    Http::fake(['https://vz.test/bunny-guid/playlist.m3u8*' => Http::response($master)]);
    Process::fake();
    app(BunnyHlsRemuxer::class)->remux($video, '/tmp/x/out.mp4.part');
    Http::assertSent(fn ($r) => $r->header('Referer') === ['https://player.test/']);
    Process::assertRan(function ($process) {
        $cmd = $process->command;               // array
        $input = $cmd[array_search('-i', $cmd) + 1];
        return $cmd[0] === 'ffmpeg'
            && in_array("Referer: https://player.test/\r\n", $cmd, true)
            && str_starts_with($input, 'https://vz.test/bunny-guid/720p/video.m3u8')
            && in_array('copy', $cmd, true)
            && in_array('aac_adtstoasc', $cmd, true)
            && $cmd[array_search('-f', $cmd) + 1] === 'mp4'
            && end($cmd) === '/tmp/x/out.mp4.part';
    });

test_remux_throws_when_bunny_has_no_playlist:
    Http::fake(['*' => Http::response('nope', 404)]); Process::fake();
    try { remux(...); } catch (RuntimeException) { Process::assertNothingRan(); return; }
    $this->fail('expected RuntimeException');

test_remux_throws_when_ffmpeg_fails:
    Http::fake([... => Http::response($master)]);
    Process::fake(['*' => Process::result(output: '', errorOutput: 'Server returned 403', exitCode: 1)]);
    expectException(RuntimeException::class);

test_remux_throws_when_the_pull_zone_is_not_configured:
    config(['video.bunny.pull_zone' => null]); expectException(RuntimeException::class);
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --filter=BunnyHlsRemuxerTest`
Expected: FAIL, class `App\Services\BunnyHlsRemuxer` not found.

- [ ] **Step 3: Implement `BunnyHlsRemuxer`**

`pickHighestVariant`: walk the lines. When a line starts with `#EXT-X-STREAM-INF:`, read `BANDWIDTH=(\d+)` and `RESOLUTION=\d+x(\d+)`, each defaulting to 0. The next non-empty line that doesn't start with `#` is that entry's URI. Keep the entry with the largest `[bandwidth, height]`.

`remux`:
1. Get `$master = $video->bunnySignedUrl('playlist.m3u8')`. If it's null, throw "Bunny pull zone is not configured".
2. Fetch it with `Http::withHeaders(['Referer' => …])->timeout(30)`. If the response isn't 2xx, throw "Bunny has no playlist for this video".
3. Pick the variant. If none is found, throw.
4. The variant URL is `$video->bunnySignedUrl($variant)`, or the variant itself if it already starts with `http`.
5. Run `Process::timeout(3500)->run([...])` with this command array:

```
[$bin, '-nostdin', '-y', '-loglevel', 'error', '-headers', "Referer: {$referer}\r\n", '-i', $variantUrl,
 '-c', 'copy', '-bsf:a', 'aac_adtstoasc', '-movflags', '+faststart', '-f', 'mp4', $outputPath]
```

   The `-f mp4` is required because a `.part` extension tells ffmpeg nothing about the format.
6. If the process fails, throw `"ffmpeg failed: ".Str::limit(trim($result->errorOutput()), 200)`.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --filter=BunnyHlsRemuxerTest`
Expected: PASS (7 tests).

- [ ] **Step 5: Smoke-test against real Bunny with local ffmpeg** (no DB needed; uses `.env` Bunny keys)

```bash
php artisan tinker --execute='$lib=config("video.bunny.library_id"); $items=Illuminate\Support\Facades\Http::withHeaders(["AccessKey"=>config("video.bunny.api_key")])->get("https://video.bunnycdn.com/library/$lib/videos",["page"=>2,"itemsPerPage"=>10,"orderBy"=>"date"])->json("items"); usort($items, fn($a,$b)=>$a["length"]<=>$b["length"]); foreach($items as $it){ $v=new App\Models\Video(["bunny_video_id"=>$it["guid"]]); $out=storage_path("app/private/downloads/smoke.mp4.part"); @mkdir(dirname($out),0777,true); try { app(App\Services\BunnyHlsRemuxer::class)->remux($v,$out); echo "ok bunny_len=",$it["length"]," bytes=",filesize($out),"\n"; break; } catch (Throwable $e) { echo "skip: ",$e->getMessage(),"\n"; } }'
ffprobe -v error -show_entries format=format_name,duration -of default=nw=1 storage/app/private/downloads/smoke.mp4.part
rm storage/app/private/downloads/smoke.mp4.part
```

Expected:
- The tinker command prints `ok bunny_len=N bytes=M` with M > 0. A few `skip:` lines first are fine.
- In the ffprobe output, `format_name` contains `mp4` and `duration` is within about 1s of N.

If this fails, fix the ffmpeg arguments before going on.

- [ ] **Step 6: Commit**

```bash
git add app/Services/BunnyHlsRemuxer.php tests/Feature/BunnyHlsRemuxerTest.php
git commit -m "feat: remux the top Bunny HLS rendition into an MP4"
```

---

### Task 2: Download state service and prepare job

**Files:**
- Create: `app/Services/VideoDownloadService.php`
- Create: `app/Jobs/PrepareVideoDownload.php`
- Test: `tests/Feature/VideoDownloadServiceTest.php`
- Test: `tests/Feature/PrepareVideoDownloadTest.php`

**Interfaces:**
- Consumes: `BunnyHlsRemuxer::remux(Video $video, string $outputPath): void` (Task 1).
- Produces:
  - `VideoDownloadService` constants: `CACHE_TTL_HOURS = 24`, `STALE_PREPARING_HOURS = 2`.
  - `source(Video $v): string`. Returns `'cloudflare'` if `cloudflare_uid` is set, else `'bunny'` if `bunny_video_id` is set, else `'local'`.
  - `canDownload(Video $v): bool`. True when `status === 'ready'` and either the source is bunny, or the source is local and the local original exists.
  - `state(Video $v): array{status: string, error: ?string}`. Status is one of `none|preparing|ready|failed`.
  - `start(Video $v): array{status: string, error: ?string}`. The caller has already checked `canDownload`.
  - `readyFilePath(Video $v): ?string`. Absolute path of the file to serve, or null.
  - `downloadName(Video $v): string`
  - `preparedPath(Video $v): string` and `partPath(Video $v): string`. Both absolute, via `Storage::disk('local')->path(...)`.
  - `markReady(Video $v): void` and `markFailed(Video $v, string $error): void`
  - `PrepareVideoDownload::__construct(public string $videoId)`, implements `ShouldQueue, ShouldBeUnique`, `uniqueId(): string` returns `$this->videoId`.
  - `handle(VideoDownloadService $downloads, BunnyHlsRemuxer $remuxer): void`

**Rules for `state` and `start`:**
- A local video with its original present is always `ready`. `readyFilePath` returns the original's path, and `start` never dispatches for it.
- A cached `ready` counts as `none` when the prepared file is missing.
- A cached `preparing` counts as `none` when its `started_at` is more than 2h ago.
- `start` returns the current state when it's `ready` or `preparing`. Otherwise it caches `{status: preparing, started_at: now}` and dispatches `PrepareVideoDownload($v->id)`.

**`downloadName`:**
1. Remove the characters `/\:*?"<>|` and the control characters (`\x00-\x1F\x7F`).
2. Collapse whitespace to single spaces.
3. Trim spaces and dots from both ends.
4. Cut to 150 characters with `mb_substr`.
5. If nothing is left, use `video-{id}`.
6. Add `.mp4`.

- [ ] **Step 1: Write the failing service tests** (`RefreshDatabase`, `Storage::fake('local')`, `Queue::fake()`)

Make the Bunny video with `Tenant::create` + `Video::create` in the style of `tests/Feature/BunnyThumbnailTest.php`, with `status: ready` and `bunny_video_id: bunny-guid`.

```php
test_bunny_video_starts_preparing_and_dispatches_once:
    assertSame('preparing', $svc->start($v)['status']);
    assertSame('preparing', $svc->start($v)['status']);
    Queue::assertPushed(PrepareVideoDownload::class, 1);
    Queue::assertPushed(fn (PrepareVideoDownload $j) => $j->videoId === $v->id);

test_ready_state_with_missing_file_counts_as_none:
    $svc->markReady($v);                       // no file on disk
    assertSame('none', $svc->state($v)['status']); assertNull($svc->readyFilePath($v));
    Storage::disk('local')->put("downloads/{$v->id}.mp4", 'mp4');
    assertSame('ready', $svc->state($v)['status']);
    assertSame(Storage::disk('local')->path("downloads/{$v->id}.mp4"), $svc->readyFilePath($v));

test_preparing_older_than_two_hours_counts_as_none_and_can_restart:
    $svc->start($v); $this->travel(121)->minutes();
    assertSame('none', $svc->state($v)['status']);
    $svc->start($v); Queue::assertPushed(PrepareVideoDownload::class, 2);

test_failed_state_reports_the_error_and_start_retries:
    $svc->markFailed($v, 'Bunny has no playlist for this video');
    assertSame(['status' => 'failed', 'error' => 'Bunny has no playlist for this video'], $svc->state($v));
    assertSame('preparing', $svc->start($v)['status']); Queue::assertPushed(PrepareVideoDownload::class, 1);

test_local_video_with_its_original_is_ready_without_a_job:
    // video with no bunny/cloudflare ids; Storage put "videos/{tenant}/{id}.mp4"
    assertTrue($svc->canDownload($v)); assertSame('ready', $svc->state($v)['status']);
    assertSame('ready', $svc->start($v)['status']); Queue::assertNothingPushed();
    assertStringEndsWith("videos/{$v->tenant_id}/{$v->id}.mp4", str_replace('\\', '/', $svc->readyFilePath($v)));

test_cannot_download_cloudflare_unready_or_local_without_original:
    assertFalse for: cloudflare_uid set + ready; bunny + status processing; local + ready + no original file.

test_download_name_cleans_the_title:
    'درس 1: المقدمة/الجزء "الأول"?'  → 'درس 1 المقدمةالجزء الأول.mp4'
    'Intro. '                        → 'Intro.mp4'
    '???'                            → "video-{$v->id}.mp4"
    str_repeat('a', 300)             → mb_strlen(result) === 154
```

- [ ] **Step 2: Write the failing job tests** (`RefreshDatabase`, `Storage::fake('local')`)

To fake the remuxer, use `$this->mock(BunnyHlsRemuxer::class, fn ($m) => $m->shouldReceive('remux')->andReturnUsing(...))`. The closure writes bytes to the given path.

```php
test_job_writes_the_file_and_marks_ready:
    remux writes 'mp4-bytes' to $outputPath (create the dir if needed)
    (new PrepareVideoDownload($v->id))->handle(app(VideoDownloadService::class), app(BunnyHlsRemuxer::class));
    Storage::disk('local')->assertExists("downloads/{$v->id}.mp4");
    Storage::disk('local')->assertMissing("downloads/{$v->id}.mp4.part");
    assertSame('ready', $svc->state($v)['status']);

test_job_marks_failed_and_removes_the_part_file_when_remux_throws:
    remux writes 'partial' then throws new RuntimeException('Bunny has no playlist for this video')
    → state === ['status' => 'failed', 'error' => 'Bunny has no playlist for this video'];
      both downloads/{id}.mp4 and .part missing

test_job_fails_when_remux_produced_no_file:
    remux does nothing → state status 'failed'

test_job_finds_the_video_while_an_admin_of_another_tenant_is_logged_in:
    $admin = User in a different Tenant, role User::ROLE_ADMIN; $this->actingAs($admin);
    remux writes bytes; PrepareVideoDownload::dispatch($v->id);   // sync queue in phpunit.xml
    assertSame('ready', $svc->state($v)['status']);

test_job_has_no_failed_hook:
    // a second reservation after the queue's 90s retry_after would call failed() while the
    // first run is still writing; cleanup must live in handle() only
    assertFalse(method_exists(PrepareVideoDownload::class, 'failed'));
```

- [ ] **Step 3: Run the tests and confirm they fail**

Run: `php artisan test --filter="VideoDownloadServiceTest|PrepareVideoDownloadTest"`
Expected: FAIL, classes not found.

- [ ] **Step 4: Implement `VideoDownloadService` and `PrepareVideoDownload` to the interfaces and rules above**

`handle()` does the following:
1. Load the video with `Video::withoutGlobalScope('tenant')->find($this->videoId)`. If it's null, return.
2. Make the `downloads` directory and delete any leftover part file.
3. Inside `try`:
   - Call `$remuxer->remux($video, $downloads->partPath($video))`.
   - If the part file is missing or empty, throw "ffmpeg produced no file".
   - `rename()` the part file to `preparedPath`.
   - Call `markReady`.
4. In `catch (Throwable $e)`:
   - Delete the part file.
   - Call `markFailed($video, Str::limit($e->getMessage(), 200))`.
   - `Log::warning` with the video id and the message.

- [ ] **Step 5: Run the tests and confirm they pass**

Run: `php artisan test --filter="VideoDownloadServiceTest|PrepareVideoDownloadTest"`
Expected: PASS (12 tests).

- [ ] **Step 6: Commit**

```bash
git add app/Services/VideoDownloadService.php app/Jobs/PrepareVideoDownload.php tests/Feature/VideoDownloadServiceTest.php tests/Feature/PrepareVideoDownloadTest.php
git commit -m "feat: track admin download state and prepare MP4s in a queued job"
```

---

### Task 3: Admin API and file route

**Files:**
- Create: `app/Http/Controllers/AdminVideoController.php`
- Modify: `routes/api/admin.php` (add inside the existing admin group, outside the `super_admin` group)
- Modify: `routes/web/admin.php`
- Test: `tests/Feature/AdminVideoDownloadTest.php`

**Interfaces:**
- Consumes: `VideoDownloadService` (Task 2), all methods.
- Produces (the frontend in Task 5 relies on these exact shapes):
  - `GET /api/admin/tenants/{id}/videos?page=&per_page=10&search=` returns 200 `{ videos: [{ id, title, status, duration_seconds, size_bytes, created_at, source, can_download, download: { status, error } }], pagination: { current_page, last_page, per_page, total } }`. Results are newest first, `search` matches `title like %…%`, and an unknown tenant gets 404.
  - `GET /api/admin/videos/{id}/download` returns 200 `{ status, error, url }`. `url` is only set when the status is `ready`.
  - `POST /api/admin/videos/{id}/download`:
    - 200 `{ status: 'ready', error: null, url }` when the file is ready.
    - 202 `{ status: 'preparing', error: null }` when a prepare is running or was just started.
    - 422 `{ message }` when `canDownload` is false.
  - Web route `GET /admin/videos/{id}/download/file`, named `admin.videos.download`, with `auth` + `admin` middleware. It returns `response()->download(readyFilePath, downloadName)`, or 404 when no file is ready.
  - `url` is `route('admin.videos.download', $id)`.

- [ ] **Step 1: Write the failing tests** (`RefreshDatabase`, `Storage::fake('local')`)

Use these actors:
- `$admin`: role `User::ROLE_ADMIN` in its own "Platform" tenant.
- `$owner`: role `User::ROLE_OWNER` in tenant B.
- Tenant B has three videos:
  - "CF clip", `cloudflare_uid`, ready, `created_at` 2 days ago.
  - "Lesson A", Bunny, ready, `created_at` yesterday.
  - "درس 1", Bunny, ready, `created_at` now.
- Tenant C has one video.

```php
test_regular_user_gets_403_everywhere:
    actingAs($owner): getJson list, getJson status, postJson start → 403; get file route → 403

test_admin_lists_only_that_tenants_videos_newest_first:
    getJson("/api/admin/tenants/{$b->id}/videos")->assertOk()
        ->assertJsonCount(3, 'videos')->assertJsonPath('pagination.total', 3)
        ->assertJsonPath('videos.0.title', 'درس 1')->assertJsonPath('videos.2.title', 'CF clip')
    the CF row: source 'cloudflare', can_download false; a Bunny row: source 'bunny', can_download true, download.status 'none'
    ?search=Lesson → 1 result

test_unknown_tenant_is_404:
    getJson('/api/admin/tenants/'.Str::uuid().'/videos')->assertNotFound()

test_post_starts_preparing_then_reports_ready_with_url:
    Queue::fake();
    postJson(start)->assertStatus(202)->assertJsonPath('status', 'preparing');
    postJson(start)->assertStatus(202); Queue::assertPushed(PrepareVideoDownload::class, 1);
    Storage::disk('local')->put("downloads/{$v->id}.mp4", 'mp4'); app(VideoDownloadService::class)->markReady($v);
    getJson(status)->assertOk()->assertJsonPath('status', 'ready')
        ->assertJsonPath('url', route('admin.videos.download', $v->id));
    postJson(start)->assertOk()->assertJsonPath('status', 'ready');

test_post_rejects_videos_that_cannot_be_downloaded:
    CF clip → 422; a Bunny video with status 'processing' → 422; Queue::assertNothingPushed()

test_file_route_serves_the_prepared_file_named_after_the_title:
    put downloads/{id}.mp4 for "درس 1"; markReady;
    actingAs($admin)->get("/admin/videos/{$v->id}/download/file")->assertOk()->assertDownload('درس 1.mp4');

test_file_route_is_404_when_nothing_is_ready:
    get file route for a Bunny video with no state → 404
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --filter=AdminVideoDownloadTest`
Expected: FAIL with 404s, because the routes don't exist yet.

- [ ] **Step 3: Implement `AdminVideoController`** with `index(Request $request, string $id)`, `downloadStatus(string $id)`, `startDownload(string $id)` and `downloadFile(string $id)`. Add the routes.
  - `per_page` defaults to 10.
  - Every `Video` lookup uses `withoutGlobalScope('tenant')->findOrFail`.
  - The web route goes outside the `PageController` group in `routes/web/admin.php`:
    `Route::middleware(['auth', 'admin'])->get('/admin/videos/{id}/download/file', [AdminVideoController::class, 'downloadFile'])->name('admin.videos.download');`

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --filter=AdminVideoDownloadTest`
Expected: PASS (7 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Http/Controllers/AdminVideoController.php routes/api/admin.php routes/web/admin.php tests/Feature/AdminVideoDownloadTest.php
git commit -m "feat: admin endpoints to list tenant videos and download them as MP4"
```

---

### Task 4: Prune old download files

**Files:**
- Create: `app/Console/Commands/PruneVideoDownloadsCommand.php`, signature `downloads:prune`
- Modify: `routes/console.php`, adding `Schedule::command('downloads:prune')->hourly();`
- Test: `tests/Feature/PruneVideoDownloadsTest.php`

**Interfaces:**
- Produces: the artisan command `downloads:prune`. It exits 0 and prints how many files it deleted.

- [ ] **Step 1: Write the failing test** (`Storage::fake('local')`)

Use `touch(Storage::disk('local')->path($p), now()->subHours($h)->timestamp)` to age the files.

```php
test_prune_deletes_old_prepared_and_part_files_only:
    downloads/old.mp4 (25h), downloads/fresh.mp4 (1h), downloads/old.mp4.part (4h),
    downloads/fresh.mp4.part (1h), videos/t/keep.mp4 (100h)
    $this->artisan('downloads:prune')->assertSuccessful();
    assertMissing old.mp4, old.mp4.part; assertExists fresh.mp4, fresh.mp4.part, videos/t/keep.mp4

test_prune_is_scheduled_hourly:
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'downloads:prune'));
    assertNotNull($event); assertSame('0 * * * *', $event->expression);

test_prune_succeeds_when_the_downloads_folder_does_not_exist:
    $this->artisan('downloads:prune')->assertSuccessful();
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --filter=PruneVideoDownloadsTest`
Expected: FAIL, command `downloads:prune` not defined.

- [ ] **Step 3: Implement the command and add the schedule line.** Use `Storage::disk('local')->files('downloads')` and `lastModified()`. The limit is 24h for `*.mp4` and 3h for `*.part`.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --filter=PruneVideoDownloadsTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add app/Console/Commands/PruneVideoDownloadsCommand.php routes/console.php tests/Feature/PruneVideoDownloadsTest.php
git commit -m "feat: prune prepared video downloads after 24 hours"
```

---

### Task 5: Videos section with download button in the tenant detail modal

**Files:**
- Create: `resources/js/components/admin/TenantVideos.tsx`, as `export default function TenantVideos({ tenantId }: { tenantId: string })`
- Modify: `resources/js/pages/admin/Tenants.tsx`. Render `<TenantVideos tenantId={selectedTenant.id} />` in the detail modal, between `admin-detail-grid` and the users section.
- Modify: `resources/js/i18n/locales/en.json` and `resources/js/i18n/locales/ar.json`
- Modify: `public/build/**`, rebuilt by Vite

**Interfaces:**
- Consumes: the Task 3 API shapes and the `url` in the ready responses.

**Behavior:**
- Loading: on mount, on page change and on search submit, fetch `GET /api/admin/tenants/{tenantId}/videos?per_page=10&page=&search=`. Reuse the classes from `Tenants.tsx`: `admin-detail-section`, `admin-search-input`, `admin-table-wrapper`, `admin-table`, `admin-badge`, `admin-btn`, `admin-loading`/`admin-spinner`, `admin-empty-text`, plus its prev/next pagination markup.
- Columns:
  - Title.
  - Duration, from `duration_seconds`, as `m:ss` or `h:mm:ss`, or `--:--`.
  - Size, from `size_bytes`, as MB or GB with 1 decimal, or `-`.
  - Date, as `created_at` formatted with `toLocaleDateString(i18n.language)`.
  - Status badge.
  - Action button.
- Button states, kept in a per-row download state map:
  - `none` or `ready` shows `download`.
  - `preparing` shows a spinner and `preparing`, and the button is disabled.
  - `failed` shows `retry`.
  - When `can_download` is false, the button is disabled. Its `title` is `unsupported` when `source === 'cloudflare'`, otherwise `notReady`.
- Click: `POST /api/admin/videos/{id}/download`.
  - A 200 means the file is ready: set `window.location.href = res.data.url`.
  - A 202 sets the row to preparing and remembers the id as clicked in this mount.
  - On an error, call `showError(err.response?.data?.message || t('…startFailed'))`.
- Polling: one `setInterval` of 5000ms runs while any row is `preparing`, including rows that load as `preparing`. Each tick calls `GET .../download` for every preparing id.
  - When a row turns `ready`, set it back to `download`. Only if the user clicked that id in this mount, also set `window.location.href = url`.
  - When a row turns `failed`, call `showError(t('…prepareFailed', { error }))`.
  - Clear the interval on unmount.

**i18n keys** under `admin.tenants.videoList`, en then ar:

| key | en | ar |
|---|---|---|
| title | Videos | الفيديوهات |
| search | Search videos by title... | ابحث عن فيديو بالعنوان... |
| empty | No videos found. | لا توجد فيديوهات. |
| loadFailed | Failed to load videos. | فشل تحميل قائمة الفيديوهات. |
| colTitle / colDuration / colSize / colDate / colStatus / colActions | Title / Duration / Size / Date / Status / Actions | العنوان / المدة / الحجم / التاريخ / الحالة / إجراءات |
| statusReady / statusProcessing / statusUploading / statusFailed | Ready / Processing / Uploading / Failed | جاهز / قيد المعالجة / قيد الرفع / فشل |
| download | Download | تحميل |
| preparing | Preparing… | جاري التجهيز… |
| retry | Retry | إعادة المحاولة |
| prepareFailed | Couldn't prepare the file: {{error}} | فشل تجهيز الملف: {{error}} |
| startFailed | Couldn't start the download. | تعذر بدء التحميل. |
| unsupported | Download isn't supported for this video | التحميل غير مدعوم لهذا الفيديو |
| notReady | The video isn't ready yet | الفيديو غير جاهز بعد |

- [ ] **Step 1: Add the i18n keys to both locale files.** Check that both files still parse:
  `node -e "for (const f of ['en','ar']) JSON.parse(require('fs').readFileSync('resources/js/i18n/locales/'+f+'.json','utf8'))"` should print nothing.

- [ ] **Step 2: Build `TenantVideos.tsx` to the behavior above and render it in `Tenants.tsx`.**

- [ ] **Step 3: Type-check the touched files**

Run: `npx tsc --noEmit -p resources/js/tsconfig.json 2>&1 | grep -E "TenantVideos|admin/Tenants"`
Expected: no output. Errors in other files already existed and are out of scope.

- [ ] **Step 4: Build the assets**

Run: `npm run build`
Expected: it exits 0 and `public/build/manifest.json` is updated.

- [ ] **Step 5: Run the full backend suite**

Run: `php artisan test`
Expected: everything passes, including the 29 new tests.

- [ ] **Step 6: Commit**

```bash
git add resources/js/components/admin/TenantVideos.tsx resources/js/pages/admin/Tenants.tsx resources/js/i18n/locales/en.json resources/js/i18n/locales/ar.json public/build
git commit -m "feat: videos list with MP4 download in the admin tenant details"
```

---

## After the plan

The local MySQL is down, so the click-through can't run here. After deploying:
1. Open `/admin/tenants`, open a tenant, and click Download on a Bunny video.
2. The button should show "جاري التجهيز…", then the browser should download `<title>.mp4`.
3. Check that the file plays and that its length matches the video.
