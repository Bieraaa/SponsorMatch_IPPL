<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\IdentityNumber;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Models\VerificationSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    public function test_unverified_eo_login_lands_on_dashboard_and_blocks_write_actions(): void
    {
        $eo = User::factory()->unsubmitted()->create();

        $this->post(route('login.store'), [
            'email' => $eo->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($eo);

        $this->actingAs($eo)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('dashboard/Index')
                ->where('dashboardEo.can_use_features', false));

        foreach ([
            route('proposals.index'),
            route('recommendations.index'),
            route('offers.index'),
        ] as $url) {
            $this->actingAs($eo)->get($url)->assertOk();
        }

        $this->actingAs($eo)
            ->post(route('proposals.store'), [])
            ->assertRedirect(route('verification.pending'));
    }

    public function test_eo_registration_and_verification_info_is_visible_only_to_owner_never_other_users(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');

        $secretNik = '3273010101909988';
        $eo = User::factory()->create();
        EoProfile::create([
            'idUser' => $eo->id,
            'eo_name' => 'EO Rahasia Terjaga',
            'eo_type' => 'individu',
        ]);

        IdentityNumber::create([
            'user_id' => $eo->id,
            'type' => 'nik',
            'number_hash' => IdentityNumber::hashFor($secretNik),
            'number_encrypted' => $secretNik,
            'verified_at' => now(),
        ]);

        $docPath = 'verification-documents/ktp-eo-rahasia.pdf';
        Storage::disk('local')->put($docPath, '%PDF-1.4 dokumen rahasia eo');

        $submission = VerificationSubmission::create([
            'user_id' => $eo->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_APPROVED,
            'version' => 1,
            'submitted_at' => now()->subDay(),
            'payload' => [
                'proposed_identity' => ['eo_type' => 'individu'],
                'text_fields' => ['social_portfolio_links' => 'https://instagram.com/eo.rahasia'],
            ],
        ]);

        $document = VerificationDocument::create([
            'verification_submission_id' => $submission->id,
            'document_type' => 'ktp',
            'file_path' => $docPath,
            'original_name' => 'ktp-ketua-eo-rahasia.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 128,
            'version' => 1,
            'review_status' => 'approved',
        ]);

        // 1. Pemilik EO MELIHAT kebutuhan & berkas verifikasi di /settings/profile dan /accounts/{id}.
        $this->actingAs($eo)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('profile/Index')
                ->where('ownerVerification.role', 'eo')
                ->where('ownerVerification.status', 'verified')
                ->where('ownerVerification.eo_type', 'individu')
                ->has('ownerVerification.numbers', 1)
                ->has('ownerVerification.documents', 1));

        $this->actingAs($eo)
            ->get(route('accounts.show', $eo->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('accounts/Show')
                ->where('account.is_self', true)
                ->where('ownerVerification.role', 'eo')
                ->where('ownerVerification.status', 'verified')
                ->where('ownerVerification.eo_type', 'individu'));

        $this->actingAs($eo)
            ->get(route('verification.documents.show', [$submission, $document]))
            ->assertOk();

        // 2. User lain (perusahaan & EO lain) TIDAK BOLEH melihat berkas/data verifikasi EO.
        $otherCompany = User::factory()->company()->create();
        $otherEo = User::factory()->create();

        foreach ([$otherCompany, $otherEo] as $viewer) {
            $response = $this->actingAs($viewer)
                ->get(route('accounts.show', $eo->id))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('accounts/Show')
                    ->where('account.is_self', false)
                    ->where('ownerVerification', null));

            $raw = json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE) ?: '';
            $this->assertStringNotContainsString($secretNik, $raw);
            $this->assertStringNotContainsString('ktp-ketua-eo-rahasia.pdf', $raw);

            $this->actingAs($viewer)
                ->get(route('verification.documents.show', [$submission, $document]))
                ->assertForbidden();
        }
    }

    public function test_company_registration_and_verification_info_is_visible_only_to_owner_never_other_users(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');

        $secretNpwp = '09.876.543.2-109.000';
        $secretNib = '9120304050607';
        $secretNik = '3273010101900001';

        $company = User::factory()->company()->create();
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Rahasia Terjaga',
            'industry' => 'Teknologi',
            'business_form' => 'pt',
            'is_authorized_representative' => true,
            'npwp' => $secretNpwp,
            'nib' => $secretNib,
        ]);

        foreach (['npwp' => $secretNpwp, 'nib' => $secretNib, 'nik' => $secretNik] as $type => $val) {
            IdentityNumber::create([
                'user_id' => $company->id,
                'type' => $type,
                'number_hash' => IdentityNumber::hashFor($val),
                'number_encrypted' => $val,
                'verified_at' => now(),
            ]);
        }

        $docPath = 'verification-documents/ktp-rahasia-owner.pdf';
        Storage::disk('local')->put($docPath, '%PDF-1.4 dokumen rahasia');

        $submission = VerificationSubmission::create([
            'user_id' => $company->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_APPROVED,
            'version' => 1,
            'submitted_at' => now()->subDay(),
            'payload' => ['proposed_identity' => ['business_form' => 'pt', 'is_authorized_representative' => true]],
        ]);

        $document = VerificationDocument::create([
            'verification_submission_id' => $submission->id,
            'document_type' => 'ktp',
            'file_path' => $docPath,
            'original_name' => 'ktp-direktur-rahasia.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 128,
            'version' => 1,
            'review_status' => 'approved',
        ]);

        // 1. Pemilik akun MELIHAT kebutuhan registrasi & verifikasi di /settings/profile dan /companies/{id}.
        $this->actingAs($company)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('profile/Index')
                ->where('companyVerification.status', 'verified')
                ->where('companyVerification.business_form', 'pt')
                ->where('companyVerification.is_authorized_representative', true)
                ->has('companyVerification.numbers', 3)
                ->has('companyVerification.documents', 6),
            );

        $this->actingAs($company)
            ->get(route('companies.show', $company->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('companies/Show')
                ->where('company.is_self', true)
                ->where('ownerVerification.status', 'verified')
                ->where('ownerVerification.business_form', 'pt')
                ->has('ownerVerification.numbers', 3),
            );

        // Pemilik boleh mengunduh dokumennya sendiri.
        $this->actingAs($company)
            ->get(route('verification.documents.show', [$submission, $document]))
            ->assertOk();

        // 2. User lain (EO & perusahaan lain) TIDAK BOLEH menerima data verifikasi/registrasi sama sekali!
        $otherEo = User::factory()->create();
        $otherCompany = User::factory()->company()->create();

        foreach ([$otherEo, $otherCompany] as $viewer) {
            $response = $this->actingAs($viewer)
                ->get(route('companies.show', $company->id))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('companies/Show')
                    ->where('company.is_self', false)
                    ->where('ownerVerification', null),
                );

            $raw = json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE) ?: '';
            $this->assertStringNotContainsString($secretNpwp, $raw);
            $this->assertStringNotContainsString($secretNib, $raw);
            $this->assertStringNotContainsString($secretNik, $raw);
            $this->assertStringNotContainsString('ktp-direktur-rahasia.pdf', $raw);

            // Unduh dokumen verifikasi milik perusahaan lain wajib 403 Forbidden.
            $this->actingAs($viewer)
                ->get(route('verification.documents.show', [$submission, $document]))
                ->assertForbidden();
        }
    }

    public function test_company_verification_submission_respects_dynamic_business_form_and_authorized_representative(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');

        // Kasus A: bukan perwakilan berwenang (`0`) dan badan usaha `pt` -> wajib surat_kuasa + legalitas.
        $companyA = User::factory()->company()->unsubmitted()->create();
        CompanyProfile::create([
            'idUser' => $companyA->id,
            'companyName' => 'PT Uji Dinamis A',
        ]);

        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");

        $this->actingAs($companyA)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'business_form' => 'pt',
                'is_authorized_representative' => '0',
                'numbers' => [
                    'nik' => '3273010101900011',
                    'nib' => '9120304050611',
                    'npwp' => '098765432109011',
                ],
                'documents' => [
                    'ktp' => $pdf('ktp.pdf'),
                    'nib_document' => $pdf('nib.pdf'),
                    'npwp_document' => $pdf('npwp.pdf'),
                ],
            ])
            ->assertSessionHasErrors(['documents.legalitas', 'documents.surat_kuasa']);

        // Kasus B: perwakilan berwenang (`1`) dan badan usaha `ud` -> berhasil TANPA surat_kuasa & TANPA legalitas!
        $companyB = User::factory()->company()->unsubmitted()->create();
        CompanyProfile::create([
            'idUser' => $companyB->id,
            'companyName' => 'UD Uji Dinamis B',
        ]);

        $this->actingAs($companyB)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'business_form' => 'ud',
                'is_authorized_representative' => '1',
                'numbers' => [
                    'nik' => '3273010101900022',
                    'nib' => '9120304050622',
                    'npwp' => '098765432109022',
                ],
                'documents' => [
                    'ktp' => $pdf('ktp.pdf'),
                    'nib_document' => $pdf('nib.pdf'),
                    'npwp_document' => $pdf('npwp.pdf'),
                ],
            ])
            ->assertRedirect(route('verification.pending'))
            ->assertSessionHasNoErrors();

        $this->assertSame('pending', $companyB->fresh()->verification_status?->value);
    }
}
