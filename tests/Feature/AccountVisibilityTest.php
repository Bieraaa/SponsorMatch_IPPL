<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Akun yang tidak boleh muncul di pencarian, rekomendasi, atau profil publik:
 * belum terverifikasi, suspended, dan banned.
 */
class AccountVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_only_returns_verified_active_accounts(): void
    {
        $viewer = User::factory()->create();

        $visible = User::factory()->company()->create(['name' => 'Akun Tampil']);
        CompanyProfile::create([
            'idUser' => $visible->id,
            'companyName' => 'Akun Tampil',
        ]);

        foreach ([
            User::factory()->company()->unsubmitted()->create(['name' => 'Akun Belum']),
            User::factory()->company()->suspended()->create(['name' => 'Akun Suspended']),
            User::factory()->company()->banned()->create(['name' => 'Akun Banned']),
        ] as $hidden) {
            CompanyProfile::create([
                'idUser' => $hidden->id,
                'companyName' => $hidden->name,
            ]);
        }

        $this->actingAs($viewer)
            ->getJson(route('search', ['q' => 'Akun']))
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.id', $visible->id);
    }

    public function test_company_profile_of_suspended_account_is_not_publicly_visible(): void
    {
        $viewer = User::factory()->create();
        $company = User::factory()->company()->suspended()->create();

        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Ditangguhkan',
        ]);

        $this->actingAs($viewer)
            ->get(route('companies.show', $company->id))
            ->assertNotFound();
    }

    public function test_visibility_rules_are_consistent(): void
    {
        $viewer = User::factory()->create();
        $verified = User::factory()->create();
        $unsubmitted = User::factory()->unsubmitted()->create();
        $suspended = User::factory()->suspended()->create();
        $banned = User::factory()->banned()->create();

        $this->assertTrue($verified->isVisibleAccount());
        $this->assertTrue($verified->canBeViewedBy($viewer));

        foreach ([$unsubmitted, $suspended, $banned] as $hidden) {
            $this->assertFalse($hidden->isVisibleAccount());
            $this->assertFalse($hidden->canBeViewedBy($viewer));

            // Pemilik tetap bisa melihat profilnya sendiri.
            $this->assertTrue($hidden->canBeViewedBy($hidden));
        }
    }

    public function test_visible_account_and_company_profile_pages_render_for_visitors(): void
    {
        $eo = User::factory()->create(['name' => 'EO Terbuka']);
        $company = User::factory()->company()->create(['name' => 'Perusahaan Terbuka']);
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Terbuka Jaya',
        ]);

        $this->actingAs($company)
            ->get(route('accounts.show', $eo))
            ->assertOk();

        $this->actingAs($eo)
            ->get(route('companies.show', $company->id))
            ->assertOk();
    }
}
