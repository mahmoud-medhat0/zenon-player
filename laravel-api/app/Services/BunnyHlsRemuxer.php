<?php

namespace App\Services;

use App\Models\Video;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a Bunny Stream video back into a single MP4 file.
 *
 * The library keeps neither the uploaded original nor MP4 renditions, only HLS, so the
 * best file we can hand out is the top HLS rendition with its streams copied into an MP4
 * container (no re-encoding). The pull zone only serves requests carrying one of our
 * domains as the Referer, so ffmpeg is given the same header.
 */
class BunnyHlsRemuxer
{
    /**
     * The URI of the highest-quality variant in an HLS master playlist: highest
     * BANDWIDTH, then tallest RESOLUTION. Bunny lists variants in no particular order.
     */
    public static function pickHighestVariant(string $masterPlaylist): ?string
    {
        $best = null;
        $bestRank = null;
        $pending = null;

        foreach (preg_split('/\r\n|\r|\n/', $masterPlaylist) as $line) {
            $line = trim($line);

            if (str_starts_with($line, '#EXT-X-STREAM-INF:')) {
                $bandwidth = preg_match('/BANDWIDTH=(\d+)/', $line, $m) ? (int) $m[1] : 0;
                $height = preg_match('/RESOLUTION=\d+x(\d+)/', $line, $m) ? (int) $m[1] : 0;
                $pending = [$bandwidth, $height];

                continue;
            }

            if ($pending === null || $line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if ($bestRank === null || $pending > $bestRank) {
                $best = $line;
                $bestRank = $pending;
            }

            $pending = null;
        }

        return $best;
    }

    /**
     * Writes the video's top HLS rendition to $outputPath as an MP4.
     *
     * @throws RuntimeException with a short message an admin can read
     */
    public function remux(Video $video, string $outputPath): void
    {
        $masterUrl = $video->bunnySignedUrl('playlist.m3u8');

        if (! $masterUrl) {
            throw new RuntimeException('Bunny pull zone is not configured');
        }

        $referer = rtrim(config('app.url'), '/').'/';

        $master = Http::withHeaders(['Referer' => $referer])->timeout(30)->get($masterUrl);

        if (! $master->successful()) {
            throw new RuntimeException('Bunny has no playlist for this video');
        }

        $variant = self::pickHighestVariant($master->body());

        if (! $variant) {
            throw new RuntimeException('Bunny playlist lists no renditions');
        }

        $variantUrl = str_starts_with($variant, 'http') ? $variant : $video->bunnySignedUrl($variant);

        $result = Process::timeout(3500)->run([
            config('laravel-ffmpeg.ffmpeg.binaries', 'ffmpeg'),
            '-nostdin', '-y', '-loglevel', 'error',
            '-headers', "Referer: {$referer}\r\n",
            '-i', $variantUrl,
            '-c', 'copy', '-bsf:a', 'aac_adtstoasc', '-movflags', '+faststart',
            // The output ends in .part, which tells ffmpeg nothing about the container.
            '-f', 'mp4',
            $outputPath,
        ]);

        if ($result->failed()) {
            throw new RuntimeException('ffmpeg failed: '.Str::limit(trim($result->errorOutput()), 200));
        }
    }
}
