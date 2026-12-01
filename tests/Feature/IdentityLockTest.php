<?php

namespace Tests\Feature;

use App\Enums\VerificationStatus;
use App\Models\CompanyProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Field identitas dikunci di backend:
 *   - terkunci saat `verified` dan `pending`
 *   - masih bisa diubah saat `unsubmitted`, `revision`, `rejected`
 */
class IdentityLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_account_cannot_change_name(): void
    {
        $user = User::factory()->create(['name' => 'Nama Lama']);

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.update'), ['name' => 'Nama Baru']);

        $response
            ->assertSessionHasErrors('name')
            ->assertRedirect(route('profile.edit'));

        $this->assertSame('Nama Lama', $user->refresh()->name);
    }

    public function test_pending_account_cannot_change_name(): void
    {
        $user = User::factory()->create([
            'name' => 'Nama Lama',
            'verification_status' => VerificationStatus::Pending->value,
        ]);

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.update'), ['name' => 'Nama Baru']);

        $response->assertSessionHasErrors('name');

        $this->assertSame('Nama Lama', $user->refresh()->name);
    }

    public function test_editable_statuses_can_change_name(): void
    {
        foreach ([
            VerificationStatus::Unsubmitted,
            VerificationStatus::Revision,
            VerificationStatus::Rejected,
        ] as $status) {
            $user = User::factory()->create([
                'name' => 'Nama Lama',
                'verification_status' => $status->value,
            ]);

            $this->actingAs($user)
                ->patch(route('profile.update'), ['name' => 'Nama Baru'])
                ->assertSessionHasNoErrors();

            $this->assertSame(
                'Nama Baru',
                $user->refresh()->name,
                "Nama seharusnya bisa diubah saat status {$status->value}.",
            );
        }
    }

    public function test_verified_company_cannot_change_company_name(): void
    {
        $user = User::factory()->company()->create();
        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Lama',
        ]);

        $response = $this
            ->actingAs($user)
            ->patch(route('company.profile.update'), [
                'company_name' => 'PT Baru',
                'industry' => 'Teknologi',
            ]);

        $response->assertSessionHasErrors('company_name');

        $this->assertSame('PT Lama', $user->refresh()->companyProfile->companyName);
    }

    public function test_pending_company_cannot_change_company_name(): void
    {
        $user = User::factory()->company()->create([
            'verification_status' => VerificationStatus::Pending->value,
        ]);
        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Lama',
        ]);

        $response = $this
            ->actingAs($user)
            ->patch(route('company.profile.update'), [
                'company_name' => 'PT Baru',
                'industry' => 'Teknologi',
            ]);

        $response->assertSessionHasErrors('company_name');

        $this->assertSame('PT Lama', $user->refresh()->companyProfile->companyName);
    }

    public function test_unsubmitted_company_can_change_company_name(): void
    {
        $user = User::factory()->company()->unsubmitted()->create();
        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Lama',
        ]);

        $this->actingAs($user)
            ->patch(route('company.profile.update'), [
                'company_name' => 'PT Baru',
                'industry' => 'Teknologi',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('PT Baru', $user->refresh()->companyProfile->companyName);
    }

    public function test_verified_eo_cannot_change_eo_name(): void
    {
        $user = User::factory()->create(['verification_status' => VerificationStatus::Verified->value]);
        $user->eoProfile()->create([
            'idUser' => $user->id,
            'eo_name' => 'EO Lama',
            'eo_field' => 'Teknologi',
        ]);

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'eo_name' => 'EO Baru',
            ]);

        $response->assertSessionHasErrors('eo_name');
        $this->assertSame('EO Lama', $user->refresh()->eoProfile->eo_name);
    }

    public function test_unsubmitted_eo_can_change_eo_name(): void
    {
        $user = User::factory()->unsubmitted()->create();
        $user->eoProfile()->create([
            'idUser' => $user->id,
            'eo_name' => 'EO Lama',
            'eo_field' => 'Teknologi',
        ]);

        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => $user->name,
                'eo_name' => 'EO Baru',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('EO Baru', $user->refresh()->eoProfile->eo_name);
    }
}
