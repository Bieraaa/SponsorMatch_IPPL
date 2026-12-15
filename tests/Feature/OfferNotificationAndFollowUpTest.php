<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\FollowUpLog;
use App\Models\Kategori;
use App\Models\Offer;
use App\Models\Proposal;
use App\Models\SponsorMatch;
use App\Models\Subscription;
use App\Models\TrackingPipeline;
use App\Models\User;
use App\Notifications\OfferActivityNotification;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kelompok 4 — Notifikasi penawaran (E1), konteks proposal (E2),
 * penyaringan proposal lewat/selesai dari Perlu Follow Up (E3),
 * dan cooldown follow-up 24 jam bergulir di server dengan WIB (E4).
 */
class OfferNotificationAndFollowUpTest extends TestCase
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

    public function test_incoming_counter_accept_and_reject_offers_dispatch_in_app_notifications_without_pii(): void
    {
        $eo = User::factory()->create([
            'name' => 'EO Cipta Karya',
            'email' => 'eo-rahasia@example.test',
            'nomor_telepon' => '081234567890',
        ]);
        $company = User::factory()->company()->create([
            'email' => 'company-rahasia@example.test',
            'nomor_telepon' => '089876543210',
        ]);
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Mitra Sponsor',
            'industry' => 'Teknologi',
            'sponsorship_min' => 5_000_000,
            'sponsorship_max' => 50_000_000,
        ]);

        // Beri EO Premium agar boleh counter offer.
        Subscription::create([
            'user_id' => $eo->id,
            'plan_key' => 'premium_eo',
            'role' => 'eo',
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
        ]);

        $proposal = $this->makeProposal($eo, 'Festival Inovasi Mahasiswa', now()->addDays(20), now()->addDays(22));
        $tracking = TrackingPipeline::create([
            'idProposal' => $proposal->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'viewed',
            'initiatedBy' => 'Event_Organizer',
        ]);

        // 1. Perusahaan mengirim penawaran -> EO menerima notifikasi `offer_received`.
        $this->actingAs($company)
            ->post(route('sponsor.proposals.offer', $tracking), [
                'support_type' => 'Dana',
                'amount' => 15_000_000,
                'message' => 'Dukungan awal.',
            ])
            ->assertRedirect();

        $eoNotif = $eo->notifications()->where('type', OfferActivityNotification::class)->firstOrFail();
        $this->assertSame('offer_received', $eoNotif->data['kind']);
        $this->assertStringContainsString('Festival Inovasi Mahasiswa', (string) $eoNotif->data['message']);
        $this->assertStringContainsString('PT Mitra Sponsor', (string) $eoNotif->data['message']);
        $this->assertNoPii($eoNotif->data, [$eo->email, $company->email, '081234567890', '089876543210']);

        $initialOffer = Offer::query()->firstOrFail();

        // 2. EO mengirim counter offer -> Perusahaan menerima notifikasi `offer_countered`.
        $this->actingAs($eo)
            ->post(route('offers.respond', $initialOffer), [
                'action' => 'counter',
                'support_type' => 'Dana',
                'amount' => 22_000_000,
                'message' => 'Penawaran balik EO.',
            ])
            ->assertRedirect();

        $companyCounterNotif = $company->notifications()
            ->where('type', OfferActivityNotification::class)
            ->firstOrFail();
        $this->assertSame('offer_countered', $companyCounterNotif->data['kind']);
        $this->assertStringContainsString('Festival Inovasi Mahasiswa', (string) $companyCounterNotif->data['message']);
        $this->assertNoPii($companyCounterNotif->data, [$eo->email, $company->email, '081234567890', '089876543210']);

        $counterOffer = Offer::query()->where('parent_offer_id', $initialOffer->idOffer)->firstOrFail();

        // 3. Perusahaan menyetujui counter offer -> KEDUA pihak (EO & Perusahaan) menerima notifikasi `offer_accepted`.
        $this->actingAs($company)
            ->post(route('offers.respond', $counterOffer), [
                'action' => 'accept',
            ])
            ->assertRedirect();

        $eoAccepted = $eo->notifications()
            ->where('type', OfferActivityNotification::class)
            ->get()
            ->first(fn ($n) => ($n->data['kind'] ?? null) === 'offer_accepted');
        $companyAccepted = $company->notifications()
            ->where('type', OfferActivityNotification::class)
            ->get()
            ->first(fn ($n) => ($n->data['kind'] ?? null) === 'offer_accepted');

        $this->assertNotNull($eoAccepted);
        $this->assertNotNull($companyAccepted);
        $this->assertStringContainsString('Festival Inovasi Mahasiswa', (string) $eoAccepted->data['message']);
        $this->assertStringContainsString('Festival Inovasi Mahasiswa', (string) $companyAccepted->data['message']);
        $this->assertNoPii($eoAccepted->data, [$eo->email, $company->email]);
        $this->assertNoPii($companyAccepted->data, [$eo->email, $company->email]);

        // 4. Penolakan mengirim notifikasi ke pengirim penawaran.
        $proposal2 = $this->makeProposal($eo, 'Seminar Cloud 2026', now()->addDays(25), now()->addDays(26));
        $tracking2 = TrackingPipeline::create([
            'idProposal' => $proposal2->idProposal,
            'company_user_id' => $company->id,
            'stage' => 'negotiating',
            'initiatedBy' => 'Event_Organizer',
        ]);
        $offer2 = Offer::create([
            'idTracking' => $tracking2->idTracking,
            'from_user_id' => $company->id,
            'support_type' => 'Dana',
            'amount' => 10_000_000,
            'status' => 'pending',
        ]);

        $this->actingAs($eo)
            ->post(route('offers.respond', $offer2), [
                'action' => 'reject',
                'reject_reason' => 'Anggaran belum sesuai.',
            ])
            ->assertRedirect();

        $companyRejected = $company->notifications()
            ->where('type', OfferActivityNotification::class)
            ->get()
            ->first(fn ($n) => ($n->data['kind'] ?? null) === 'offer_rejected');
        $this->assertNotNull($companyRejected);
        $this->assertStringContainsString('Seminar Cloud 2026', (string) $companyRejected->data['message']);
    }

    public function test_company_interest_confirmation_notifies_both_eo_and_company(): void
    {
        $eo = User::factory()->create();
        $company = User::factory()->company()->create();
        CompanyProfile::create([
            'idUser' => $company->id,
            'companyName' => 'PT Pendukung Acara',
            'industry' => 'Teknologi',
            'sponsorship_min' => 5_000_000,
            'sponsorship_max' => 50_000_000,
        ]);

        $proposal = $this->makeProposal($eo, 'Konferensi Keamanan Siber', now()->addDays(15), now()->addDays(17));
        SponsorMatch::create([
            'direction' => SponsorMatch::DIRECTION_COMPANY_TO_EO,
            'company_user_id' => $company->id,
            'idProposal' => $proposal->idProposal,
            'score' => 88,
            'factors' => ['category' => 100],
            'generateAt' => now(),
        ]);

        $this->actingAs($company)
            ->post(route('company.recommendations.interest', $proposal), [
                'support_type' => 'Dana',
                'amount' => 20_000_000,
                'message' => 'Siap mendukung acara ini.',
            ])
            ->assertRedirect();

        $this->assertSame(1, $eo->notifications()->where('type', OfferActivityNotification::class)->count());
        $this->assertSame(1, $company->notifications()->where('type', OfferActivityNotification::class)->count());
    }

    public function test_follow_up_excludes_ended_and_completed_proposals_and_enforces_24h_rolling_cooldown_in_wib(): void
    {
        $baseTime = Carbon::create(2026, 12, 15, 10, 30, 0, 'Asia/Jakarta')->utc();
        Carbon::setTestNow($baseTime);

        try {
            $eo = User::factory()->create();
            $company = User::factory()->company()->create();
            CompanyProfile::create([
                'idUser' => $company->id,
                'companyName' => 'PT Sponsor Aktif',
                'industry' => 'Teknologi',
            ]);

            // A. Proposal baru dikirim 2 jam lalu -> TIDAK boleh follow up & tidak muncul di Perlu Follow Up.
            $freshProposal = $this->makeProposal($eo, 'Acara Baru Dikirim', now()->addDays(10), now()->addDays(12));
            $freshTracking = TrackingPipeline::create([
                'idProposal' => $freshProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);
            $freshTracking->forceFill(['createdAt' => $baseTime->copy()->subHours(2)])->save();

            // B. Proposal sudah lewat tanggal (end_date kemarin) meski dikirim 5 hari lalu -> TIDAK muncul & ditolak server.
            $endedProposal = $this->makeProposal($eo, 'Acara Sudah Lewat', now()->subDays(4), now()->subDay());
            $endedTracking = TrackingPipeline::create([
                'idProposal' => $endedProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);
            $endedTracking->forceFill(['createdAt' => $baseTime->copy()->subDays(5)])->save();

            // C. Proposal sudah deal/done -> TIDAK muncul & ditolak server.
            $doneProposal = $this->makeProposal($eo, 'Acara Sudah Deal', now()->addDays(10), now()->addDays(12));
            $doneTracking = TrackingPipeline::create([
                'idProposal' => $doneProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'done',
                'initiatedBy' => 'Event_Organizer',
            ]);
            $doneTracking->forceFill(['createdAt' => $baseTime->copy()->subDays(5)])->save();

            // D. Proposal aktif yang dikirim 25 jam lalu -> MUNCUL di Perlu Follow Up & boleh di-follow up.
            $readyProposal = $this->makeProposal($eo, 'Acara Siap Follow Up', now()->addDays(10), now()->addDays(12));
            $readyTracking = TrackingPipeline::create([
                'idProposal' => $readyProposal->idProposal,
                'company_user_id' => $company->id,
                'stage' => 'sent',
                'initiatedBy' => 'Event_Organizer',
            ]);
            $readyTracking->forceFill(['createdAt' => $baseTime->copy()->subHours(25)])->save();

            // Cek panel "Perlu Follow Up Proposal": hanya D yang muncul!
            $props = $this->actingAs($eo)
                ->get(route('proposals.index'))
                ->assertOk()
                ->viewData('page')['props'];

            $followUpIds = collect($props['followUps']['items'])->pluck('proposalId')->all();
            $this->assertSame([$readyProposal->idProposal], $followUpIds);

            // Coba hit langsung endpoint follow-up untuk proposal baru dikirim (< 24 jam): ditolak server dengan waktu WIB.
            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $freshTracking))
                ->assertRedirect()
                ->assertSessionHasErrors('follow_up');

            $freshError = (string) session('errors')->first('follow_up');
            $this->assertStringContainsString('WIB', $freshError);
            $this->assertSame(0, FollowUpLog::where('idTracking', $freshTracking->idTracking)->count());

            // Coba hit langsung endpoint follow-up untuk proposal lewat tanggal dan selesai: keduanya ditolak.
            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $endedTracking))
                ->assertRedirect()
                ->assertSessionHasErrors('follow_up');
            $this->assertSame(0, FollowUpLog::where('idTracking', $endedTracking->idTracking)->count());

            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $doneTracking))
                ->assertRedirect()
                ->assertSessionHasErrors('follow_up');
            $this->assertSame(0, FollowUpLog::where('idTracking', $doneTracking->idTracking)->count());

            // Follow-up pertama untuk proposal D (>= 24 jam setelah kirim): BERHASIL!
            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $readyTracking))
                ->assertRedirect()
                ->assertSessionHasNoErrors();
            $this->assertSame(1, FollowUpLog::where('idTracking', $readyTracking->idTracking)->count());

            // Follow-up kedua segera (atau 12 jam kemudian): DITOLAK oleh cooldown 24 jam bergulir!
            Carbon::setTestNow($baseTime->copy()->addHours(12));
            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $readyTracking))
                ->assertRedirect()
                ->assertSessionHasErrors('follow_up');
            $cooldownError = (string) session('errors')->first('follow_up');
            $this->assertStringContainsString('24 jam', $cooldownError);
            $this->assertStringContainsString('WIB', $cooldownError);
            $this->assertSame(1, FollowUpLog::where('idTracking', $readyTracking->idTracking)->count());

            // 24 jam + 1 menit setelah follow-up pertama: BERHASIL lagi!
            Carbon::setTestNow($baseTime->copy()->addHours(24)->addMinute());
            $this->actingAs($eo)
                ->post(route('proposals.tindak-lanjut', $readyTracking))
                ->assertRedirect()
                ->assertSessionHasNoErrors();
            $this->assertSame(2, FollowUpLog::where('idTracking', $readyTracking->idTracking)->count());
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $forbiddenValues
     */
    private function assertNoPii(array $data, array $forbiddenValues): void
    {
        $serialized = json_encode($data, JSON_UNESCAPED_UNICODE) ?: '';

        foreach ($forbiddenValues as $value) {
            $this->assertStringNotContainsString($value, $serialized);
        }
    }

    private function makeProposal(User $eo, string $title, CarbonInterface $start, CarbonInterface $end): Proposal
    {
        return Proposal::create([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => $title,
            'desctiption' => 'Deskripsi proposal.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 30_000_000,
            'benefits' => 'Logo panggung utama',
            'file_path' => 'proposals/sample.pdf',
            'status' => 'published',
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ]);
    }
}
