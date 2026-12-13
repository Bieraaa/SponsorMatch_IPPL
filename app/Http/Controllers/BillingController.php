<?php

namespace App\Http\Controllers;

use App\Exceptions\MidtransConfigurationException;
use App\Exceptions\MidtransRequestException;
use App\Models\Payment;
use App\Services\MidtransClient;
use App\Services\PaymentService;
use App\Services\SubscriptionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Halaman langganan & pembayaran.
 *
 * Status langganan memakai sumber kebenaran (`subscriptions` +
 * `SubscriptionService`) dan riwayat diambil dari tabel `payments`.
 * Transaksi Midtrans sandbox dibuat lewat `PaymentService`; halaman redirect
 * TIDAK mengaktifkan Premium (hanya webhook / pengecekan server-ke-server).
 *
 * Metode pembayaran tidak di-hardcode — dipilih di halaman checkout Midtrans.
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly MidtransClient $midtrans,
        private readonly PaymentService $payments,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        abort_unless($user, 403);

        if ($user->isAdmin()) {
            return to_route('admin.dashboard');
        }

        // Status langganan dan tagihan kedaluwarsa dievaluasi lazy hanya
        // untuk user yang sedang login (tanpa scheduler).
        $isPremium = $this->subscriptions->isPremium($user);
        $this->payments->expireStalePayments($user);

        $currentPlan = $isPremium ? 'premium' : 'free';
        $roleKey = $user->isCompany() ? 'sponsor' : 'eo';
        $premiumPlan = (array) config("subscription.plans.{$roleKey}", []);
        $paymentReady = $this->paymentReady();

        return Inertia::render('billing/Index', [
            'role' => $user->isCompany() ? 'company' : 'eo',
            // Suspended hanya boleh membaca riwayat. Pembelian baru dan
            // perubahan paket dikunci untuk akun non-verified/non-active.
            'can_purchase' => $user->canUseMainFeatures(),
            'current_plan' => $currentPlan,
            'current_plan_label' => $isPremium ? 'Premium' : 'Reguler',
            'current_plan_ends_at' => $this->subscriptions->endsAt($user)?->toIso8601String(),
            'plans' => [
                [
                    'key' => 'free',
                    'name' => 'Reguler',
                    'description' => 'Cukup untuk mulai membangun kolaborasi sponsorship.',
                    'price' => 0,
                    'duration_days' => 30,
                    'features' => $this->freeFeatures($roleKey),
                    'highlight' => false,
                ],
                [
                    'key' => 'premium',
                    'name' => (string) ($premiumPlan['name'] ?? 'Premium'),
                    'description' => (string) ($premiumPlan['description'] ?? 'Untuk tim yang aktif mengelola banyak kolaborasi.'),
                    'price' => (int) ($premiumPlan['price'] ?? 0),
                    'duration_days' => (int) ($premiumPlan['duration_days'] ?? 30),
                    'features' => $this->premiumFeatures($roleKey),
                    'highlight' => true,
                ],
            ],
            'invoices' => $user->payments()
                ->limit(20)
                ->get()
                ->map(fn (Payment $payment) => $this->invoice($payment))
                ->values(),
            'usage' => [
                'proposal_upload' => $this->subscriptions->usage($user, 'proposal_upload'),
                'offer_send' => $this->subscriptions->usage($user, 'offer_send'),
                'campaign_create' => $this->subscriptions->usage($user, 'campaign_create'),
            ],
            'payment_ready' => $paymentReady,
            'payment_message' => $paymentReady ? null : 'Pembayaran belum dikonfigurasi',
        ]);
    }

    /**
     * Buat transaksi Midtrans sandbox. Harga/paket diambil server, bukan client.
     */
    public function subscribe(Request $request): SymfonyResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return to_route('admin.dashboard');
        }

        try {
            $payment = $this->payments->createPayment(
                $user,
                $request->input('plan'),
            );
        } catch (MidtransConfigurationException $exception) {
            return back()->withErrors(['billing' => $exception->getMessage()]);
        }

        if (filled($payment->invoice_url)) {
            return Inertia::location($payment->invoice_url);
        }

        return back()->withErrors([
            'billing' => 'Transaksi berhasil dibuat tetapi tautan pembayaran tidak tersedia.',
        ]);
    }

    /**
     * Pengecekan status server-ke-server (fallback bila webhook tidak sampai).
     * Memakai logika aktivasi yang sama dengan webhook.
     */
    public function checkPayment(Request $request, Payment $payment): RedirectResponse
    {
        try {
            $updated = $this->payments->checkStatus($request->user(), $payment);
        } catch (MidtransConfigurationException|MidtransRequestException $exception) {
            return back()->withErrors(['billing' => $exception->getMessage()]);
        }

        Inertia::flash('toast', [
            'type' => $updated->status === 'paid' ? 'success' : 'info',
            'message' => match ($updated->status) {
                'paid' => 'Pembayaran terverifikasi. Paket Premium sudah aktif.',
                'expired' => 'Tagihan pembayaran telah kedaluwarsa.',
                'failed' => 'Pembayaran gagal atau dibatalkan.',
                default => 'Pembayaran masih berstatus menunggu di Midtrans.',
            },
        ]);

        return back();
    }

    /**
     * Tujuan redirect Midtrans. TIDAK pernah mempercayai parameter status dari
     * query string URL. Bila `order_id` milik user yang login berstatus pending,
     * controller memicu verifikasi server-ke-server (Status API) agar pembayaran
     * di lingkungan lokal tanpa tunnel tetap bisa terverifikasi otomatis.
     */
    public function paymentCallback(Request $request): RedirectResponse
    {
        $user = $request->user();
        $orderId = trim((string) $request->query('order_id', ''));

        if ($user !== null && $orderId !== '') {
            $payment = Payment::query()
                ->where('user_id', $user->id)
                ->where('provider', 'midtrans')
                ->where('external_id', $orderId)
                ->where('status', 'pending')
                ->first();

            if ($payment !== null) {
                try {
                    $updated = $this->payments->checkStatus($user, $payment);

                    if ($updated->status === 'paid') {
                        Inertia::flash('toast', [
                            'type' => 'success',
                            'message' => 'Pembayaran terverifikasi. Paket Premium sudah aktif.',
                        ]);

                        return to_route('billing.index');
                    }
                } catch (MidtransConfigurationException|MidtransRequestException $exception) {
                    return to_route('billing.index')->withErrors([
                        'billing' => $exception->getMessage(),
                    ]);
                }
            }
        }

        Inertia::flash('toast', [
            'type' => 'info',
            'message' => 'Pembayaran sedang diproses. Status langganan akan diperbarui otomatis.',
        ]);

        return to_route('billing.index');
    }

    /**
     * Penjaga yang SAMA dengan pembuatan transaksi (MidtransClient): mode
     * sandbox, server key berawalan SB-Mid-server-, dan signature secret
     * terisi. Selain itu halaman menampilkan "Pembayaran belum dikonfigurasi".
     */
    private function paymentReady(): bool
    {
        return $this->midtrans->isConfigured();
    }

    /**
     * @return array<int, string>
     */
    private function freeFeatures(string $role): array
    {
        $regularRecs = max(1, (int) config('subscription.recommendation_limits.regular', 5));

        if ($role === 'sponsor') {
            $offers = (int) config('subscription.free_limits.sponsor.offer_send', 3);
            $campaigns = (int) config('subscription.free_limits.sponsor.campaign_create', 3);

            return [
                'Profil perusahaan dan pencarian mitra',
                $offers.' token penawaran dan '.$campaigns.' token campaign per minggu (terisi ulang setiap Senin)',
                'Hingga '.$regularRecs.' rekomendasi event teratas',
                'Terima/tolak penawaran tanpa batas',
                'Riwayat kolaborasi dasar',
            ];
        }

        $proposals = (int) config('subscription.free_limits.eo.proposal_upload', 5);

        return [
            'Profil Event Organizer dan pencarian sponsor',
            $proposals.' token unggah proposal per minggu (terisi ulang setiap Senin)',
            'Hingga '.$regularRecs.' rekomendasi sponsor teratas',
            'Terima/tolak penawaran tanpa batas',
            'Riwayat kolaborasi dasar',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function premiumFeatures(string $role): array
    {
        $premiumRecs = max(
            1,
            (int) config(
                'subscription.recommendation_limits.premium',
                (int) config('recommendation.limits.max_candidates', 24),
            ),
        );
        $extractionMultiplier = max(1, (int) config('extraction.rate_limit.premium_per_user_multiplier', 3));

        if ($role === 'sponsor') {
            return [
                'Semua fitur Reguler',
                'Penawaran dan campaign tanpa batas mingguan',
                'Cakupan rekomendasi lebih luas (hingga '.$premiumRecs.' proposal)',
                'Filter lanjutan multi-kriteria yang bisa disimpan',
                'Insight EO pembuka campaign dan pengirim proposal',
                'Notifikasi proaktif saat ada proposal event baru yang cocok',
                'Bookmark mitra potensial dengan catatan pribadi',
                'Batas ekstraksi PDF lebih longgar ('.$extractionMultiplier.'x batas Reguler)',
                'Badge Premium pada profil publik',
                'Riwayat kolaborasi dan ulasan',
            ];
        }

        return [
            'Semua fitur Reguler',
            'Unggah proposal tanpa batas mingguan',
            'Cakupan rekomendasi lebih luas (hingga '.$premiumRecs.' perusahaan)',
            'Filter lanjutan multi-kriteria yang bisa disimpan',
            'Daftar perusahaan dan notifikasi saat proposal dibuka',
            'Negosiasi balik (counter offer)',
            'Follow-up otomatis berkala ke mitra kolaborasi sebelumnya',
            'Bookmark mitra potensial dengan catatan pribadi',
            'Batas ekstraksi PDF lebih longgar ('.$extractionMultiplier.'x batas Reguler)',
            'Badge Premium pada profil publik',
            'Riwayat kolaborasi dan ulasan',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invoice(Payment $payment): array
    {
        $isMidtrans = $payment->provider === 'midtrans';
        $canCheck = $payment->status === 'pending' && $isMidtrans && filled($payment->external_id);
        $awaitingVerification = $payment->isAwaitingVerification();

        return [
            'id' => $payment->id,
            'number' => $payment->external_id ?: 'INV-'.$payment->id,
            'date' => $payment->created_at?->format('d M Y') ?? '-',
            'amount' => (int) $payment->amount,
            'provider' => $payment->provider ?: 'xendit',
            'status' => $awaitingVerification
                ? 'Menunggu verifikasi pembayaran'
                : match ($payment->status) {
                    'paid' => 'Lunas',
                    'pending' => 'Menunggu pembayaran',
                    'expired' => 'Kedaluwarsa',
                    'failed' => 'Gagal',
                    default => ucfirst($payment->status),
                },
            'status_key' => $awaitingVerification ? 'awaiting_verification' : $payment->status,
            'verification_notice' => $awaitingVerification
                ? 'Verifikasi otomatis ke penyedia pembayaran belum berhasil. Klik "Cek status" beberapa saat lagi.'
                : null,
            'can_check' => $canCheck,
            'check_url' => route('billing.payments.check', $payment),
            'check_unavailable_message' => $payment->status === 'pending' && ! $canCheck
                ? 'Pengecekan status otomatis hanya tersedia untuk pembayaran Midtrans.'
                : null,
        ];
    }
}
