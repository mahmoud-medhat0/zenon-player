<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneVideoDownloadsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    public function test_prune_deletes_old_prepared_and_part_files_only(): void
    {
        $this->fileAgedHours('downloads/old.mp4', 25);
        $this->fileAgedHours('downloads/fresh.mp4', 1);
        $this->fileAgedHours('downloads/old.mp4.part', 4);
        $this->fileAgedHours('downloads/fresh.mp4.part', 1);
        $this->fileAgedHours('videos/t/keep.mp4', 100);

        $this->artisan('downloads:prune')->assertSuccessful();

        $disk = Storage::disk('local');
        $disk->assertMissing('downloads/old.mp4');
        $disk->assertMissing('downloads/old.mp4.part');
        $disk->assertExists('downloads/fresh.mp4');
        $disk->assertExists('downloads/fresh.mp4.part');
        $disk->assertExists('videos/t/keep.mp4');
    }

    public function test_prune_is_scheduled_hourly(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'downloads:prune'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
    }

    public function test_prune_succeeds_when_the_downloads_folder_does_not_exist(): void
    {
        $this->artisan('downloads:prune')->assertSuccessful();
    }

    private function fileAgedHours(string $path, int $hours): void
    {
        Storage::disk('local')->put($path, 'bytes');
        touch(Storage::disk('local')->path($path), now()->subHours($hours)->getTimestamp());
    }
}
