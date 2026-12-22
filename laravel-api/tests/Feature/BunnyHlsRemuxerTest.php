<?php

namespace Tests\Feature;

use App\Models\Video;
use App\Services\BunnyHlsRemuxer;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;

class BunnyHlsRemuxerTest extends TestCase
{
    private const MASTER = <<<'M3U8'
#EXTM3U
#EXT-X-STREAM-INF:BANDWIDTH=800000,RESOLUTION=640x360
360p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=1142664,RESOLUTION=900x480
480p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=1940912,RESOLUTION=1350x720
720p/video.m3u8
#EXT-X-STREAM-INF:BANDWIDTH=486920,RESOLUTION=450x240
240p/video.m3u8
M3U8;

    private const VARIANT = "#EXTM3U\n#EXT-X-TARGETDURATION:60\n#EXTINF:60.0,\nvideo0.ts\n#EXTINF:40.0,\nvideo1.ts\n#EXT-X-ENDLIST\n";

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'video.bunny.pull_zone' => 'vz.test',
            'video.bunny.security_key' => 'secret',
            'app.url' => 'https://player.test',
        ]);
    }

    public function test_picks_the_highest_bandwidth_variant_from_an_unordered_master(): void
    {
        $this->assertSame('720p/video.m3u8', BunnyHlsRemuxer::pickHighestVariant(self::MASTER));
    }

    public function test_a_bandwidth_tie_goes_to_the_taller_resolution(): void
    {
        $master = "#EXTM3U\n"
            ."#EXT-X-STREAM-INF:BANDWIDTH=1000,RESOLUTION=640x360\na.m3u8\n"
            ."#EXT-X-STREAM-INF:BANDWIDTH=1000,RESOLUTION=1280x720\nb.m3u8\n";

        $this->assertSame('b.m3u8', BunnyHlsRemuxer::pickHighestVariant($master));
    }

    public function test_returns_null_when_the_playlist_has_no_variants(): void
    {
        $this->assertNull(BunnyHlsRemuxer::pickHighestVariant('<html>404</html>'));
    }

    public function test_remux_fetches_the_master_with_our_referer_and_runs_ffmpeg_on_the_top_variant(): void
    {
        $this->fakeBunny();
        Process::fake();

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');

        Http::assertSent(fn (HttpRequest $request) => $request->header('Referer') === ['https://player.test/']);

        Process::assertRan(function ($process) {
            $cmd = $process->command;
            $input = $cmd[array_search('-i', $cmd) + 1];

            return $cmd[0] === 'ffmpeg'
                // Skipped segments are only reported at warning level.
                && $cmd[array_search('-loglevel', $cmd) + 1] === 'warning'
                && in_array("Referer: https://player.test/\r\n", $cmd, true)
                && str_starts_with($input, 'https://vz.test/bunny-guid/720p/video.m3u8')
                && in_array('copy', $cmd, true)
                && in_array('aac_adtstoasc', $cmd, true)
                && $cmd[array_search('-f', $cmd) + 1] === 'mp4'
                && end($cmd) === '/tmp/x/out.mp4.part';
        });
    }

    public function test_remux_throws_when_bunny_has_no_playlist(): void
    {
        Http::fake(['*' => Http::response('nope', 404)]);
        Process::fake();

        try {
            app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
        } catch (RuntimeException) {
            Process::assertNothingRan();

            return;
        }

        $this->fail('expected RuntimeException');
    }

    public function test_remux_throws_when_ffmpeg_fails(): void
    {
        $this->fakeBunny();
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Server returned 403', exitCode: 1)]);

        $this->expectException(RuntimeException::class);

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
    }

    public function test_remux_throws_when_ffmpeg_skips_a_segment_but_exits_zero(): void
    {
        // ffmpeg's HLS reader skips a segment it cannot fetch, logs a warning and still
        // exits 0, leaving a file with a gap in it.
        $this->fakeBunny();
        Process::fake(['*' => Process::result(
            output: '',
            errorOutput: "[in#0/hls @ 0x1] Failed to open segment 12 of playlist 0\n"
                ."[in#0/hls @ 0x1] Segment 12 of playlist 0 failed too many times, skipping\n",
            exitCode: 0,
        )]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Bunny did not serve every part of the video');

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
    }

    public function test_remux_tolerates_harmless_ffmpeg_warnings(): void
    {
        $this->fakeBunny();
        Process::fake(['*' => Process::result(output: '', errorOutput: "[mp4 @ 0x1] Non-monotonous DTS in output stream\n", exitCode: 0)]);

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');

        Process::assertRan(fn () => true);
    }

    public function test_ffmpeg_failure_logs_the_full_error_and_reports_a_short_message(): void
    {
        $this->fakeBunny();
        $stderr = 'https://vz.test/bunny-guid/720p/video0.ts?token=abc: Server returned 403 Forbidden (access denied)';
        Process::fake(['*' => Process::result(output: '', errorOutput: $stderr, exitCode: 1)]);
        Log::spy();

        try {
            app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
            $this->fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            // The admin sees a readable sentence, not ffmpeg's output with signed URLs in it.
            $this->assertSame('ffmpeg could not build the file', $e->getMessage());
        }

        Log::shouldHaveReceived('warning')->withArgs(
            // Process::result() appends a newline to the fake output.
            fn (string $message, array $context = []) => trim($context['stderr'] ?? '') === $stderr
        );
    }

    public function test_remux_throws_when_the_pull_zone_is_not_configured(): void
    {
        config(['video.bunny.pull_zone' => null]);
        Http::fake();
        Process::fake();

        $this->expectException(RuntimeException::class);

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
    }

    public function test_progress_percent_reads_the_last_out_time_in_a_chunk(): void
    {
        $this->assertSame(50, BunnyHlsRemuxer::progressPercent("out_time_us=10000000\nprogress=continue\nout_time_us=50000000\n", 100.0));
        $this->assertNull(BunnyHlsRemuxer::progressPercent("progress=continue\n", 100.0));
        // A partial line split across chunks must not parse as a smaller number.
        $this->assertNull(BunnyHlsRemuxer::progressPercent('out_time_u', 100.0));
        $this->assertSame(99, BunnyHlsRemuxer::progressPercent("out_time_us=200000000\n", 100.0));
        $this->assertNull(BunnyHlsRemuxer::progressPercent("out_time_us=5\n", 0.0));
        // ffmpeg before 4.1 only prints out_time_ms, which (despite its name) is microseconds too.
        $this->assertSame(50, BunnyHlsRemuxer::progressPercent("out_time_ms=50000000\n", 100.0));
    }

    public function test_remux_reports_progress_against_the_playlist_duration(): void
    {
        $this->fakeBunny();
        // One output chunk per line, the way ffmpeg's progress reaches the handler over time.
        Process::fake(['*' => Process::describe()->output([
            'out_time_us=25000000', 'progress=continue',
            'out_time_us=50000000', 'progress=continue',
            'out_time_us=50000000', 'progress=end',
        ])]);

        $seen = [];
        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part', function (int $percent) use (&$seen) {
            $seen[] = $percent;
        });

        // The rendition playlist lists 60s + 40s, so 25s and 50s are 25% and 50%; a repeat is not reported.
        $this->assertSame([25, 50], $seen);
        Process::assertRan(fn ($process) => in_array('-progress', $process->command, true)
            && in_array('pipe:1', $process->command, true)
            && in_array('-nostats', $process->command, true));
    }

    public function test_remux_throws_when_the_rendition_playlist_is_missing(): void
    {
        Http::fake([
            'https://vz.test/bunny-guid/playlist.m3u8*' => Http::response(self::MASTER),
            '*' => Http::response('nope', 404),
        ]);
        Process::fake();

        try {
            app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
        } catch (RuntimeException) {
            Process::assertNothingRan();

            return;
        }

        $this->fail('expected RuntimeException');
    }

    private function fakeBunny(): void
    {
        Http::fake([
            'https://vz.test/bunny-guid/playlist.m3u8*' => Http::response(self::MASTER),
            'https://vz.test/bunny-guid/720p/video.m3u8*' => Http::response(self::VARIANT),
        ]);
    }

    private function video(): Video
    {
        return new Video(['bunny_video_id' => 'bunny-guid']);
    }
}
