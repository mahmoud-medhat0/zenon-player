<?php

namespace Tests\Feature;

use App\Jobs\PrepareVideoDownload;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Video;
use App\Services\VideoDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class LibraryVideoDownloadTest extends TestCase
{
    use RefreshDatabase;

    private Plan $plan;

    private Tenant $tenantA;

    private User $owner;

    private User $member;

    private Video $video;

    private Video $otherTenantsVideo;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::fake();

        $this->plan = Plan::create([
            'name' => 'Pro',
            'slug' => 'pro',
            'price_monthly' => 10,
            'price_yearly' => 100,
            'max_users' => 10,
            'max_storage_gb' => 100,
            'max_bandwidth_gb' => 100,
            'max_video_length_sec' => 3600,
            'features' => ['basic_upload', 'video_download'],
            'is_active' => true,
        ]);

        $this->tenantA = Tenant::create(['name' => 'Academy A', 'plan_id' => $this->plan->id, 'plan_tier' => 'pro', 'is_active' => true]);
        $this->owner = $this->user($this->tenantA, User::ROLE_OWNER);
        $this->member = $this->user($this->tenantA, 'user');
        $this->video = $this->video($this->tenantA, 'درس 1');

        $tenantB = Tenant::create(['name' => 'Academy B', 'plan_id' => $this->plan->id, 'plan_tier' => 'pro', 'is_active' => true]);
        $this->otherTenantsVideo = $this->video($tenantB, 'Other');
    }

    public function test_tenant_member_starts_a_prepare_and_gets_the_file(): void
    {
        Queue::fake();
        $id = $this->video->id;

        $this->actingAs($this->member)->postJson("/api/videos/{$id}/download")
            ->assertStatus(202)
            ->assertJsonPath('status', 'preparing')
            ->assertJsonPath('progress', null);
        Queue::assertPushed(PrepareVideoDownload::class, 1);

        Storage::disk('local')->put("downloads/{$id}.mp4", 'mp4');
        app(VideoDownloadService::class)->markReady($this->video);

        $this->actingAs($this->member)->getJson("/api/videos/{$id}/download")
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('url', route('videos.download', $id));

        $file = $this->actingAs($this->member)->get("/videos/{$id}/download/file");
        $file->assertOk()->assertDownload();
        $this->assertSame('mp4', $file->streamedContent());
    }

    public function test_without_the_feature_everything_is_403(): void
    {
        $this->plan->update(['features' => ['basic_upload']]);
        $id = $this->video->id;

        $this->actingAs($this->owner)->getJson("/api/videos/{$id}/download")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/api/videos/{$id}/download")->assertForbidden();
        $this->actingAs($this->owner)->get("/videos/{$id}/download/file")->assertForbidden();
    }

    public function test_start_is_refused_when_bandwidth_is_exhausted(): void
    {
        Queue::fake();
        DB::table('tenant_bandwidth_usages')->insert([
            'tenant_id' => $this->tenantA->id,
            'date' => now('UTC')->toDateString(),
            'bytes' => 101_000_000_000,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->owner)->postJson("/api/videos/{$this->video->id}/download")
            ->assertForbidden()
            ->assertJsonPath('code', 'BANDWIDTH_LIMIT_REACHED');

        Queue::assertNothingPushed();
    }

    public function test_a_tenant_can_prepare_at_most_three_videos_at_once(): void
    {
        Queue::fake();
        $videos = collect(range(1, 4))->map(fn ($i) => $this->video($this->tenantA, "Lesson {$i}"));

        foreach ($videos->take(3) as $video) {
            $this->actingAs($this->owner)->postJson("/api/videos/{$video->id}/download")->assertStatus(202);
        }

        // One academy must not fill the shared queue for everyone else.
        $this->actingAs($this->owner)->postJson("/api/videos/{$videos[3]->id}/download")
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_DOWNLOADS');
        Queue::assertPushed(PrepareVideoDownload::class, 3);

        // Another tenant is not affected, and a finished prepare frees a slot.
        app(VideoDownloadService::class)->markFailed($videos[0], 'x');
        $this->actingAs($this->owner)->postJson("/api/videos/{$videos[3]->id}/download")->assertStatus(202);
    }

    public function test_other_tenants_video_is_404(): void
    {
        $id = $this->otherTenantsVideo->id;

        $this->actingAs($this->owner)->getJson("/api/videos/{$id}/download")->assertNotFound();
        $this->actingAs($this->owner)->postJson("/api/videos/{$id}/download")->assertNotFound();
        $this->actingAs($this->owner)->get("/videos/{$id}/download/file")->assertNotFound();
    }

    public function test_cloudflare_or_unready_video_is_422(): void
    {
        Queue::fake();
        $cloudflare = $this->video($this->tenantA, 'CF', ['bunny_video_id' => null, 'cloudflare_uid' => 'cf-uid']);
        $processing = $this->video($this->tenantA, 'Encoding', ['status' => 'processing']);

        $this->actingAs($this->owner)->postJson("/api/videos/{$cloudflare->id}/download")->assertStatus(422);
        $this->actingAs($this->owner)->postJson("/api/videos/{$processing->id}/download")->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_library_listing_includes_download_columns(): void
    {
        $this->actingAs($this->owner)->getJson('/api/videos?draw=1&start=0&length=10')
            ->assertOk()
            ->assertJsonPath('data.0.can_download', true)
            ->assertJsonPath('data.0.download.status', 'none')
            ->assertJsonPath('data.0.download.progress', null);
    }

    private function user(Tenant $tenant, string $role): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'name' => ucfirst($role),
            'email' => $role.'-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'role' => $role,
        ]);
    }

    private function video(Tenant $tenant, string $title, array $overrides = []): Video
    {
        return Video::withoutGlobalScope('tenant')->create(array_merge([
            'tenant_id' => $tenant->id,
            'title' => $title,
            'status' => 'ready',
            'privacy' => 'public',
            'bunny_video_id' => 'guid-'.Str::random(6),
        ], $overrides));
    }
}
