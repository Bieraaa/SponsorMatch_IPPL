<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Direktori akun admin: melihat seluruh akun publik (perusahaan & EO)
 * dan menyaringnya berdasarkan peran maupun kata kunci.
 */
class AdminUserDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_user_directory_with_company_and_eo(): void
    {
        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->create([
            'name' => 'Budi Santoso',
            'email' => 'budi@example.test',
        ]);
        $eo = User::factory()->create([
            'name' => 'Rina Pratama',
            'email' => 'rina@example.test',
        ]);

        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'Nusantara Energi',
            'industry' => 'Energi Terbarukan',
        ]);
        EoProfile::create([
            'idUser' => $eo->id,
            'eo_name' => 'Kreativa Event',
            'eo_field' => 'Festival Musik',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/users/Index')
                ->where('filters.role', 'all')
                ->where('filters.search', '')
                ->where('counts.all', 2)
                ->where('counts.sponsor', 1)
                ->where('counts.eo', 1)
                ->has('users.data', 2)
                ->where('users.data.0.id', $eo->id)
                ->where('users.data.0.organization_name', 'Kreativa Event')
                ->where('users.data.0.role_label', 'Event Organizer')
                ->where('users.data.1.id', $company->id)
                ->where('users.data.1.organization_name', 'Nusantara Energi')
                ->where('users.data.1.role_label', 'Perusahaan'));
    }

    public function test_filter_company_only_returns_company_accounts(): void
    {
        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->create();
        User::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['role' => 'sponsor']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.role', 'sponsor')
                ->has('users.data', 1)
                ->where('users.data.0.id', $company->id)
                ->where('users.data.0.role', 'sponsor'));
    }

    public function test_filter_event_organizer_only_returns_eo_accounts(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->company()->create();
        $eo = User::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['role' => 'eo']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.role', 'eo')
                ->has('users.data', 1)
                ->where('users.data.0.id', $eo->id)
                ->where('users.data.0.role', 'eo'));
    }

    public function test_search_matches_company_and_eo_organization_names(): void
    {
        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->create();
        $eo = User::factory()->create();

        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'Nusantara Energi',
        ]);
        EoProfile::create([
            'idUser' => $eo->id,
            'eo_name' => 'Kreativa Event',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['search' => 'Nusantara']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.search', 'Nusantara')
                ->has('users.data', 1)
                ->where('users.data.0.id', $company->id));

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['search' => 'Kreativa']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 1)
                ->where('users.data.0.id', $eo->id));
    }

    public function test_search_matches_account_name_and_email(): void
    {
        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->create([
            'name' => 'Budi Santoso',
            'email' => 'budi@example.test',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index', ['search' => 'budi@example.test']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 1)
                ->where('users.data.0.id', $company->id));
    }

    public function test_admin_accounts_are_not_listed_in_user_directory(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->company()->create();

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('users.data', 1)
                ->where('counts.all', 1)
                ->where('counts.sponsor', 1)
                ->where('counts.eo', 0));
    }

    public function test_directory_does_not_expose_sensitive_identity_data(): void
    {
        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->create();

        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'Nusantara Energi',
            'npwp' => '12.345.678.9-012.000',
            'nib' => '1234567890123',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('users.data.0.npwp')
                ->missing('users.data.0.nib')
                ->missing('users.data.0.password')
                ->missing('users.data.0.identity_numbers')
                ->where('users.data.0.organization_name', 'Nusantara Energi'));
    }

    public function test_non_admin_cannot_open_user_directory(): void
    {
        $user = User::factory()->company()->create();

        $this->actingAs($user)
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.users.index'))
            ->assertRedirect(route('login'));
    }
}
