<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * Admin adalah peran internal:
 *   - hanya dibuat lewat seeder, tidak lewat registrasi publik
 *   - tidak boleh memakai fitur Event Organizer/Perusahaan
 */
class AdminRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_admin_is_redirected_from_main_features_to_admin_dashboard(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('offers.index'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_admin_is_redirected_from_regular_dashboard(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_admin_can_open_admin_dashboard(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk();
    }

    public function test_non_admin_cannot_open_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }

    public function test_admin_cannot_register_through_public_registration(): void
    {
        $response = $this->post(route('register.store'), [
            'role' => 'admin',
            'name' => 'Admin Palsu',
            'email' => 'admin-palsu@test.id',
            'jabatan' => 'Admin',
            'nomor_telepon' => '081234567890',
            'nama_event_organizer' => 'EO Uji',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertSessionHasErrors('role');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'admin-palsu@test.id']);
    }
}
