<?php

namespace App\Services;

use App\Jobs\PrepareVideoDownload;
use App\Models\Video;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Where an admin's MP4 download of a video stands, and where its file lives.
 *
 * Bunny videos have to be remuxed from HLS first (PrepareVideoDownload), which can take
 * minutes, so the state is kept in cache: none -> preparing -> ready | failed. Videos the
 * local processor handled still have their uploaded MP4 and are always ready.
 */
class VideoDownloadService
{
    public const CACHE_TTL_HOURS = 24;

    public const STALE_PREPARING_HOURS = 2;

    public function source(Video $video): string
    {
        if ($video->cloudflare_uid) {
            return 'cloudflare';
        }

        return $video->bunny_video_id ? 'bunny' : 'local';
    }

    public function canDownload(Video $video): bool
    {
        if ($video->status !== 'ready') {
            return false;
        }

        return match ($this->source($video)) {
            'bunny' => true,
            'local' => $this->hasLocalOriginal($video),
            default => false,
        };
    }

    /**
     * @return array{status: string, error: ?string, progress: ?int}
     */
    public function state(Video $video): array
    {
        if ($this->source($video) === 'local') {
            return $this->result($this->hasLocalOriginal($video) ? 'ready' : 'none');
        }

        $cached = Cache::get($this->cacheKey($video));

        return match ($cached['status'] ?? null) {
            // The file is gone once downloads:prune has run; the admin can prepare it again.
            'ready' => $this->result(is_file($this->preparedPath($video)) ? 'ready' : 'none'),
            // A worker that died mid-job leaves "preparing" behind; let the admin retry.
            // progress stays null until the job has picked the video up.
            'preparing' => ($cached['started_at'] ?? 0) < now()->subHours(self::STALE_PREPARING_HOURS)->getTimestamp()
                ? $this->result('none')
                : $this->result('preparing', null, $cached['progress'] ?? null),
            'failed' => $this->result('failed', $cached['error'] ?? null),
            default => $this->result('none'),
        };
    }

    /**
     * Starts preparing the file unless it is ready or already being prepared.
     * The caller has checked canDownload().
     *
     * @return array{status: string, error: ?string, progress: ?int}
     */
    public function start(Video $video): array
    {
        $state = $this->state($video);

        if (in_array($state['status'], ['ready', 'preparing'], true)) {
            return $state;
        }

        $this->remember($video, ['status' => 'preparing', 'started_at' => now()->getTimestamp()]);

        PrepareVideoDownload::dispatch($video->id);

        return $this->result('preparing');
    }

    /**
     * How many of a tenant's videos are being prepared right now (stale ones excluded).
     * One cache read for all of them.
     */
    public function preparingCount(string $tenantId): int
    {
        $ids = Video::withoutGlobalScope('tenant')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('bunny_video_id')
            ->pluck('id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $staleBefore = now()->subHours(self::STALE_PREPARING_HOURS)->getTimestamp();

        return collect(Cache::many($ids->map(fn ($id) => "video_download:{$id}")->all()))
            ->filter(fn ($state) => ($state['status'] ?? null) === 'preparing' && ($state['started_at'] ?? 0) >= $staleBefore)
            ->count();
    }

    public function readyFilePath(Video $video): ?string
    {
        if ($this->state($video)['status'] !== 'ready') {
            return null;
        }

        return $this->source($video) === 'local'
            ? Storage::disk('local')->path($this->localOriginal($video))
            : $this->preparedPath($video);
    }

    /**
     * The video's title as a file name: characters Windows and browsers reject are
     * removed, Arabic and other letters are kept.
     */
    public function downloadName(Video $video): string
    {
        $name = preg_replace('/[\/\\\\:*?"<>|\x00-\x1F\x7F]/u', '', (string) $video->title) ?? '';
        $name = preg_replace('/\s+/u', ' ', $name) ?? '';
        $name = trim($name, ' .');
        $name = rtrim(mb_substr($name, 0, 150), ' .');

        return ($name === '' ? "video-{$video->id}" : $name).'.mp4';
    }

    public function preparedPath(Video $video): string
    {
        return Storage::disk('local')->path("downloads/{$video->id}.mp4");
    }

    public function partPath(Video $video): string
    {
        return Storage::disk('local')->path("downloads/{$video->id}.mp4.part");
    }

    /**
     * The job has picked the video up: progress starts at 0 and the stale clock restarts,
     * so time spent waiting in the queue does not count against it.
     */
    public function markStarted(Video $video): void
    {
        $this->remember($video, ['status' => 'preparing', 'started_at' => now()->getTimestamp(), 'progress' => 0]);
    }

    public function markProgress(Video $video, int $percent): void
    {
        $cached = Cache::get($this->cacheKey($video), []);

        $this->remember($video, [
            'status' => 'preparing',
            'started_at' => $cached['started_at'] ?? now()->getTimestamp(),
            'progress' => $percent,
        ]);
    }

    public function markReady(Video $video): void
    {
        $this->remember($video, ['status' => 'ready', 'prepared_at' => now()->getTimestamp()]);
    }

    public function markFailed(Video $video, string $error): void
    {
        $this->remember($video, ['status' => 'failed', 'error' => $error]);
    }

    private function hasLocalOriginal(Video $video): bool
    {
        return Storage::disk('local')->exists($this->localOriginal($video));
    }

    private function localOriginal(Video $video): string
    {
        return "videos/{$video->tenant_id}/{$video->id}.mp4";
    }

    private function remember(Video $video, array $state): void
    {
        Cache::put($this->cacheKey($video), $state, now()->addHours(self::CACHE_TTL_HOURS));
    }

    private function cacheKey(Video $video): string
    {
        return "video_download:{$video->id}";
    }

    /**
     * @return array{status: string, error: ?string, progress: ?int}
     */
    private function result(string $status, ?string $error = null, ?int $progress = null): array
    {
        return ['status' => $status, 'error' => $error, 'progress' => $progress];
    }
}
