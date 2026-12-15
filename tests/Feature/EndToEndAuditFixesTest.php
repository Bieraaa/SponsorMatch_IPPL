<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ReportStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\Report;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Models\VerificationSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EndToEndAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('verification.identity_hash_key', 'test-identity-key');
        Storage::fake('local');
    }

    public function test_new_eo_with_null_eo_type_can_open_and_submit_verification(): void
    {
        $eo = User::factory()->create([
            'role' => UserRole::EventOrganizer,
            'verification_status' => VerificationStatus::Unsubmitted,
            'account_status' => AccountStatus::Active,
            'isActive' => true,
        ]);

        EoProfile::create([
            'idUser' => $eo->id,
            'eo_name' => 'EO Baru Tanpa Tipe',
            'eo_type' => null,
        ]);

        // Route /verification lama diarahkan ke bagian verifikasi di halaman Profil.
        $this->actingAs($eo)
            ->get(route('verification.pending'))
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');

        $this->actingAs($eo)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('profile/Index')
                ->where('ownerVerification.role', 'eo')
                ->has('ownerVerification.eo_matrices.individu')
                ->has('ownerVerification.eo_matrices.organisasi')
                ->has('ownerVerification.eo_matrices.badan_usaha')
                ->where('ownerVerification.eo_type', null));

        $ktp = UploadedFile::fake()->createWithContent(
            'ktp.pdf',
            "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF",
        );

        $this->actingAs($eo)
            ->post(route('verification.submit'), [
                'type' => 'initial',
                'eo_type' => 'individu',
                'numbers' => [
                    'nik' => '3171234567890011',
                ],
                'text_fields' => [
                    'social_portfolio_links' => 'https://instagram.com/eo.baru.kreatif',
                ],
                'documents' => [
                    'ktp' => $ktp,
                ],
            ])
            ->assertRedirect(route('profile.edit').'#verifikasi-akun');

        $this->assertSame(
            VerificationStatus::Pending,
            $eo->fresh()->verification_status,
        );
    }

    public function test_admin_directories_exclude_dummy_origin_records(): void
    {
        $admin = User::factory()->admin()->create();
        $realUser = User::factory()->create([
            'name' => 'Akun Nyata',
            'data_origin' => 'real',
        ]);
        $realTarget = User::factory()->company()->create([
            'name' => 'Perusahaan Nyata',
            'data_origin' => 'real',
        ]);
        $dummyUser = User::factory()->create([
            'name' => 'Akun Contoh Tersembunyi',
            'data_origin' => 'dummy',
        ]);

        VerificationSubmission::create([
            'user_id' => $realUser->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_PENDING,
            'version' => 1,
            'submitted_at' => now(),
            'payload' => [],
        ]);
        VerificationSubmission::create([
            'user_id' => $dummyUser->id,
            'type' => VerificationSubmission::TYPE_INITIAL,
            'status' => VerificationSubmission::STATUS_PENDING,
            'version' => 1,
            'submitted_at' => now(),
            'payload' => [],
        ]);

        Report::create([
            'reporter_user_id' => $realUser->id,
            'reported_user_id' => $realTarget->id,
            'category' => 'spam',
            'chronology' => 'Laporan nyata untuk pengujian filter admin.',
            'status' => ReportStatus::Submitted->value,
        ]);
        Report::create([
            'reporter_user_id' => $dummyUser->id,
            'reported_user_id' => $realTarget->id,
            'category' => 'spam',
            'chronology' => 'Laporan dari akun contoh yang harus dikecualikan.',
            'status' => ReportStatus::Submitted->value,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('counts.all', 2)
                ->has('users.data', 2));

        $this->actingAs($admin)
            ->get(route('admin.verifications.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('submissions.data', 1)
                ->where('submissions.data.0.user.id', $realUser->id));

        $this->actingAs($admin)
            ->get(route('admin.reports.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('reports.data', 1));
    }

    public function test_public_profile_contact_is_hidden_until_interaction_or_owner(): void
    {
        $company = User::factory()->company()->create([
            'email' => 'kontak-rahasia@perusahaan.test',
            'nomor_telepon' => '081234500001',
            'verification_status' => VerificationStatus::Verified,
        ]);
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Privasi Nusantara',
        ]);

        $eoUnrelated = User::factory()->create([
            'email' => 'eo-lain@event.test',
            'nomor_telepon' => '081234500002',
            'verification_status' => VerificationStatus::Verified,
        ]);
        EoProfile::create([
            'idUser' => $eoUnrelated->id,
            'eo_name' => 'EO Tanpa Interaksi',
        ]);

        $eoPartner = User::factory()->create([
            'email' => 'eo-mitra@event.test',
            'nomor_telepon' => '081234500003',
            'verification_status' => VerificationStatus::Verified,
        ]);
        EoProfile::create([
            'idUser' => $eoPartner->id,
            'eo_name' => 'EO Mitra Aktif',
        ]);

        $kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori acara teknologi',
        ]);
        $proposal = Proposal::create([
            'idUser' => $eoPartner->id,
            'idKategori' => $kategori->idKategori,
            'title' => 'Konferensi Teknologi',
            'desctiption' => 'Acara teknologi tahunan.',
            'target_audience' => 'Mahasiswa dan profesional',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10000000,
            'budgetMax' => 20000000,
            'benefits' => 'Logo dan booth pameran',
            'file_path' => 'proposals/konferensi.pdf',
            'status' => 'sent',
            'start_date' => now()->addMonths(2)->toDateString(),
            'end_date' => now()->addMonths(2)->addDays(2)->toDateString(),
        ]);

        TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'sent',
            'updatedAt' => now(),
        ]);

        // Unrelated EO cannot see company's direct email/phone
        $this->actingAs($eoUnrelated)
            ->get(route('companies.show', $company->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.can_view_contact', false)
                ->where('company.contact_email', null)
                ->where('company.contact_phone', null)
                ->where('company.email', null));

        // Partner EO with tracking pipeline CAN see company's direct email/phone
        $this->actingAs($eoPartner)
            ->get(route('companies.show', $company->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.can_view_contact', true)
                ->where('company.contact_email', 'kontak-rahasia@perusahaan.test')
                ->where('company.contact_phone', '081234500001'));

        // Company viewing unrelated EO cannot see EO's direct email/phone
        $this->actingAs($company)
            ->get(route('accounts.show', $eoUnrelated->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('account.can_view_contact', false)
                ->where('account.email', null)
                ->where('account.phone', null));

        // Company viewing partner EO CAN see EO's direct email/phone
        $this->actingAs($company)
            ->get(route('accounts.show', $eoPartner->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('account.can_view_contact', true)
                ->where('account.email', 'eo-mitra@event.test')
                ->where('account.phone', '081234500003'));

        // Owner always sees own direct contact
        $this->actingAs($company)
            ->get(route('companies.show', $company->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('company.can_view_contact', true)
                ->where('company.contact_email', 'kontak-rahasia@perusahaan.test'));
    }

    public function test_offers_page_includes_account_identity_like_collaborations(): void
    {
        $company = User::factory()->company()->create([
            'verification_status' => VerificationStatus::Verified,
        ]);
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Nusantara Sponsor',
        ]);

        $eo = User::factory()->create([
            'verification_status' => VerificationStatus::Verified,
        ]);
        EoProfile::create([
            'idUser' => $eo->id,
            'eo_name' => 'Kreativa Event Studio',
        ]);

        $kategori = Kategori::create([
            'name' => 'Musik',
            'deskripsiKategori' => 'Kategori musik',
        ]);

        $proposal = Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $kategori->idKategori,
            'title' => 'Festival Musik Nusantara',
            'desctiption' => 'Festival musik tahunan.',
            'target_audience' => 'Umum',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 15000000,
            'budgetMax' => 30000000,
            'benefits' => 'Logo panggung utama',
            'file_path' => 'proposals/festival.pdf',
            'status' => 'sent',
            'start_date' => now()->addMonths(2)->toDateString(),
            'end_date' => now()->addMonths(2)->addDay()->toDateString(),
        ]);

        $tracking = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'negotiating',
            'updatedAt' => now(),
        ]);

        Offer::create([
            'idTracking' => $tracking->idTracking,
            'from_user_id' => $company->id,
            'support_type' => 'Dana',
            'amount' => 20000000,
            'description' => 'Kami siap mendukung acara ini.',
            'status' => 'pending',
            'createdAt' => now(),
        ]);

        // Dari sisi EO: menampilkan nama perusahaan mitra & pengirim
        $this->actingAs($eo)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.0.counterpart_name', 'PT Nusantara Sponsor')
                ->where('items.0.counterpart_url', route('companies.show', $company->id))
                ->where('items.0.counterpart_role_label', 'Perusahaan')
                ->where('items.0.sender_name', 'PT Nusantara Sponsor')
                ->where('items.0.sender_role_label', 'Perusahaan')
                ->where('items.0.proposal.owner_name', 'Kreativa Event Studio'));

        // Dari sisi Perusahaan: menampilkan nama akun EO mitra & pengirim
        $this->actingAs($company)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('items.0.counterpart_name', 'Kreativa Event Studio')
                ->where('items.0.counterpart_url', route('accounts.show', $eo->id))
                ->where('items.0.counterpart_role_label', 'Event Organizer')
                ->where('items.0.sender_name', 'PT Nusantara Sponsor')
                ->where('items.0.sender_role_label', 'Perusahaan')
                ->where('items.0.from_me', true));
    }
}
