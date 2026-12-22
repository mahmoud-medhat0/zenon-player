<?php

namespace Tests\Feature;

use App\Jobs\PrepareVideoDownload;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Video;
use App\Services\BunnyHlsRemuxer;
use App\Services\VideoDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class PrepareVideoDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_job_writes_the_file_and_marks_ready(): void
    {
        $video = $this->video();
        $this->remuxWrites('mp4-bytes');

        $this->runJob($video);

        Storage::disk('local')->assertExists("downloads/{$video->id}.mp4");
        Storage::disk('local')->assertMissing("downloads/{$video->id}.mp4.part");
        $this->assertSame('mp4-bytes', Storage::disk('local')->get("downloads/{$video->id}.mp4"));
        $this->assertSame('ready', app(VideoDownloadService::class)->state($video)['status']);
    }

    public function test_job_marks_failed_and_removes_the_part_file_when_remux_throws(): void
    {
        $video = $this->video();
        $this->mock(BunnyHlsRemuxer::class, function ($mock) {
            $mock->shouldReceive('remux')->andReturnUsing(function ($video, string $path) {
                $this->writeFile($path, 'partial');

                throw new RuntimeException('Bunny has no playlist for this video');
            });
        });

        $this->runJob($video);

        $this->assertSame(
            ['status' => 'failed', 'error' => 'Bunny has no playlist for this video', 'progress' => null],
            app(VideoDownloadService::class)->state($video)
        );
        Storage::disk('local')->assertMissing("downloads/{$video->id}.mp4");
        Storage::disk('local')->assertMissing("downloads/{$video->id}.mp4.part");
    }

    public function test_job_fails_when_remux_produced_no_file(): void
    {
        $video = $this->video();
        $this->mock(BunnyHlsRemuxer::class, fn ($mock) => $mock->shouldReceive('remux'));

        $this->runJob($video);

        $this->assertSame('failed', app(VideoDownloadService::class)->state($video)['status']);
        Storage::disk('local')->assertMissing("downloads/{$video->id}.mp4");
    }

    public function test_job_finds_the_video_while_an_admin_of_another_tenant_is_logged_in(): void
    {
        $video = $this->video();
        $platform = Tenant::create(['name' => 'Platform']);
        $admin = User::create([
            'tenant_id' => $platform->id,
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role' => User::ROLE_ADMIN,
        ]);
        $this->actingAs($admin);
        $this->remuxWrites('mp4-bytes');

        // phpunit.xml runs the queue synchronously, so this serializes and restores the job
        // while the admin's session is active.
        PrepareVideoDownload::dispatch($video->id);

        $this->assertSame('ready', app(VideoDownloadService::class)->state($video)['status']);
    }

    public function test_job_records_progress_while_remuxing(): void
    {
        $video = $this->video();
        $seenWhileRunning = null;

        $this->mock(BunnyHlsRemuxer::class, function ($mock) use (&$seenWhileRunning) {
            $mock->shouldReceive('remux')->andReturnUsing(function ($video, string $path, ?callable $onProgress) use (&$seenWhileRunning) {
                $onProgress(30);
                $seenWhileRunning = app(VideoDownloadService::class)->state($video);
                $this->writeFile($path, 'mp4-bytes');
            });
        });

        $this->runJob($video);

        $this->assertSame(['status' => 'preparing', 'error' => null, 'progress' => 30], $seenWhileRunning);
        $this->assertSame('ready', app(VideoDownloadService::class)->state($video)['status']);
    }

    public function test_prepared_file_and_folder_are_readable_by_the_web_server_user(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permissions');
        }

        // The worker may run as a different user from PHP-FPM, which must still see the file.
        $video = $this->video();
        $this->remuxWrites('mp4-bytes');

        $this->runJob($video);

        $this->assertSame('755', decoct(fileperms(Storage::disk('local')->path('downloads')) & 0777));
        $this->assertSame('644', decoct(fileperms(Storage::disk('local')->path("downloads/{$video->id}.mp4")) & 0777));
    }

    public function test_a_folder_it_cannot_create_marks_the_download_failed_instead_of_leaving_it_queued(): void
    {
        // A file where the downloads folder should be makes mkdir fail, like a permission
        // problem would; the admin must see a failure, not "waiting" for two hours.
        Storage::disk('local')->put('downloads', 'not a folder');
        $video = $this->video();
        $this->remuxWrites('mp4-bytes');

        $this->runJob($video);

        $state = app(VideoDownloadService::class)->state($video);
        $this->assertSame('failed', $state['status']);
        $this->assertSame('Could not prepare the downloads folder on the server', $state['error']);
    }

    public function test_existing_folder_permissions_are_only_widened(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX permissions');
        }

        // A group-writable, setgid storage folder must stay that way, or the scheduler
        // (another group member) could no longer prune the files.
        $directory = Storage::disk('local')->path('downloads');
        mkdir($directory, 0700, true);
        chmod($directory, 02775);
        $video = $this->video();
        $this->remuxWrites('mp4-bytes');

        $this->runJob($video);

        clearstatcache();
        $this->assertSame('2775', decoct(fileperms($directory) & 07777));
    }

    public function test_job_has_no_failed_hook(): void
    {
        // The database queue re-reserves a job after retry_after (90s). With tries = 1 that
        // second reservation only calls failed(), while the first run may still be writing
        // the part file, so all cleanup has to stay inside handle().
        $this->assertTrue(class_exists(PrepareVideoDownload::class));
        $this->assertFalse(method_exists(PrepareVideoDownload::class, 'failed'));
    }

    private function runJob(Video $video): void
    {
        (new PrepareVideoDownload($video->id))->handle(
            app(VideoDownloadService::class),
            app(BunnyHlsRemuxer::class)
        );
    }

    private function remuxWrites(string $bytes): void
    {
        $this->mock(BunnyHlsRemuxer::class, function ($mock) use ($bytes) {
            $mock->shouldReceive('remux')->andReturnUsing(fn ($video, string $path) => $this->writeFile($path, $bytes));
        });
    }

    private function writeFile(string $path, string $bytes): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $bytes);
    }

    private function video(): Video
    {
        $tenant = Tenant::create(['name' => 'Academy', 'plan_tier' => 'free', 'is_active' => true]);

        return Video::create([
            'tenant_id' => $tenant->id,
            'title' => 'lesson',
            'status' => 'ready',
            'privacy' => 'public',
            'bunny_video_id' => 'bunny-guid',
        ]);
    }
}
