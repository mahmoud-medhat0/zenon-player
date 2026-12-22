<?php

namespace App\Jobs;

use App\Models\Video;
use App\Services\BunnyHlsRemuxer;
use App\Services\VideoDownloadService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Builds the MP4 an admin asked to download from the video's top Bunny HLS rendition.
 *
 * It carries the video id rather than the model: the tenant global scope would hide the
 * model when a synchronous queue restores it under an admin's session.
 *
 * There is deliberately no failed() hook. The database queue re-reserves a job after
 * retry_after (90s), and with tries = 1 that second reservation only calls failed() while
 * this run may still be writing the part file. All cleanup happens in handle().
 */
class PrepareVideoDownload implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;

    public $timeout = 3600;

    // Matches VideoDownloadService::STALE_PREPARING_HOURS, so a retry after a dead worker
    // is not blocked by a lock nobody will release.
    public $uniqueFor = 7200;

    public function __construct(public string $videoId)
    {
    }

    public function uniqueId(): string
    {
        return $this->videoId;
    }

    public function handle(VideoDownloadService $downloads, BunnyHlsRemuxer $remuxer): void
    {
        $video = Video::withoutGlobalScope('tenant')->find($this->videoId);

        if (! $video) {
            return;
        }

        // The worker may run as a different OS user from the web server, which has to read
        // the file. The local disk would create the folder private (0700), so set it here.
        $directory = Storage::disk('local')->path('downloads');
        File::ensureDirectoryExists($directory, 0755);
        @chmod($directory, 0755);

        $part = $downloads->partPath($video);
        $final = $downloads->preparedPath($video);
        $this->deleteFile($part);

        $downloads->markStarted($video);

        try {
            $remuxer->remux($video, $part, fn (int $percent) => $downloads->markProgress($video, $percent));

            clearstatcache(true, $part);

            if (! is_file($part) || filesize($part) === 0) {
                throw new RuntimeException('ffmpeg produced no file');
            }

            if (! rename($part, $final)) {
                throw new RuntimeException('Could not move the prepared file into place');
            }

            @chmod($final, 0644);

            $downloads->markReady($video);
        } catch (Throwable $e) {
            $this->deleteFile($part);
            $downloads->markFailed($video, Str::limit($e->getMessage(), 200));

            Log::warning("Preparing the download of video {$video->id} failed: {$e->getMessage()}");
        }
    }

    private function deleteFile(string $path): void
    {
        clearstatcache(true, $path);

        if (is_file($path)) {
            unlink($path);
        }
    }
}
