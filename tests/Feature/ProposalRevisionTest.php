<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\SupportConfirmation;
use App\Models\TrackingPipeline;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisi alur proposal:
 *  - EO tetap bisa mengirim proposal ke perusahaan BARU sampai event selesai
 *  - perusahaan yang sudah dikirimi hanya bisa di-follow up
 *  - grafik bisa difilter per proposal + daftar perusahaan tujuan
 *  - konfirmasi bantuan Dana/Barang/Jasa + bukti penyaluran
 *  - profil perusahaan digabung ke halaman Pengaturan Akun
 */
class ProposalRevisionTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kategori = Kategori::create([
            'name' => 'Musik & Konser',
            'deskripsiKategori' => 'Konser dan festival musik.',
        ]);
    }

    public function test_organizer_can_send_the_same_proposal_to_new_companies_until_event_ends(): void
    {
        $owner = User::factory()->create();
        $first = User::factory()->company()->create(['name' => 'Bank Nusantara']);
        $second = User::factory()->company()->create(['name' => 'Tekno Elektrik']);

        $proposal = $this->proposal($owner, [
            'end_date' => now()->addWeeks(2)->toDateString(),
        ]);

        $this->actingAs($owner)
            ->post(route('proposals.send.store', $proposal), [
                'sponsor_ids' => [$first->id],
            ])
            ->assertRedirect(route('proposals.index', ['selected' => $proposal->idProposal]));

        $this->assertSame(1, TrackingPipeline::count());

        // Pengiriman berikutnya ke perusahaan lain tetap diperbolehkan
        // selama tanggal event belum selesai.
        $this->actingAs($owner)
            ->post(route('proposals.send.store', $proposal), [
                'sponsor_ids' => [$second->id],
            ])
            ->assertRedirect();

        $this->assertSame(2, TrackingPipeline::count());
        $this->assertSame(
            [$first->id, $second->id],
            TrackingPipeline::orderBy('idTracking')->pluck('company_user_id')->all(),
        );
        $this->assertSame(2, TrackingPipeline::where('stage', 'sent')->count());
    }

    public function test_company_that_already_received_the_proposal_is_not_sent_again(): void
    {
        $owner = User::factory()->create();
        $sponsor = User::factory()->company()->create();
        $proposal = $this->proposal($owner);

        foreach ([1, 2] as $attempt) {
            $this->actingAs($owner)
                ->post(route('proposals.send.store', $proposal), [
                    'sponsor_ids' => [$sponsor->id],
                ])
                ->assertRedirect();
        }

        $this->assertSame(1, TrackingPipeline::count());
        $this->assertSame(1, $proposal->trackings()->count());
    }

    public function test_sending_is_blocked_and_marked_finished_after_the_event_end_date(): void
    {
        $owner = User::factory()->create();
        $sponsor = User::factory()->company()->create();

        $proposal = $this->proposal($owner, [
            'start_date' => now()->subWeek()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $this->actingAs($owner)
            ->get(route('proposals.send', $proposal))
            ->assertRedirect(route('collaborations.index'))
            ->assertSessionHas(
                'inertia.flash_data.toast.message',
                'Event proposal ini sudah selesai. Proposal tidak bisa dikirim ke perusahaan baru dan belum ada kolaborasi berjalan yang bisa dilaporkan.',
            );

        $this->actingAs($owner)
            ->post(route('proposals.send.store', $proposal), [
                'sponsor_ids' => [$sponsor->id],
            ])
            ->assertRedirect(route('collaborations.index'));

        $this->assertSame(0, TrackingPipeline::count());

        $props = $this->actingAs($owner)
            ->get(route('proposals.index', [
                'chart_proposal' => $proposal->idProposal,
                'selected' => $proposal->idProposal,
            ]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($props['chart']['proposal']['ended']);
        $this->assertTrue($props['selectedProposal']['event']['ended']);
        $this->assertTrue($props['proposals']['data'][0]['eventEnded']);
        $this->assertFalse($props['proposals']['data'][0]['canSendMore']);
        $this->assertFalse($props['proposals']['data'][0]['canSubmitReport']);
        $this->assertFalse($props['selectedProposal']['actions']['canSubmitReport']);

        $option = collect($props['chartProposals'])
            ->firstWhere('id', $proposal->idProposal);

        $this->assertNotNull($option);
        $this->assertTrue($option['ended']);
    }

    public function test_finished_event_with_running_collaboration_redirects_to_report_dialog(): void
    {
        $owner = User::factory()->create();
        $sponsor = User::factory()->company()->create();

        $proposal = $this->proposal($owner, [
            'start_date' => now()->subWeek()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        // Kolaborasi berjalan: stage deal → laporan masih bisa dibuat.
        $tracking = $this->tracking($proposal, $sponsor);
        $tracking->update(['stage' => 'deal']);

        $this->actingAs($owner)
            ->get(route('proposals.send', $proposal))
            ->assertRedirect(route('collaborations.index', ['report' => $proposal->idProposal]))
            ->assertSessionHas(
                'inertia.flash_data.toast.type',
                'warning',
            );

        $this->actingAs($owner)
            ->post(route('proposals.send.store', $proposal), [
                'sponsor_ids' => [$sponsor->id],
            ])
            ->assertRedirect(route('collaborations.index', ['report' => $proposal->idProposal]));

        $this->assertSame(1, TrackingPipeline::count());

        $props = $this->actingAs($owner)
            ->get(route('collaborations.index', ['report' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame($proposal->idProposal, $props['openReport']);

        $group = collect($props['groups'])
            ->firstWhere('proposal_id', $proposal->idProposal);

        $this->assertNotNull($group);
        $this->assertTrue($group['can_submit_report']);

        $proposalProps = $this->actingAs($owner)
            ->get(route('proposals.index', ['selected' => $proposal->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertTrue($proposalProps['proposals']['data'][0]['eventEnded']);
        $this->assertTrue($proposalProps['proposals']['data'][0]['canSubmitReport']);
        $this->assertTrue($proposalProps['selectedProposal']['actions']['canSubmitReport']);
    }

    public function test_chart_can_be_filtered_per_proposal_and_lists_target_companies(): void
    {
        $owner = User::factory()->create();
        $otherEo = User::factory()->create();
        $bank = User::factory()->company()->create(['name' => 'Bank Nusantara']);
        $tekno = User::factory()->company()->create(['name' => 'Tekno Elektrik']);

        $filtered = $this->proposal($owner, ['title' => 'Festival Musik']);
        $other = $this->proposal($owner, ['title' => 'Seminar Teknologi']);
        $foreign = $this->proposal($otherEo, ['title' => 'Proposal EO Lain']);

        $this->tracking($filtered, $bank);
        $this->tracking($filtered, $tekno);
        $this->tracking($other, $bank);
        $this->tracking($foreign, $bank);

        $props = $this->actingAs($owner)
            ->get(route('proposals.index', [
                'chart_proposal' => $filtered->idProposal,
                'periode' => 30,
            ]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame($filtered->idProposal, $props['chart']['proposal']['id']);
        $this->assertSame(2, $props['chart']['totalSent']);
        $this->assertSame(2, array_sum($props['chart']['sent']));
        $this->assertSame($filtered->idProposal, $props['filters']['chartProposal']);

        $names = collect($props['chart']['companies'])->pluck('companyName')->sort()->values()->all();

        $this->assertSame(['Bank Nusantara', 'Tekno Elektrik'], $names);

        // Tanpa filter, grafik kembali menampilkan agregat seluruh proposal
        // milik EO (bukan proposal milik EO lain).
        $aggregate = $this->actingAs($owner)
            ->get(route('proposals.index', ['periode' => 30]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNull($aggregate['chart']['proposal']);
        $this->assertSame([], $aggregate['chart']['companies']);
        $this->assertSame(3, $aggregate['chart']['totalSent']);

        // Periode 90 hari digabung per minggu — pengiriman tetap terhitung
        // pada bucket minggu berjalan (bukan hilang karena kunci tanggal).
        $weekly = $this->actingAs($owner)
            ->get(route('proposals.index', [
                'chart_proposal' => $filtered->idProposal,
                'periode' => 90,
            ]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame(2, $weekly['chart']['totalSent']);
        $this->assertSame(2, array_sum($weekly['chart']['sent']));
    }

    public function test_chart_filter_ignores_a_proposal_owned_by_another_organizer(): void
    {
        $owner = User::factory()->create();
        $otherEo = User::factory()->create();
        $foreign = $this->proposal($otherEo);

        $props = $this->actingAs($owner)
            ->get(route('proposals.index', ['chart_proposal' => $foreign->idProposal]))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNull($props['chart']['proposal']);
        $this->assertNull($props['filters']['chartProposal']);
    }

    public function test_company_confirmation_records_each_support_type_and_creates_a_deal(): void
    {
        $company = User::factory()->company()->create();
        $eo = User::factory()->create();

        $cases = [
            'Dana' => [
                'payload' => ['amount' => '25.000.000'],
                'column' => 'amount',
                'value' => 25_000_000,
            ],
            'Barang' => [
                'payload' => ['item_name' => '50 unit hamper'],
                'column' => 'item_name',
                'value' => '50 unit hamper',
            ],
            'Jasa' => [
                'payload' => ['service_form' => 'Diskon 20% untuk peserta'],
                'column' => 'service_form',
                'value' => 'Diskon 20% untuk peserta',
            ],
        ];

        foreach ($cases as $type => $case) {
            $proposal = $this->proposal($eo, ['title' => "Proposal {$type}"]);
            $this->recommendation($company, $proposal);

            $this->actingAs($company)
                ->post(route('company.recommendations.interest', $proposal), [
                    'support_type' => $type,
                    ...$case['payload'],
                ])
                ->assertRedirect();

            $tracking = TrackingPipeline::query()
                ->where('idProposal', $proposal->idProposal)
                ->where('company_user_id', $company->id)
                ->first();

            $this->assertNotNull($tracking);
            $this->assertSame('deal', $tracking->stage);
            $this->assertSame('Perusahaan', $tracking->initiatedBy);

            $support = SupportConfirmation::query()
                ->where('idTracking', $tracking->idTracking)
                ->first();

            $this->assertNotNull($support);
            $this->assertSame($type, $support->support_type);
            $this->assertSame($case['value'], $support->{$case['column']});

            if ($type === 'Dana') {
                $this->assertSame(25_000_000, $support->amount);
            } else {
                $this->assertNull($support->amount);
            }

            $offer = Offer::query()
                ->where('idTracking', $tracking->idTracking)
                ->first();

            $this->assertNotNull($offer);
            $this->assertSame('accepted', $offer->status);
            $this->assertSame($type, $offer->support_type);
        }

        $this->assertSame(3, SupportConfirmation::count());
        $this->assertSame(3, TrackingPipeline::where('stage', 'deal')->count());
    }

    public function test_confirmation_requires_the_detail_matching_the_chosen_support_type(): void
    {
        $company = User::factory()->company()->create();
        $eo = User::factory()->create();

        $dana = $this->proposal($eo, ['title' => 'Dana tanpa nominal']);
        $this->recommendation($company, $dana);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $dana), [
                'support_type' => 'Dana',
            ])
            ->assertSessionHasErrors('amount');

        $jasa = $this->proposal($eo, ['title' => 'Jasa tanpa bentuk']);
        $this->recommendation($company, $jasa);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $jasa), [
                'support_type' => 'Jasa',
            ])
            ->assertSessionHasErrors('service_form');

        $barang = $this->proposal($eo, ['title' => 'Barang tanpa nama']);
        $this->recommendation($company, $barang);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $barang), [
                'support_type' => 'Barang',
            ])
            ->assertSessionHasErrors('item_name');

        $invalid = $this->proposal($eo, ['title' => 'Jenis tidak dikenal']);
        $this->recommendation($company, $invalid);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $invalid), [
                'support_type' => 'Produk',
                'amount' => 1000000,
            ])
            ->assertSessionHasErrors('support_type');

        $this->assertSame(0, TrackingPipeline::count());
        $this->assertSame(0, SupportConfirmation::count());
    }

    public function test_proof_can_only_be_uploaded_after_confirmation_and_replaces_the_old_file(): void
    {
        Storage::fake('local');

        $company = User::factory()->company()->create();
        $otherCompany = User::factory()->company()->create();
        $eo = User::factory()->create();
        $proposal = $this->proposal($eo);

        $tracking = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'negotiating',
            'initiatedBy' => 'Perusahaan',
        ]);

        // Belum ada konfirmasi → bukti ditolak.
        $this->actingAs($company)
            ->post(route('sponsor.proposals.proof.store', $tracking), [
                'proof' => UploadedFile::fake()->create('bukti.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect();

        $this->assertSame(0, SupportConfirmation::count());

        // Konfirmasi dana → bukti boleh diunggah.
        $support = SupportConfirmation::create([
            'idTracking' => $tracking->idTracking,
            'support_type' => 'Dana',
            'amount' => 10_000_000,
            'confirmed_by' => $company->id,
        ]);
        $tracking->update(['stage' => 'deal']);

        $this->actingAs($company)
            ->post(route('sponsor.proposals.proof.store', $tracking), [
                'proof' => UploadedFile::fake()->create('transfer.pdf', 80, 'application/pdf'),
                'proof_label' => 'Bukti transfer',
            ])
            ->assertRedirect();

        $support->refresh();
        $firstPath = (string) $support->proof_path;

        $this->assertNotSame('', $firstPath);
        $this->assertSame('Bukti transfer', $support->proof_label);
        $this->assertNotNull($support->proof_uploaded_at);
        Storage::disk('local')->assertExists($firstPath);

        // Ganti bukti → file lama dihapus, file baru tersimpan.
        $this->actingAs($company)
            ->post(route('sponsor.proposals.proof.store', $tracking), [
                'proof' => UploadedFile::fake()->create('transfer-baru.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect();

        $support->refresh();
        $secondPath = (string) $support->proof_path;

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($secondPath);

        // Pemilik tracking bisa mengunduh, perusahaan lain tidak.
        $this->actingAs($company)
            ->get(route('sponsor.proposals.proof.show', $tracking))
            ->assertOk();

        $this->actingAs($otherCompany)
            ->get(route('sponsor.proposals.proof.show', $tracking))
            ->assertForbidden();
    }

    public function test_recommendation_payload_exposes_inline_proposal_and_confirmation_fields(): void
    {
        config(['services.gemini.key' => null]);

        $company = User::factory()->company()->create();
        $this->makeProfile($company);

        $eo = User::factory()->create();
        $proposal = $this->proposal($eo, [
            'target_audience' => 'Mahasiswa dan musisi muda.',
        ]);

        $props = $this->actingAs($company)
            ->get(route('company.recommendations.index'))
            ->assertOk()
            ->viewData('page')['props'];

        $item = collect($props['recommendations']['data'])
            ->firstWhere('proposal_id', $proposal->idProposal);

        $this->assertNotNull($item);
        // Isi proposal tampil langsung, tanpa perlu mengunduh dokumen.
        $this->assertSame($proposal->desctiption, $item['description']);
        $this->assertSame('Mahasiswa dan musisi muda.', $item['target_audience']);
        $this->assertArrayHasKey('document_available', $item);
        $this->assertFalse($item['event_ended']);
        $this->assertTrue($item['can_confirm']);
        $this->assertSame(['Dana', 'Barang', 'Jasa'], $item['support_types']);
        $this->assertNull($item['support_confirmation']);
    }

    public function test_company_profile_is_shown_on_the_account_settings_page(): void
    {
        $company = User::factory()->company()->create();
        $this->makeProfile($company, ['companyName' => 'PT Profil Gabung']);

        $props = $this->actingAs($company)
            ->get(route('profile.edit'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertSame('PT Profil Gabung', $props['companyProfile']['company_name']);
        $this->assertNotEmpty($props['companyCategories']);
        $this->assertNotNull($props['companyLogoConfig']);
        $this->assertContains($this->kategori->idKategori, $props['companyProfile']['categories']);

        // Halaman lama hanya redirect agar tautan lama tidak 404.
        $this->actingAs($company)
            ->get(route('company.profile.edit'))
            ->assertRedirect(route('profile.edit'));

        // Akun EO tidak menerima props profil perusahaan.
        $eo = User::factory()->create();

        $eoProps = $this->actingAs($eo)
            ->get(route('profile.edit'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNull($eoProps['companyProfile']);
        $this->assertSame([], $eoProps['companyCategories']);
        $this->assertNull($eoProps['companyLogoConfig']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function proposal(User $owner, array $attributes = []): Proposal
    {
        $filePath = $attributes['file_path'] ?? 'proposals/demo.pdf';

        if ($filePath !== '') {
            Storage::disk('local')->put($filePath, '%PDF-1.4 test');
        }

        return Proposal::create([
            'idUser' => $owner->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Proposal Uji',
            'desctiption' => 'Deskripsi proposal uji yang tampil tanpa unduh.',
            'target_audience' => 'Mahasiswa.',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 50_000_000,
            'benefits' => 'Logo utama, booth',
            'file_path' => $filePath,
            'status' => 'published',
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addWeeks(2)->toDateString(),
            ...$attributes,
        ]);
    }

    private function tracking(Proposal $proposal, User $sponsor): TrackingPipeline
    {
        return TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $sponsor->id,
            'stage' => 'sent',
            'initiatedBy' => 'Event_Organizer',
        ]);
    }

    private function recommendation(User $company, Proposal $proposal): SponsorMatch
    {
        return SponsorMatch::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'score' => 90,
            'reason' => 'Proposal relevan dengan profil perusahaan.',
            'factors' => ['Kategori sama.'],
            'source' => 'profile',
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'generateAt' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeProfile(User $company, array $overrides = []): CompanyProfile
    {
        $categories = $overrides['categories'] ?? [$this->kategori->idKategori];
        unset($overrides['categories']);

        $profile = CompanyProfile::create(array_merge([
            'idUser' => $company->id,
            'companyName' => 'PT Maju Jaya',
            'industry' => 'Teknologi',
            'description' => 'Perusahaan teknologi yang mendukung acara edukatif.',
            'sponsorship_min' => 10_000_000,
            'sponsorship_max' => 100_000_000,
            'event_types' => 'Musik, festival',
            'target_audience' => 'Mahasiswa',
        ], $overrides));

        $profile->categories()->sync($categories);

        return $profile;
    }
}
