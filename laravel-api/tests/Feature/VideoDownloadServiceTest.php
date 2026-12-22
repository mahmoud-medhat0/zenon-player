<?php

namespace Tests\Feature;

use App\Jobs\PrepareVideoDownload;
use App\Models\Tenant;
use App\Models\Video;
use App\Services\VideoDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VideoDownloadServiceTest extends TestCase
{
    use RefreshDatabase;

    private VideoDownloadService $downloads;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Queue::fake();

        $this->downloads = app(VideoDownloadService::class);
    }

    public function test_bunny_video_starts_preparing_and_dispatches_once(): void
    {
        $video = $this->video();

        $this->assertSame('preparing', $this->downloads->start($video)['status']);
        $this->assertSame('preparing', $this->downloads->start($video)['status']);

        Queue::assertPushed(PrepareVideoDownload::class, 1);
        Queue::assertPushed(fn (PrepareVideoDownload $job) => $job->videoId === $video->id);
    }

    public function test_ready_state_with_missing_file_counts_as_none(): void
    {
        $video = $this->video();

        $this->downloads->markReady($video);

        $this->assertSame('none', $this->downloads->state($video)['status']);
        $this->assertNull($this->downloads->readyFilePath($video));

        Storage::disk('local')->put("downloads/{$video->id}.mp4", 'mp4');

        $this->assertSame('ready', $this->downloads->state($video)['status']);
        $this->assertSame(
            Storage::disk('local')->path("downloads/{$video->id}.mp4"),
            $this->downloads->readyFilePath($video)
        );
    }

    public function test_preparing_older_than_two_hours_counts_as_none_and_can_restart(): void
    {
        $video = $this->video();

        $this->downloads->start($video);
        $this->travel(121)->minutes();

        $this->assertSame('none', $this->downloads->state($video)['status']);

        $this->downloads->start($video);

        Queue::assertPushed(PrepareVideoDownload::class, 2);
    }

    public function test_state_reports_null_progress_while_queued_and_the_percent_once_running(): void
    {
        $video = $this->video();

        // Queued: the job has not picked it up yet.
        $this->assertNull($this->downloads->start($video)['progress']);

        $this->downloads->markStarted($video);
        $this->assertSame(['status' => 'preparing', 'error' => null, 'progress' => 0], $this->downloads->state($video));

        $this->downloads->markProgress($video, 42);
        $this->assertSame(42, $this->downloads->state($video)['progress']);
    }

    public function test_mark_started_resets_the_stale_clock(): void
    {
        $video = $this->video();

        // Waited 119 minutes in the queue, then ran for another 119: still preparing.
        $this->downloads->start($video);
        $this->travel(119)->minutes();
        $this->downloads->markStarted($video);
        $this->travel(119)->minutes();

        $this->assertSame('preparing', $this->downloads->state($video)['status']);
    }

    public function test_failed_state_reports_the_error_and_start_retries(): void
    {
        $video = $this->video();

        $this->downloads->markFailed($video, 'Bunny has no playlist for this video');

        $this->assertSame(
            ['status' => 'failed', 'error' => 'Bunny has no playlist for this video', 'progress' => null],
            $this->downloads->state($video)
        );

        $this->assertSame('preparing', $this->downloads->start($video)['status']);
        Queue::assertPushed(PrepareVideoDownload::class, 1);
    }

    public function test_local_video_with_its_original_is_ready_without_a_job(): void
    {
        $video = $this->video(['bunny_video_id' => null]);
        Storage::disk('local')->put("videos/{$video->tenant_id}/{$video->id}.mp4", 'original');

        $this->assertSame('local', $this->downloads->source($video));
        $this->assertTrue($this->downloads->canDownload($video));
        $this->assertSame('ready', $this->downloads->state($video)['status']);
        $this->assertSame('ready', $this->downloads->start($video)['status']);
        Queue::assertNothingPushed();

        $this->assertStringEndsWith(
            "videos/{$video->tenant_id}/{$video->id}.mp4",
            str_replace('\\', '/', $this->downloads->readyFilePath($video))
        );
    }

    public function test_cannot_download_cloudflare_unready_or_local_without_original(): void
    {
        $cloudflare = $this->video(['bunny_video_id' => null, 'cloudflare_uid' => 'cf-uid']);
        $processing = $this->video(['status' => 'processing']);
        $localWithoutOriginal = $this->video(['bunny_video_id' => null]);

        $this->assertSame('cloudflare', $this->downloads->source($cloudflare));
        $this->assertFalse($this->downloads->canDownload($cloudflare));
        $this->assertFalse($this->downloads->canDownload($processing));
        $this->assertFalse($this->downloads->canDownload($localWithoutOriginal));
        $this->assertTrue($this->downloads->canDownload($this->video()));
    }

    public function test_download_name_cleans_the_title(): void
    {
        $this->assertSame(
            'درس 1 المقدمةالجزء الأول.mp4',
            $this->downloads->downloadName($this->video(['title' => 'درس 1: المقدمة/الجزء "الأول"?']))
        );
        $this->assertSame('Intro.mp4', $this->downloads->downloadName($this->video(['title' => 'Intro. '])));

        $unnamed = $this->video(['title' => '???']);
        $this->assertSame("video-{$unnamed->id}.mp4", $this->downloads->downloadName($unnamed));

        $this->assertSame(154, mb_strlen($this->downloads->downloadName($this->video(['title' => str_repeat('a', 300)]))));
    }

    private function video(array $overrides = []): Video
    {
        $tenant = Tenant::create(['name' => 'Academy', 'plan_tier' => 'free', 'is_active' => true]);

        return Video::create(array_merge([
            'tenant_id' => $tenant->id,
            'title' => 'lesson',
            'status' => 'ready',
            'privacy' => 'public',
            'bunny_video_id' => 'bunny-guid',
        ], $overrides));
    }
}
