<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneVideoDownloadsCommand extends Command
{
    protected $signature = 'downloads:prune';

    protected $description = 'Delete MP4 files prepared for admin downloads after 24 hours, and abandoned part files after 3';

    private const PREPARED_MAX_AGE_HOURS = 24;

    private const PART_MAX_AGE_HOURS = 3;

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $deleted = 0;

        foreach ($disk->files('downloads') as $path) {
            $maxAgeHours = match (true) {
                str_ends_with($path, '.mp4.part') => self::PART_MAX_AGE_HOURS,
                str_ends_with($path, '.mp4') => self::PREPARED_MAX_AGE_HOURS,
                default => null,
            };

            if ($maxAgeHours === null) {
                continue;
            }

            if ($disk->lastModified($path) < now()->subHours($maxAgeHours)->getTimestamp()) {
                $disk->delete($path);
                $deleted++;
            }
        }

        $this->info("Deleted {$deleted} prepared download file(s).");

        return self::SUCCESS;
    }
}
