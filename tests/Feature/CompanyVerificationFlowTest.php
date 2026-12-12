<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Alur akun perusahaan setelah registrasi:
 *
 * - Tetap bisa masuk dashboard dan membuka halaman fitur (mode lihat saja).
 * - Semua aksi tulis diblokir sampai admin menyetujui verifikasi.
 * - Halaman Profil menjadi pintu masuk untuk menyelesaikan verifikasi.
 */
class CompanyVerificationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_unverified_company_can_open_the_dashboard(): void
    {
        $company = User::factory()->company()->unsubmitted()->create();

        $this->actingAs($company)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard/Index')
                ->where('companyDashboard.can_use_features', false));
    }

    public function test_unverified_company_can_browse_main_feature_pages(): void
    {
        $company = User::factory()->company()->unsubmitted()->create();

        foreach ([
            route('offers.index'),
            route('company.campaigns.index'),
            route('company.recommendations.index'),
            route('sponsor.proposals.index'),
        ] as $url) {
            $this->actingAs($company)->get($url)->assertOk();
        }
    }

    public function test_unverified_company_cannot_perform_write_actions(): void
    {
        $company = User::factory()->company()->unsubmitted()->create();

        foreach ([
            route('company.campaigns.store'),
            route('proposals.store'),
        ] as $url) {
            $this->actingAs($company)
                ->post($url, [])
                ->assertRedirect(route('verification.pending'));
        }
    }

    public function test_verified_company_reaches_write_validation_instead_of_verification_redirect(): void
    {
        $company = User::factory()->company()->create();

        $response = $this->actingAs($company)
            ->post(route('company.campaigns.store'), []);

        $response->assertSessionHasErrors('title');
        $this->assertNotSame(
            route('verification.pending'),
            $response->headers->get('Location'),
        );
    }

    public function test_unverified_company_login_lands_on_dashboard(): void
    {
        $company = User::factory()->company()->unsubmitted()->create();

        $this->post(route('login.store'), [
            'email' => $company->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($company);
    }

    public function test_unverified_eo_login_still_lands_on_verification_page(): void
    {
        $eo = User::factory()->unsubmitted()->create();

        $this->post(route('login.store'), [
            'email' => $eo->email,
            'password' => 'password',
        ])->assertRedirect(route('verification.pending'));

        $this->assertAuthenticatedAs($eo);
    }
}
