<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CompanyProfile;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\TrackingPipeline;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Kelompok 2 — kartu statistik bersama untuk Proposal Saya, Campaign Saya,
 * dan Penawaran (peran EO & perusahaan).
 */
class DashboardAndPageStatsTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Kategori teknologi.',
        ]);
    }

    public function test_proposal_saya_includes_completed_card_excludes_completed_from_waiting_and_sets_null_change_without_baseline(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $eo = User::factory()->create();
            $company = User::factory()->company()->create();

            // 1. Proposal aktif yang masih menunggu respons (end_date masih mendatang).
            $activeWaiting = $this->makeProposal($eo, 'Acara Mendatang', now()->addDays(10), now()->addDays(12));
            TrackingPipeline::create([
                'idProposal' => $activeWaiting->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'viewed',
                'initiatedBy' => 'Event_Organizer',
            ]);

            // 2. Proposal yang tanggal acaranya sudah lewat meski stage masih 'viewed':
            // harus masuk 'completed' dan TIDAK masuk 'waiting'.
            $endedWaiting = $this->makeProposal($eo, 'Acara Lewat', now()->subDays(5), now()->subDays(2));
            TrackingPipeline::create([
                'idProposal' => $endedWaiting->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'viewed',
                'initiatedBy' => 'Event_Organizer',
            ]);

            // 3. Proposal yang kolaborasinya selesai (stage 'done'): masuk 'completed' dan 'approved'.
            $doneProposal = $this->makeProposal($eo, 'Acara Selesai', now()->addDays(2), now()->addDays(4));
            TrackingPipeline::create([
                'idProposal' => $doneProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'done',
                'initiatedBy' => 'Event_Organizer',
            ]);

            $this->actingAs($eo)
                ->get(route('proposals.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('proposals/Index')
                    ->has('stats', 5)
                    ->where('stats.0.key', 'sent')
                    ->where('stats.0.value', 3)
                    ->where('stats.0.change', null)
                    ->where('stats.0.windowLabel', '30 hari terakhir')
                    ->where('stats.1.key', 'approved')
                    ->where('stats.1.value', 1)
                    ->where('stats.2.key', 'waiting')
                    ->where('stats.2.value', 1)
                    ->where('stats.3.key', 'rejected')
                    ->where('stats.3.value', 0)
                    ->where('stats.3.change', null)
                    ->where('stats.4.key', 'completed')
                    ->where('stats.4.label', 'Proposal Selesai')
                    ->where('stats.4.value', 2)
                    ->where('stats.4.windowLabel', '30 hari terakhir'),
                );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_company_campaigns_page_replaces_paused_card_with_ended_and_groups_paused_under_inactive(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $company = User::factory()->company()->create();
            $eo = User::factory()->create();

            $active = $this->makeCampaign($company, 'Campaign Aktif', 'active', now()->subDay(), now()->addDays(20));
            $this->makeCampaign($company, 'Campaign Draft', 'draft', now()->addDays(5), now()->addDays(25));
            $this->makeCampaign($company, 'Campaign Dijeda', 'paused', now()->addDays(2), now()->addDays(15));
            $this->makeCampaign($company, 'Campaign Ditutup', 'close', now()->subDays(10), now()->addDays(5));
            $this->makeCampaign($company, 'Campaign Lewat Tanggal', 'active', now()->subDays(20), now()->subDays(1));
            $this->makeCampaign($company, 'Campaign Dijeda Lewat', 'paused', now()->subDays(20), now()->subDays(2));

            $proposal = $this->makeProposal($eo, 'Event Masuk', now()->addDays(10), now()->addDays(12));
            TrackingPipeline::create([
                'idProposal' => $proposal->idProposal,
                'company_user_id' => $company->id,
                'idCampaign' => $active->idCampaign,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);

            $this->actingAs($company)
                ->get(route('company.campaigns.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('company/campaigns/Index')
                    ->where('stats.total', 6)
                    ->where('stats.active', 1)
                    ->where('stats.draft', 1)
                    ->where('stats.paused', 1)
                    ->where('stats.inactive', 2)
                    ->where('stats.ended', 3)
                    ->where('stats.proposals', 1)
                    ->has('statCards', 5)
                    ->where('statCards.0.key', 'total')
                    ->where('statCards.0.value', 6)
                    ->where('statCards.1.key', 'active')
                    ->where('statCards.1.value', 1)
                    ->where('statCards.2.key', 'inactive')
                    ->where('statCards.2.label', 'Draft / Nonaktif')
                    ->where('statCards.2.value', 2)
                    ->where('statCards.3.key', 'ended')
                    ->where('statCards.3.label', 'Campaign Selesai')
                    ->where('statCards.3.value', 3)
                    ->where('statCards.4.key', 'proposals')
                    ->where('statCards.4.value', 1)
                    ->where('statCards.0.windowLabel', 'Total keseluruhan'),
                );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_offers_page_provides_role_adapted_five_stat_cards_and_proposal_context(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $eo = User::factory()->create(['name' => 'EO Kreatif Nusantara']);
            $company = User::factory()->company()->create();
            CompanyProfile::create([
                'idUser' => $company->id,
                'companyName' => 'PT Sponsor Utama',
                'industry' => 'Teknologi',
                'sponsorship_min' => 10_000_000,
                'sponsorship_max' => 50_000_000,
            ]);

            // Penawaran 1: pending pada proposal berjalan.
            $proposalActive = $this->makeProposal($eo, 'Konferensi AI Bandung', now()->addDays(15), now()->addDays(17));
            $trackingActive = TrackingPipeline::create([
                'idProposal' => $proposalActive->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'negotiating',
                'initiatedBy' => 'Event_Organizer',
            ]);
            Offer::create([
                'idTracking' => $trackingActive->idTracking,
                'from_user_id' => $company->id,
                'support_type' => 'Dana',
                'amount' => 25_000_000,
                'description' => 'Dukungan panggung utama.',
                'status' => 'pending',
            ]);

            // Penawaran 2: disetujui dan kolaborasi sudah selesai (done).
            $proposalDone = $this->makeProposal($eo, 'Festival Musik Kampus', now()->subDays(10), now()->subDays(8));
            $trackingDone = TrackingPipeline::create([
                'idProposal' => $proposalDone->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'done',
                'initiatedBy' => 'Event_Organizer',
            ]);
            Offer::create([
                'idTracking' => $trackingDone->idTracking,
                'from_user_id' => $company->id,
                'support_type' => 'Dana',
                'amount' => 15_000_000,
                'description' => 'Kesepakatan selesai.',
                'status' => 'accepted',
            ]);

            // Perusahaan: Penawaran Terkirim = 2, Disetujui = 1, Menunggu Respons = 1, Ditolak = 0, Selesai = 1.
            $this->actingAs($company)
                ->get(route('offers.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('offers/Index')
                    ->has('statCards', 5)
                    ->where('statCards.0.key', 'sent')
                    ->where('statCards.0.label', 'Penawaran Terkirim')
                    ->where('statCards.0.value', 2)
                    ->where('statCards.0.windowLabel', 'Total keseluruhan')
                    ->where('statCards.1.key', 'approved')
                    ->where('statCards.1.value', 1)
                    ->where('statCards.2.key', 'waiting')
                    ->where('statCards.2.value', 1)
                    ->where('statCards.3.key', 'rejected')
                    ->where('statCards.3.value', 0)
                    ->where('statCards.4.key', 'completed')
                    ->where('statCards.4.value', 1)
                    ->where('items.0.proposal.title', fn ($v) => is_string($v) && $v !== '')
                    ->where('items.0.proposal.location', 'Bandung')
                    ->where('items.0.proposal.owner_name', 'EO Kreatif Nusantara')
                    ->where('items.0.proposal.period', fn ($v) => is_string($v) && $v !== ''),
                );

            // EO: Penawaran Masuk = 2, Disetujui = 1, Menunggu Respons = 1, Ditolak = 0, Selesai = 1.
            $this->actingAs($eo)
                ->get(route('offers.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('offers/Index')
                    ->has('statCards', 5)
                    ->where('statCards.0.key', 'incoming')
                    ->where('statCards.0.label', 'Penawaran Masuk')
                    ->where('statCards.0.value', 2)
                    ->where('statCards.1.value', 1)
                    ->where('statCards.2.value', 1)
                    ->where('statCards.3.value', 0)
                    ->where('statCards.4.value', 1)
                    ->where('items.0.proposal.title', fn ($v) => is_string($v) && $v !== '')
                    ->where('items.0.company_name', 'PT Sponsor Utama'),
                );
        } finally {
            Carbon::setTestNow();
        }
    }

    private function makeProposal(User $eo, string $title, CarbonInterface $start, CarbonInterface $end): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
            'desctiption' => 'Deskripsi acara.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Bandung',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 30_000_000,
            'benefits' => 'Logo dan booth',
            'file_path' => 'proposals/sample.pdf',
            'status' => 'published',
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ]);
    }

    private function makeCampaign(User $company, string $title, string $status, CarbonInterface $start, CarbonInterface $end): Campaign
    {
        return Campaign::create([
            'idUser' => $company->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
            'description' => 'Deskripsi campaign.',
            'target_audience' => 'Mahasiswa',
            'estimatedParticipant' => 500,
            'budgetMin' => 10_000_000,
            'budgetMax' => 50_000_000,
            'supportType' => 'Dana',
            'benefits' => 'Dana tunai',
            'file_path' => '',
            'periodStart' => $start->toDateString(),
            'periodEnd' => $end->toDateString(),
            'status' => $status,
            'objectives' => ['brand_awareness'],
            'event_categories' => ['teknologi'],
        ]);
    }
}
