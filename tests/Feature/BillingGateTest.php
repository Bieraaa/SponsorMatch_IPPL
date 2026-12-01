<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pembelian/paket baru hanya untuk akun `verified` + `active`.
 * Suspended/unsubmitted tetap boleh membaca halaman riwayat, tetapi
 * `can_purchase` bernilai false.
 */
class BillingGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_active_account_can_purchase(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('can_purchase', true));
    }

    public function test_unsubmitted_account_can_read_history_but_cannot_purchase(): void
    {
        $user = User::factory()->unsubmitted()->create();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('can_purchase', false));
    }

    public function test_suspended_account_cannot_open_billing(): void
    {
        $user = User::factory()->suspended()->create();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertRedirect(route('account.status'));
    }

    public function test_banned_account_cannot_open_billing(): void
    {
        $user = User::factory()->banned()->create();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertRedirect(route('account.status'));
    }

    public function test_admin_is_redirected_from_billing(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('billing.index'))
            ->assertRedirect(route('admin.dashboard'));
    }
}
