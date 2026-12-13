<?php

namespace Tests\Feature;

use App\Models\Kategori;
use App\Models\Proposal;
use App\Models\UsageToken;
use App\Models\User;
use App\Services\FeatureGate;
use App\Services\SubscriptionService;
use App\Services\UsageTokenBackfillService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Fase P1.1 — kuota token mingguan Reguler (reset setiap Senin 00:00 WIB,
 * dihitung dalam UTC tanpa scheduler, ledger usage_tokens permanen).
 */
class WeeklyTokenQuotaTest extends TestCase
{
    use RefreshDatabase;

    private Kategori $kategori;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');

        config()->set('subscription.token_period.timezone', 'Asia/Jakarta');

        $this->kategori = Kategori::create([
            'name' => 'Teknologi',
            'deskripsiKategori' => 'Acara teknologi.',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_regular_eo_tokens_exhausted_refill_next_week_while_ledger_remains_intact(): void
    {
        // Rabu, 16 Des 2026 pukul 14:00 WIB (07:00 UTC).
        $wednesdayWib = Carbon::create(2026, 12, 16, 14, 0, 0, 'Asia/Jakarta')->utc();
        Carbon::setTestNow($wednesdayWib);

        $eo = User::factory()->create();

        for ($i = 1; $i <= 5; $i++) {
            $this->actingAs($eo)
                ->post(route('proposals.store'), $this->proposalPayload("Proposal Minggu 1 #{$i}"))
                ->assertRedirect();
        }

        // Proposal ke-6 pada minggu yang sama ditolak.
        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Proposal Ke-6 Ditolak'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame(5, UsageToken::query()->where('user_id', $eo->id)->count());
        $this->assertSame(0, app(SubscriptionService::class)->remainingTokens($eo, 'proposal_upload'));

        // Lompat ke minggu berikutnya: Senin, 21 Des 2026 pukul 09:00 WIB.
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 9, 0, 0, 'Asia/Jakarta')->utc());

        $service = app(SubscriptionService::class);
        $this->assertSame(0, $service->usedTokens($eo, 'proposal_upload'));
        $this->assertSame(5, $service->remainingTokens($eo, 'proposal_upload'));

        // Ledger lama TIDAK dihapus/diubah.
        $this->assertSame(5, UsageToken::query()->where('user_id', $eo->id)->count());

        // Proposal baru berhasil dibuat dan mencatat baris token ke-6 di ledger.
        $this->actingAs($eo)
            ->post(route('proposals.store'), $this->proposalPayload('Proposal Minggu 2 #1'))
            ->assertRedirect();

        $this->assertSame(6, UsageToken::query()->where('user_id', $eo->id)->count());
        $this->assertSame(1, $service->usedTokens($eo, 'proposal_upload'));
        $this->assertSame(4, $service->remainingTokens($eo, 'proposal_upload'));
    }

    public function test_exact_monday_midnight_wib_boundary_resets_quota(): void
    {
        $company = User::factory()->company()->create();
        $gate = app(FeatureGate::class);
        $service = app(SubscriptionService::class);

        // Minggu, 20 Des 2026 pukul 10:00 WIB — habiskan 3 token offer_send.
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 10, 0, 0, 'Asia/Jakarta')->utc());

        for ($i = 1; $i <= 3; $i++) {
            $gate->consume($company, 'offer_send', 'offer', $i);
        }

        // Batas tepat 1 detik sebelum reset: Minggu 23:59:59 WIB (16:59:59 UTC).
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 23, 59, 59, 'Asia/Jakarta')->utc());

        $beforeReset = $service->usage($company, 'offer_send');
        $this->assertSame(3, $beforeReset['used']);
        $this->assertSame(0, $beforeReset['remaining']);
        $this->assertSame('2026-12-20T17:00:00+00:00', $beforeReset['resets_at']);

        // Tepat Senin 00:00:00 WIB (2026-12-20 17:00:00 UTC) → terisi ulang penuh!
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 0, 0, 0, 'Asia/Jakarta')->utc());

        $atReset = $service->usage($company, 'offer_send');
        $this->assertSame(0, $atReset['used']);
        $this->assertSame(3, $atReset['remaining']);
        $this->assertSame('2026-12-27T17:00:00+00:00', $atReset['resets_at']);
    }

    public function test_timezone_configuration_controls_weekly_boundary_in_utc(): void
    {
        // Asia/Makassar = UTC+8 → Senin 00:00 WITA = Minggu 16:00:00 UTC.
        config()->set('subscription.token_period.timezone', 'Asia/Makassar');

        $eo = User::factory()->create();
        $gate = app(FeatureGate::class);
        $service = app(SubscriptionService::class);

        Carbon::setTestNow(Carbon::create(2026, 12, 20, 23, 30, 0, 'Asia/Makassar')->utc());
        $gate->consume($eo, 'proposal_upload', 'proposal', 1);

        // Minggu 23:59:59 WITA (15:59:59 UTC) — masih periode lama.
        Carbon::setTestNow(Carbon::create(2026, 12, 20, 23, 59, 59, 'Asia/Makassar')->utc());
        $this->assertSame(1, $service->usedTokens($eo, 'proposal_upload'));
        $this->assertSame('2026-12-20T16:00:00+00:00', $service->usage($eo, 'proposal_upload')['resets_at']);

        // Senin 00:00:00 WITA (16:00:00 UTC) — sudah periode baru (meski di WIB baru 23:00 Minggu).
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 0, 0, 0, 'Asia/Makassar')->utc());
        $this->assertSame(0, $service->usedTokens($eo, 'proposal_upload'));
        $this->assertSame(5, $service->remainingTokens($eo, 'proposal_upload'));
        $this->assertSame('2026-12-27T16:00:00+00:00', $service->usage($eo, 'proposal_upload')['resets_at']);
    }

    public function test_premium_stays_unlimited_and_reverts_to_current_week_quota_after_expiry(): void
    {
        $eo = User::factory()->create();
        $gate = app(FeatureGate::class);
        $service = app(SubscriptionService::class);

        // Selasa 15 Des 2026 10:00 WIB: pakai 2 token sebagai Reguler.
        Carbon::setTestNow(Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Jakarta')->utc());
        $gate->consume($eo, 'proposal_upload', 'proposal', 101);
        $gate->consume($eo, 'proposal_upload', 'proposal', 102);
        $this->assertSame(3, $service->remainingTokens($eo, 'proposal_upload'));

        // Upgrade ke Premium selama 2 hari (berakhir Kamis 17 Des 10:00 WIB).
        $service->grant($eo, 'premium_eo', now(), 2);
        $premiumUsage = $service->usage($eo, 'proposal_upload');
        $this->assertTrue($premiumUsage['is_premium']);
        $this->assertTrue($premiumUsage['unlimited']);
        $this->assertNull($premiumUsage['limit']);
        $this->assertNull($premiumUsage['remaining']);
        $this->assertNull($premiumUsage['resets_at']);

        // Selama Premium, consume() tidak mencatat token.
        $gate->consume($eo, 'proposal_upload', 'proposal', 103);
        $this->assertSame(2, UsageToken::query()->where('user_id', $eo->id)->count());

        // Kamis 17 Des 2026 11:00 WIB (masih minggu yang sama): Premium kedaluwarsa.
        Carbon::setTestNow(Carbon::create(2026, 12, 17, 11, 0, 0, 'Asia/Jakarta')->utc());
        $service->forget($eo);

        $revertedUsage = $service->usage($eo, 'proposal_upload');
        $this->assertFalse($revertedUsage['is_premium']);
        $this->assertSame(2, $revertedUsage['used']);
        $this->assertSame(3, $revertedUsage['remaining']);
        $this->assertSame('2026-12-20T17:00:00+00:00', $revertedUsage['resets_at']);

        // Senin berikutnya: kuota kembali 5/5 penuh.
        Carbon::setTestNow(Carbon::create(2026, 12, 21, 0, 0, 0, 'Asia/Jakarta')->utc());
        $this->assertSame(5, $service->remainingTokens($eo, 'proposal_upload'));
    }

    public function test_backfill_preserves_historical_timestamps_so_old_items_do_not_consume_current_week(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Jakarta')->utc());

        $eo = User::factory()->create();

        // 5 proposal dari minggu lalu + 1 proposal minggu ini (sebelum ledger diisi).
        for ($i = 1; $i <= 5; $i++) {
            DB::table('proposal')->insert([
                'idUser' => $eo->id,
                'idKategori' => $this->kategori->idKategori,
                'title' => "Proposal Lama {$i}",
                'desctiption' => 'Deskripsi proposal lama.',
                'target_audience' => 'Mahasiswa',
                'location' => 'Jakarta',
                'needType' => 'Dana',
                'budgetMin' => 10_000_000,
                'budgetMax' => 20_000_000,
                'benefits' => 'Logo',
                'file_path' => "proposals/old-{$i}.pdf",
                'status' => 'published',
                'start_date' => now()->addMonth()->toDateString(),
                'end_date' => now()->addMonth()->addDay()->toDateString(),
                'createdAt' => Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Jakarta')->utc(),
                'updateAt' => Carbon::create(2026, 12, 10, 12, 0, 0, 'Asia/Jakarta')->utc(),
            ]);
        }

        DB::table('proposal')->insert([
            'idUser' => $eo->id,
            'idKategori' => $this->kategori->idKategori,
            'title' => 'Proposal Minggu Ini',
            'desctiption' => 'Deskripsi proposal minggu ini.',
            'target_audience' => 'Mahasiswa',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 20_000_000,
            'benefits' => 'Logo',
            'file_path' => 'proposals/curr-1.pdf',
            'status' => 'published',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
            'createdAt' => Carbon::create(2026, 12, 15, 12, 0, 0, 'Asia/Jakarta')->utc(),
            'updateAt' => Carbon::create(2026, 12, 15, 12, 0, 0, 'Asia/Jakarta')->utc(),
        ]);

        app(UsageTokenBackfillService::class)->backfill();

        // Seluruh 6 baris ada di ledger, namun hanya 1 yang masuk minggu berjalan.
        $this->assertSame(6, UsageToken::query()->where('user_id', $eo->id)->count());
        $service = app(SubscriptionService::class);
        $this->assertSame(1, $service->usedTokens($eo, 'proposal_upload'));
        $this->assertSame(4, $service->remainingTokens($eo, 'proposal_upload'));
    }

    public function test_inertia_props_expose_resets_at_on_billing_and_proposals(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 16, 10, 0, 0, 'Asia/Jakarta')->utc());
        $eo = User::factory()->create();

        $this->actingAs($eo)
            ->get(route('proposals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usage.limit', 5)
                ->where('usage.remaining', 5)
                ->where('usage.resets_at', '2026-12-20T17:00:00+00:00'),
            );

        $this->actingAs($eo)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('usage.proposal_upload.resets_at', '2026-12-20T17:00:00+00:00'),
            );
    }

    /**
     * @return array<string, mixed>
     */
    private function proposalPayload(string $title): array
    {
        return [
            'title' => $title,
            'idKategori' => $this->kategori->idKategori,
            'desctiption' => 'Deskripsi proposal acara untuk verifikasi kuota mingguan.',
            'target_audience' => 'Mahasiswa dan komunitas',
            'location' => 'Jakarta',
            'needType' => 'Dana',
            'budgetMin' => 10_000_000,
            'budgetMax' => 25_000_000,
            'benefits' => 'Logo di panggung utama dan media sosial',
            'start_date' => now()->addMonth()->toDateString(),
            'end_date' => now()->addMonth()->addDay()->toDateString(),
            'file' => UploadedFile::fake()->create('proposal.pdf', 100, 'application/pdf'),
        ];
    }
}
