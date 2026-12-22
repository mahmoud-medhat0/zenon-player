<?php

namespace Tests\Feature;

use App\Jobs\PrepareVideoDownload;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Video;
use App\Services\VideoDownloadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminVideoDownloadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private Tenant $tenantB;

    private Video $cfClip;

    private Video $lessonA;

    private Video $arabicLesson;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        // The admin sits in its own tenant, so every lookup below has to get past the
        // tenant scope that filters videos by the logged-in user's tenant.
        $this->admin = $this->user(Tenant::create(['name' => 'Platform']), User::ROLE_ADMIN);

        $this->tenantB = Tenant::create(['name' => 'Academy B']);
        $this->owner = $this->user($this->tenantB, User::ROLE_OWNER);

        $this->cfClip = $this->video($this->tenantB, 'CF clip', ['bunny_video_id' => null, 'cloudflare_uid' => 'cf-uid'], now()->subDays(2));
        $this->lessonA = $this->video($this->tenantB, 'Lesson A', [], now()->subDay());
        $this->arabicLesson = $this->video($this->tenantB, 'درس 1', [], now());

        $this->video(Tenant::create(['name' => 'Academy C']), 'Other tenant video', [], now());
    }

    public function test_regular_user_gets_403_everywhere(): void
    {
        $id = $this->lessonA->id;

        $this->actingAs($this->owner)->getJson("/api/admin/tenants/{$this->tenantB->id}/videos")->assertForbidden();
        $this->actingAs($this->owner)->getJson("/api/admin/videos/{$id}/download")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/api/admin/videos/{$id}/download")->assertForbidden();
        $this->actingAs($this->owner)->get("/admin/videos/{$id}/download/file")->assertForbidden();
    }

    public function test_admin_lists_only_that_tenants_videos_newest_first(): void
    {
        $response = $this->actingAs($this->admin)->getJson("/api/admin/tenants/{$this->tenantB->id}/videos");

        $response->assertOk()
            ->assertJsonCount(3, 'videos')
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('videos.0.title', 'درس 1')
            ->assertJsonPath('videos.0.source', 'bunny')
            ->assertJsonPath('videos.0.can_download', true)
            ->assertJsonPath('videos.0.download.status', 'none')
            ->assertJsonPath('videos.2.title', 'CF clip')
            ->assertJsonPath('videos.2.source', 'cloudflare')
            ->assertJsonPath('videos.2.can_download', false);

        $this->actingAs($this->admin)
            ->getJson("/api/admin/tenants/{$this->tenantB->id}/videos?search=Lesson")
            ->assertOk()
            ->assertJsonCount(1, 'videos')
            ->assertJsonPath('videos.0.title', 'Lesson A');
    }

    public function test_unknown_tenant_is_404(): void
    {
        $this->actingAs($this->admin)->getJson('/api/admin/tenants/'.Str::uuid().'/videos')->assertNotFound();
    }

    public function test_post_starts_preparing_then_reports_ready_with_url(): void
    {
        Queue::fake();
        $id = $this->lessonA->id;

        $this->actingAs($this->admin)->postJson("/api/admin/videos/{$id}/download")
            ->assertStatus(202)
            ->assertJsonPath('status', 'preparing');
        $this->actingAs($this->admin)->postJson("/api/admin/videos/{$id}/download")->assertStatus(202);

        Queue::assertPushed(PrepareVideoDownload::class, 1);

        Storage::disk('local')->put("downloads/{$id}.mp4", 'mp4');
        app(VideoDownloadService::class)->markReady($this->lessonA);

        $this->actingAs($this->admin)->getJson("/api/admin/videos/{$id}/download")
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('url', route('admin.videos.download', $id));

        $this->actingAs($this->admin)->postJson("/api/admin/videos/{$id}/download")
            ->assertOk()
            ->assertJsonPath('status', 'ready');
    }

    public function test_post_rejects_videos_that_cannot_be_downloaded(): void
    {
        Queue::fake();
        $processing = $this->video($this->tenantB, 'Still encoding', ['status' => 'processing'], now());

        $this->actingAs($this->admin)->postJson("/api/admin/videos/{$this->cfClip->id}/download")->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/admin/videos/{$processing->id}/download")->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_file_route_serves_the_prepared_file_named_after_the_title(): void
    {
        $id = $this->arabicLesson->id;
        Storage::disk('local')->put("downloads/{$id}.mp4", 'mp4-bytes');
        app(VideoDownloadService::class)->markReady($this->arabicLesson);

        $response = $this->actingAs($this->admin)->get("/admin/videos/{$id}/download/file");

        $response->assertOk()->assertDownload();
        // Browsers take the UTF-8 filename*; the plain filename= is an ASCII fallback
        // (and the only part assertDownload('name') reads).
        $this->assertStringContainsString(
            "filename*=utf-8''".rawurlencode('درس 1.mp4'),
            $response->headers->get('Content-Disposition')
        );
        $this->assertSame('mp4-bytes', $response->streamedContent());
    }

    public function test_file_route_is_404_when_nothing_is_ready(): void
    {
        $this->actingAs($this->admin)->get("/admin/videos/{$this->lessonA->id}/download/file")->assertNotFound();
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

    private function video(Tenant $tenant, string $title, array $overrides, $createdAt): Video
    {
        $video = Video::withoutGlobalScope('tenant')->create(array_merge([
            'tenant_id' => $tenant->id,
            'title' => $title,
            'status' => 'ready',
            'privacy' => 'public',
            'bunny_video_id' => 'guid-'.Str::random(6),
        ], $overrides));

        $video->forceFill(['created_at' => $createdAt])->save();

        return $video;
    }
}
