<?php

namespace Tests\Feature;

use App\Models\Video;
use App\Services\BunnyHlsRemuxer;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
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
        Http::fake(['https://vz.test/bunny-guid/playlist.m3u8*' => Http::response(self::MASTER)]);
        Process::fake();

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');

        Http::assertSent(fn (HttpRequest $request) => $request->header('Referer') === ['https://player.test/']);

        Process::assertRan(function ($process) {
            $cmd = $process->command;
            $input = $cmd[array_search('-i', $cmd) + 1];

            return $cmd[0] === 'ffmpeg'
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
        Http::fake(['https://vz.test/bunny-guid/playlist.m3u8*' => Http::response(self::MASTER)]);
        Process::fake(['*' => Process::result(output: '', errorOutput: 'Server returned 403', exitCode: 1)]);

        $this->expectException(RuntimeException::class);

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
    }

    public function test_remux_throws_when_the_pull_zone_is_not_configured(): void
    {
        config(['video.bunny.pull_zone' => null]);
        Http::fake();
        Process::fake();

        $this->expectException(RuntimeException::class);

        app(BunnyHlsRemuxer::class)->remux($this->video(), '/tmp/x/out.mp4.part');
    }

    private function video(): Video
    {
        return new Video(['bunny_video_id' => 'bunny-guid']);
    }
}
