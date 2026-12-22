<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AdminUserPasswordTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $platform = Tenant::create(['name' => 'Platform']);
        $this->superAdmin = $this->user($platform, User::ROLE_SUPER_ADMIN, 'super@example.com');

        $academy = Tenant::create(['name' => 'Academy']);
        $this->customer = $this->user($academy, User::ROLE_OWNER, 'owner@example.com');
    }

    public function test_admin_can_set_a_new_password(): void
    {
        $this->actingAs($this->superAdmin)->putJson("/api/admin/users/{$this->customer->id}", [
            'name' => 'Owner',
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-123', $this->customer->fresh()->password));
    }

    public function test_blank_password_keeps_the_current_one(): void
    {
        $this->actingAs($this->superAdmin)->putJson("/api/admin/users/{$this->customer->id}", [
            'name' => 'Renamed Owner',
            'password' => '',
            'password_confirmation' => '',
        ])->assertOk();

        $fresh = $this->customer->fresh();
        $this->assertSame('Renamed Owner', $fresh->name);
        $this->assertTrue(Hash::check('old-secret-123', $fresh->password));
    }

    public function test_password_confirmation_must_match(): void
    {
        $this->actingAs($this->superAdmin)->putJson("/api/admin/users/{$this->customer->id}", [
            'password' => 'new-secret-123',
            'password_confirmation' => 'something-else',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check('old-secret-123', $this->customer->fresh()->password));
    }

    public function test_a_regular_admin_cannot_change_a_super_admins_password(): void
    {
        $admin = $this->user(Tenant::create(['name' => 'Ops']), User::ROLE_ADMIN, 'admin@example.com');

        $this->actingAs($admin)->putJson("/api/admin/users/{$this->superAdmin->id}", [
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertForbidden();

        $this->assertTrue(Hash::check('old-secret-123', $this->superAdmin->fresh()->password));
    }

    public function test_changing_the_password_signs_the_user_out_of_browsers_but_keeps_api_tokens(): void
    {
        config(['session.driver' => 'database']);
        $this->customer->forceFill(['remember_token' => 'old-remember-token'])->save();
        $this->customer->createToken('integration');
        $this->sessionRow('customer-browser', $this->customer);
        $this->sessionRow('someone-else', $this->superAdmin);

        $this->actingAs($this->superAdmin)->putJson("/api/admin/users/{$this->customer->id}", [
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'customer-browser']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
        $this->assertNotSame('old-remember-token', $this->customer->fresh()->remember_token);
        // API tokens may belong to a customer's integration; they keep working.
        $this->assertSame(1, $this->customer->tokens()->count());
    }

    public function test_activity_log_records_the_change_without_the_password(): void
    {
        $this->actingAs($this->superAdmin)->putJson("/api/admin/users/{$this->customer->id}", [
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
        ])->assertOk();

        $activity = Activity::where('event', 'user_updated')->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertTrue($activity->properties['password_changed']);
        $this->assertStringNotContainsString('new-secret-123', json_encode($activity->properties));
    }

    private function user(Tenant $tenant, string $role, string $email): User
    {
        return User::create([
            'tenant_id' => $tenant->id,
            'name' => ucfirst($role),
            'email' => $email,
            'password' => 'old-secret-123',
            'role' => $role,
        ]);
    }

    private function sessionRow(string $id, User $user): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->getTimestamp(),
        ]);
    }
}
