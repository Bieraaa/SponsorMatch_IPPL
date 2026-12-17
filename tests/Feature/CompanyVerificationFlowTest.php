<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\IdentityNumber;
use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Models\VerificationAccessLog;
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

    public function test_unverified_company_can_save_draft_campaign_but_cannot_activate_or_accept_proposals(): void
    {
        $company = User::factory()->company()->unsubmitted()->create();
        $eo = User::factory()->create();
        $kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori teknologi',
        ]);

        // 1. Boleh membuat draft campaign (default status = draft)
        $this->actingAs($company)
            ->post(route('company.campaigns.store'), [
                'title' => 'Campaign Draft Uji',
                'description' => 'Deskripsi singkat campaign draft.',
                'idKategori' => $kategori->idKategori,
                'budgetMin' => 5000000,
                'budgetMax' => 15000000,
                'periodStart' => now()->addWeek()->toDateString(),
                'periodEnd' => now()->addMonth()->toDateString(),
            ])
            ->assertRedirect(route('company.campaigns.index'));

        $campaign = Campaign::query()->where('idUser', $company->id)->firstOrFail();
        $this->assertSame(Campaign::STATUS_DRAFT, $campaign->status);

        // 2. Ditolak saat mencoba mengaktifkan/menerbitkan campaign
        $this->actingAs($company)
            ->post(route('company.campaigns.status', $campaign), ['status' => Campaign::STATUS_ACTIVE])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');
        $this->assertSame(Campaign::STATUS_DRAFT, $campaign->fresh()->status);

        // 3. Ditolak saat mencoba membuat campaign langsung berstatus aktif
        $this->actingAs($company)
            ->post(route('company.campaigns.store'), [
                'title' => 'Campaign Aktif Ditolak',
                'description' => 'Harus ditolak karena belum terverifikasi.',
                'idKategori' => $kategori->idKategori,
                'budgetMin' => 5000000,
                'budgetMax' => 15000000,
                'periodStart' => now()->addWeek()->toDateString(),
                'periodEnd' => now()->addMonth()->toDateString(),
                'status' => Campaign::STATUS_ACTIVE,
            ])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');

        // 4. Ditolak saat mencoba menerima atau menawar proposal masuk
        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $kategori->idKategori,
            'title' => 'Proposal Masuk Uji',
            'desctiption' => 'Acara teknologi.',
            'target_audience' => 'Umum',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10000000,
            'budgetMax' => 20000000,
            'benefits' => 'Logo sponsor',
            'file_path' => 'proposals/masuk.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
        ]);

        $tracking = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'sent',
            'updatedAt' => now(),
        ]);

        $this->actingAs($company)
            ->post(route('sponsor.proposals.respond', $tracking), ['action' => 'accept'])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');

        $this->actingAs($company)
            ->post(route('sponsor.proposals.offer', $tracking), ['support_type' => 'Dana', 'amount' => 10000000])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');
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

    public function test_unverified_eo_login_lands_on_dashboard_can_save_draft_and_blocks_publish_or_send(): void
    {
        Storage::fake('local');
        $eo = User::factory()->unsubmitted()->create();
        $company = User::factory()->company()->create();
        $kategori = Kategori::create([
            'name' => 'Pendidikan',
            'deskripsiKategori' => 'Kategori pendidikan',
        ]);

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
                ->where('dashboardEo.can_use_features', false)
                ->where('onboarding.is_verified', false)
                ->where('onboarding.verification_url', route('profile.edit', absolute: false).'#verifikasi-akun'));

        foreach ([
            route('proposals.index'),
            route('recommendations.index'),
            route('offers.index'),
        ] as $url) {
            $this->actingAs($eo)->get($url)->assertOk();
        }

        // Boleh membuat proposal sebagai DRAFT
        $pdf = UploadedFile::fake()->createWithContent('draft.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");
        $this->actingAs($eo)
            ->post(route('proposals.store'), [
                'title' => 'Proposal Draft EO',
                'idKategori' => $kategori->idKategori,
                'location' => 'Bandung',
                'needType' => 'Dana',
                'desctiption' => 'Deskripsi acara seminar.',
                'target_audience' => 'Mahasiswa',
                'budgetMin' => 5000000,
                'budgetMax' => 10000000,
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->addDay()->toDateString(),
                'file' => $pdf,
            ])
            ->assertRedirect();

        $proposal = Proposal::query()->where('idUser', $eo->id)->firstOrFail();
        $this->assertSame('draft', $proposal->status);

        // EO belum terverifikasi juga boleh mengedit isi proposal yang masih draft
        $this->actingAs($eo)
            ->patch(route('proposals.update', $proposal), [
                'title' => 'Proposal Draft EO Revisi',
                'idKategori' => $kategori->idKategori,
                'location' => 'Yogyakarta',
                'needType' => 'Dana',
                'desctiption' => 'Deskripsi acara seminar diperbarui.',
                'target_audience' => 'Mahasiswa',
                'budgetMin' => 6000000,
                'budgetMax' => 12000000,
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->addDay()->toDateString(),
            ])
            ->assertRedirect();

        $this->assertSame('Proposal Draft EO Revisi', $proposal->fresh()->title);
        $this->assertSame('Yogyakarta', $proposal->fresh()->location);

        // Ditolak saat mencoba menerbitkan atau mengirim proposal
        $this->actingAs($eo)
            ->post(route('proposals.publish', $proposal))
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');
        $this->assertSame('draft', $proposal->fresh()->status);

        $this->actingAs($eo)
            ->post(route('proposals.send.store', $proposal), ['company_ids' => [$company->id]])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');
    }

    public function test_admin_can_preview_verification_document_inline_without_downloading(): void
    {
        Storage::fake('local');

        $admin = User::factory()->admin()->create();
        $eo = User::factory()->unsubmitted()->create();
        $docPath = 'verification-documents/ktp-preview.pdf';
        Storage::disk('local')->put($docPath, '%PDF-1.4 pratinjau admin');

        $submission = VerificationSubmission::create([
            'user_id' => $eo->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_PENDING,
            'version' => 1,
            'submitted_at' => now(),
            'payload' => ['proposed_identity' => ['eo_type' => 'individu']],
        ]);

        $document = VerificationDocument::create([
            'verification_submission_id' => $submission->id,
            'document_type' => 'ktp',
            'file_path' => $docPath,
            'original_name' => 'ktp-preview.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 64,
            'version' => 1,
            'review_status' => 'pending',
        ]);

        // Default: inline preview (tanpa paksa download)
        $inlineResponse = $this->actingAs($admin)
            ->get(route('admin.verifications.documents.show', [$submission, $document]))
            ->assertOk();

        $this->assertStringContainsString(
            'inline',
            (string) $inlineResponse->headers->get('Content-Disposition'),
        );
        $this->assertSame(
            'application/pdf',
            (string) $inlineResponse->headers->get('Content-Type'),
        );
        $this->assertDatabaseHas('admin_activity_logs', [
            'admin_user_id' => $admin->id,
            'verification_document_id' => $document->id,
            'action' => VerificationAccessLog::ACTION_VIEW_DOCUMENT,
        ]);

        // Dengan ?download=1: attachment download
        $downloadResponse = $this->actingAs($admin)
            ->get(route('admin.verifications.documents.show', [$submission, $document, 'download' => 1]))
            ->assertOk();

        $this->assertStringContainsString(
            'attachment',
            (string) $downloadResponse->headers->get('Content-Disposition'),
        );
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
            ->assertRedirect(route('profile.edit').'#verifikasi-akun')
            ->assertSessionHasNoErrors();

        $this->assertSame('pending', $companyB->fresh()->verification_status?->value);
    }

    public function test_revision_highlights_revised_files_and_carries_over_non_revised_files(): void
    {
        Http::preventStrayRequests();
        Storage::fake('local');

        $admin = User::factory()->admin()->create();
        $company = User::factory()->company()->unsubmitted()->create();
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Revisi Parsial',
        ]);

        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");

        // 1. User mengirim pengajuan awal dengan 3 dokumen wajib.
        $this->actingAs($company)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'business_form' => 'ud',
                'is_authorized_representative' => '1',
                'numbers' => [
                    'nik' => '3273010101900099',
                    'nib' => '9120304050699',
                    'npwp' => '098765432109099',
                ],
                'documents' => [
                    'ktp' => $pdf('ktp-lama.pdf'),
                    'nib_document' => $pdf('nib-tetap.pdf'),
                    'npwp_document' => $pdf('npwp-tetap.pdf'),
                ],
            ])
            ->assertSessionHasNoErrors();

        $s1 = VerificationSubmission::query()->where('user_id', $company->id)->latest('id')->firstOrFail();
        $docsByType = $s1->documents()->get()->keyBy('document_type');
        $ktpDoc = $docsByType['ktp'];
        $nibDoc = $docsByType['nib_document'];
        $npwpDoc = $docsByType['npwp_document'];

        // 2. Admin meminta revisi HANYA pada KTP; NIB dan NPWP disetujui.
        $this->actingAs($admin)
            ->post(route('admin.verifications.review', $s1), [
                'decision' => 'revision',
                'note' => 'Mohon perbaiki KTP yang buram.',
                'document_statuses' => [
                    (string) $ktpDoc->id => VerificationDocument::STATUS_REVISION,
                    (string) $nibDoc->id => VerificationDocument::STATUS_APPROVED,
                    (string) $npwpDoc->id => VerificationDocument::STATUS_APPROVED,
                ],
                'document_notes' => [
                    (string) $ktpDoc->id => 'KTP buram, unggah foto yang terbaca.',
                ],
            ])
            ->assertRedirect();

        $company->refresh();
        $this->assertSame('revision', $company->verification_status?->value);
        $this->assertSame('revision', $ktpDoc->fresh()->review_status);
        $this->assertSame('KTP buram, unggah foto yang terbaca.', $ktpDoc->fresh()->review_note);
        $this->assertSame('approved', $nibDoc->fresh()->review_status);
        $this->assertNull($nibDoc->fresh()->review_note);

        // 3. Halaman profil user mengetahui file mana yang perlu revisi vs tersimpan.
        $profileProps = $this->actingAs($company)
            ->get(route('profile.edit'))
            ->assertOk()
            ->viewData('page')['props'];
        $ownerDocs = collect($profileProps['ownerVerification']['documents'])->keyBy('type');
        $this->assertSame('revision', $ownerDocs['ktp']['review_status']);
        $this->assertSame('approved', $ownerDocs['nib_document']['review_status']);
        $this->assertTrue($ownerDocs['nib_document']['uploaded']);
        $this->assertSame('nib-tetap.pdf', $ownerDocs['nib_document']['original_name']);

        // 4. Mengirim ulang tanpa mengganti berkas yang diminta revisi harus ditolak.
        $this->actingAs($company)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'business_form' => 'ud',
                'is_authorized_representative' => '1',
                'numbers' => [
                    'nik' => '3273010101900099',
                    'nib' => '9120304050699',
                    'npwp' => '098765432109099',
                ],
            ])
            ->assertSessionHasErrors('documents.ktp');

        // 5. Mengirim ulang HANYA dengan mengganti KTP -> NIB & NPWP lama tetap terbawa.
        $this->actingAs($company)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'business_form' => 'ud',
                'is_authorized_representative' => '1',
                'numbers' => [
                    'nik' => '3273010101900099',
                    'nib' => '9120304050699',
                    'npwp' => '098765432109099',
                ],
                'documents' => [
                    'ktp' => $pdf('ktp-baru-jelas.pdf'),
                ],
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');

        $s2 = VerificationSubmission::query()->where('user_id', $company->id)->latest('id')->firstOrFail();
        $this->assertGreaterThan($s1->id, $s2->id);
        $s2Docs = $s2->documents()->get()->keyBy('document_type');

        $this->assertSame('ktp-baru-jelas.pdf', $s2Docs['ktp']->original_name);
        $this->assertNotSame($ktpDoc->file_path, $s2Docs['ktp']->file_path);
        $this->assertSame('pending', $s2Docs['ktp']->review_status);

        $this->assertSame('nib-tetap.pdf', $s2Docs['nib_document']->original_name);
        $this->assertSame($nibDoc->file_path, $s2Docs['nib_document']->file_path);
        $this->assertSame('approved', $s2Docs['nib_document']->review_status);

        $this->assertSame('npwp-tetap.pdf', $s2Docs['npwp_document']->original_name);
        $this->assertSame($npwpDoc->file_path, $s2Docs['npwp_document']->file_path);
        $this->assertSame('approved', $s2Docs['npwp_document']->review_status);

        // 6. Admin cukup menyetujui KTP baru dan menyetujui pengajuan.
        $this->actingAs($admin)
            ->post(route('admin.verifications.review', $s2), [
                'decision' => 'approve',
                'document_statuses' => [
                    (string) $s2Docs['ktp']->id => VerificationDocument::STATUS_APPROVED,
                ],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('verified', $company->fresh()->verification_status?->value);
    }
}
