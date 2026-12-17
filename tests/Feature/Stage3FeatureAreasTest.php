<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\OtpVerifyStatus;
use App\Enums\VerificationStatus;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\Review;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

/**
 * Tahap 3 — celah kecil pada Bagian 5.2 yang belum diuji di tempat lain.
 *
 * Yang TIDAK diulang di sini: idempotensi webhook Midtrans, TTL/reuse OTP umum,
 * lock nama EO/perusahaan, dan IDOR lintas pemilik (dibahas terpisah di
 * CrossOwnerAccessTest). Fokusnya hanya edge yang benar-benar tersisa.
 */
class Stage3FeatureAreasTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Seminar dan festival teknologi.',
        ]);
    }

    /** @test */
    public function test_registration_cannot_smuggle_verification_or_account_status(): void
    {
        $this->skipUnlessFortifyHas(Features::registration());

        $this->post(route('register.store'), [
            'role' => 'eo',
            'name' => 'Pendaftar Tahap 3',
            'email' => 'tahap3@eo.test',
            'jabatan' => 'Ketua',
            'nomor_telepon' => '081234567890',
            'nama_event_organizer' => 'EO Tahap 3',
            'password' => 'password',
            'password_confirmation' => 'password',
            'verification_status' => VerificationStatus::Verified->value,
            'account_status' => AccountStatus::Banned->value,
            'email_verified_at' => now()->toDateTimeString(),
        ])->assertRedirect(route('otp.show', absolute: false));

        $user = User::where('email', 'tahap3@eo.test')->firstOrFail();

        $this->assertSame(VerificationStatus::Unsubmitted, $user->verification_status);
        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->isActive);
        $this->assertNull($user->email_verified_at);
    }

    /** @test */
    public function test_otp_expires_strictly_after_ttl_not_at_the_boundary(): void
    {
        /** @var OtpService $service */
        $service = app(OtpService::class);

        $user = User::factory()->unverified()->create();
        [$otp, $code] = $service->issueForConsole($user);

        // Tepat pada expiredAt masih valid (isPast() bersifat strict).
        $this->travelTo($otp->expiredAt->copy());
        $this->assertTrue($service->verify($user, $code)->isSuccessful());

        // Satu detik setelah TTL baru ditolak — ini batas atas yang diuji
        // EmailVerificationTest dengan TTL + 1, di sini ditegaskan ulang
        // setelah verifikasi sukses di boundary.
        [, $secondCode] = $service->issueForConsole($user);
        $this->travel($service::TTL_SECONDS + 1)->seconds();

        $result = $service->verify($user, $secondCode);
        $this->assertSame(OtpVerifyStatus::Expired, $result->status);
        $this->assertFalse($result->isSuccessful());
    }

    /** @test */
    public function test_verified_company_cannot_change_nib_or_npwp(): void
    {
        $user = User::factory()->company()->create();
        CompanyProfile::create([
            'idUser' => $user->id,
            'companyName' => 'PT Identitas Lama',
            'industry' => 'Teknologi',
            'nib' => '12345678',
            'npwp' => '123456789012345',
        ]);

        $this->actingAs($user)
            ->patch(route('company.profile.update'), [
                'company_name' => 'PT Identitas Lama',
                'industry' => 'Teknologi',
                'nib' => '87654321',
                'npwp' => '543210987654321',
            ])
            ->assertSessionHasErrors(['nib', 'npwp']);

        $profile = $user->refresh()->companyProfile;
        $this->assertSame('12345678', $profile->nib);
        $this->assertSame('123456789012345', $profile->npwp);
    }

    /** @test */
    public function test_company_cannot_review_the_same_eo_twice(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($company)
            ->post(route('accounts.reviews.store', $eo), ['rating' => 5, 'comment' => 'Baik.'])
            ->assertRedirect();

        $this->actingAs($company)
            ->post(route('accounts.reviews.store', $eo), ['rating' => 1, 'comment' => 'Duplikat.'])
            ->assertRedirect();

        $this->assertSame(1, Review::where('to_user_id', $eo->id)->count());
        $this->assertDatabaseHas('riviews', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'to_user_id' => $eo->id,
            'rating' => 5,
        ]);
        $this->assertEquals(5.0, (float) $eo->fresh()->rating);
    }

    /** @test */
    public function test_eo_cannot_review_the_same_company_twice(): void
    {
        $eo = User::factory()->create();
        $company = $this->company();
        $tracking = $this->tracking($this->proposal($eo), $company, 'done');

        $this->actingAs($eo)
            ->post(route('companies.reviews.store', $company->id), ['rating' => 4, 'comment' => 'Responsif.'])
            ->assertRedirect();

        $this->actingAs($eo)
            ->post(route('companies.reviews.store', $company->id), ['rating' => 2, 'comment' => 'Duplikat.'])
            ->assertRedirect();

        $this->assertSame(1, Review::where('to_user_id', $company->id)->count());
        $this->assertDatabaseHas('riviews', [
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $eo->id,
            'to_user_id' => $company->id,
            'rating' => 4,
        ]);
        $this->assertEquals(4.0, (float) $company->fresh()->rating);
    }

    /** @test */
    public function test_account_deletion_is_blocked_while_a_collaboration_is_active(): void
    {
        $user = User::factory()->create();
        $proposal = $this->proposal($user);
        $tracking = $this->tracking($proposal, $this->company(), 'negotiating');

        $payload = ['password' => 'password', 'password_confirmation' => 'password'];

        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), $payload)
            ->assertSessionHasErrors('account');

        $this->assertNotNull($user->fresh());
        $this->assertNull($user->fresh()->deleted_at);

        // Setelah kerja sama selesai dan proposal sudah melewati masa event,
        // penghapusan akun diizinkan.
        $tracking->update(['stage' => 'done']);
        $proposal->forceFill(['end_date' => now()->subDay()->toDateString()])->save();

        $this->actingAs($user)
            ->delete(route('profile.destroy'), $payload)
            ->assertRedirect(route('home'));

        $this->assertSoftDeleted($user);
    }

    /** @test */
    public function test_error_responses_are_json_only_when_the_request_expects_json(): void
    {
        $user = User::factory()->create();

        $jsonNotFound = $this->actingAs($user)
            ->getJson(route('companies.show', 999999))
            ->assertNotFound();

        $this->assertSame('application/json', $jsonNotFound->headers->get('Content-Type'));
        $jsonNotFound->assertJsonStructure(['message']);

        $htmlNotFound = $this->actingAs($user)
            ->get(route('companies.show', 999999))
            ->assertNotFound();

        $this->assertStringNotContainsString(
            'application/json',
            (string) $htmlNotFound->headers->get('Content-Type'),
        );

        $jsonForbidden = $this->actingAs($user)
            ->postJson(route('company.recommendations.refresh'))
            ->assertForbidden();

        $this->assertSame('application/json', $jsonForbidden->headers->get('Content-Type'));
        $jsonForbidden->assertJsonStructure(['message']);

        $htmlForbidden = $this->actingAs($user)
            ->post(route('company.recommendations.refresh'))
            ->assertForbidden();

        $this->assertStringNotContainsString(
            'application/json',
            (string) $htmlForbidden->headers->get('Content-Type'),
        );
    }

    private function company(): User
    {
        $user = User::factory()->company()->create();
        CompanyProfile::create(['idUser' => $user->id, 'companyName' => 'PT Sponsor Tahap 3']);

        return $user;
    }

    private function proposal(User $owner): Proposal
    {
        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Event Uji Tahap 3',
            'desctiption' => 'Deskripsi',
            'target_audience' => 'Umum',
            'location' => 'Samarinda',
            'needType' => 'Dana',
            'budgetMin' => 1_000_000,
            'budgetMax' => 2_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/test.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);
    }

    private function tracking(Proposal $proposal, User $company, string $stage): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => $stage,
            'initiatedBy' => 'Event_Organizer',
        ]);
    }
}
