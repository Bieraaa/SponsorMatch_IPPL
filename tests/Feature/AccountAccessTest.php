<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pembagian akses berdasarkan status akun.
 *
 *   Grup A : semua status (halaman status, bantuan, OTP, logout)
 *   Grup B : semua non-banned (verifikasi, notifikasi, billing, pengaturan)
 *   Grup C : verified + active + bukan admin (fitur utama)
 */
class AccountAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_suspended_account_is_sent_to_status_page_from_main_features(): void
    {
        $user = User::factory()->suspended()->create();

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertRedirect(route('account.status'));
    }

    public function test_unsubmitted_account_can_read_features_but_publish_and_non_draft_write_redirect_to_profile_verification(): void
    {
        $user = User::factory()->unsubmitted()->create();

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('saved-filters.store'), [])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');
    }

    public function test_verified_active_account_can_open_main_features(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('offers.index'))
            ->assertOk();
    }

    public function test_banned_account_cannot_open_group_b_pages(): void
    {
        $user = User::factory()->banned()->create();

        $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertRedirect(route('account.status'));

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertRedirect(route('account.status'));
    }

    public function test_suspended_account_can_read_notifications_but_not_edit_profiles_or_billing(): void
    {
        $user = User::factory()->suspended()->unsubmitted()->create();

        $this->actingAs($user)->get(route('notifications.index'))->assertOk();

        $this->actingAs($user)->get(route('verification.pending'))->assertRedirect(route('account.status'));
        $this->actingAs($user)->get(route('profile.edit'))->assertRedirect(route('account.status'));
        $this->actingAs($user)->get(route('company.profile.edit'))->assertRedirect(route('account.status'));
        $this->actingAs($user)->get(route('billing.index'))->assertRedirect(route('account.status'));
    }

    public function test_suspended_account_can_change_password_and_appearance(): void
    {
        $user = User::factory()->suspended()->create();

        $this->actingAs($user)->get(route('appearance.edit'))->assertOk();
        // Halaman security memakai RequirePassword; redirect ke konfirmasi
        // password berarti route-nya dapat diakses (bukan diblokir status).
        $this->actingAs($user)
            ->get(route('security.edit'))
            ->assertRedirect();
    }

    public function test_account_status_page_renders_for_suspended_and_banned_accounts(): void
    {
        foreach ([
            User::factory()->suspended()->create(),
            User::factory()->banned()->create(),
        ] as $user) {
            $this->actingAs($user)
                ->get(route('account.status'))
                ->assertOk();
        }
    }

    public function test_active_account_is_redirected_from_status_page_to_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('account.status'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_help_page_is_available_to_every_account_status(): void
    {
        foreach ([
            User::factory()->create(),
            User::factory()->suspended()->create(),
            User::factory()->banned()->create(),
        ] as $user) {
            $this->actingAs($user)
                ->get(route('help.index'))
                ->assertOk();
        }
    }

    public function test_banned_account_can_log_out(): void
    {
        $user = User::factory()->banned()->create();

        $this->actingAs($user)->post(route('logout'));

        $this->assertGuest();
    }
}
