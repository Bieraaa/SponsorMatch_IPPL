<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\VerificationStatus;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\PaymentProblemNotification;
use App\Notifications\PaymentSuccessNotification;
use App\Services\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Pekerjaan 2 — transaksi Midtrans Sandbox, webhook, idempotensi, aktivasi.
 *
 * Tidak ada jaringan nyata: setiap request HTTP memakai `Http::fake()` dan
 * `Http::preventStrayRequests()`. Signature memakai Signature Secret Key;
 * nilainya boleh sama dengan Server Key untuk akun lama, dan nilai kunci tidak
 * pernah di-assert masuk ke pesan/log.
 */
class MidtransPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const SERVER_KEY = 'SB-Mid-server-test';

    private const SIGNATURE_SECRET = 'signature-secret-test';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        config()->set('subscription.midtrans.mode', 'sandbox');
        config()->set('subscription.midtrans.server_key', self::SERVER_KEY);
        config()->set('subscription.midtrans.client_key', 'SB-Mid-client-test');
        config()->set('subscription.midtrans.signature_secret_key', self::SIGNATURE_SECRET);
        config()->set('subscription.midtrans.verify_with_status_api', true);
        config()->set('subscription.midtrans.expiry_hours', 24);
    }

    public function test_checkout_uses_server_price_minimal_payload_and_redirect_url(): void
    {
        $user = User::factory()->create();
        $this->fakeSnap();

        $this->actingAs($user)
            ->post(route('billing.subscribe'), [
                'plan' => $this->planKey($user),
                'amount' => 1,
                'price' => 1,
            ])
            ->assertRedirect($this->redirectUrl());

        $payment = Payment::firstOrFail();

        $this->assertSame('midtrans', $payment->provider);
        $this->assertSame(99_000, $payment->amount);
        $this->assertSame('IDR', $payment->currency);
        $this->assertSame('pending', $payment->status);
        $this->assertSame($this->redirectUrl(), $payment->invoice_url);
        $this->assertSame('snap-token-test', $payment->snap_token);
        $this->assertMatchesRegularExpression('/^SM-\d+-[A-Z0-9]{10}$/', (string) $payment->external_id);
        $this->assertLessThanOrEqual(50, strlen((string) $payment->external_id));

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://app.sandbox.midtrans.com/snap/v1/transactions') {
                return false;
            }

            $authorization = $request->header('Authorization')[0] ?? '';

            return $request->method() === 'POST'
                && $authorization === 'Basic '.base64_encode(self::SERVER_KEY.':')
                && $request['transaction_details']['order_id'] === Payment::firstOrFail()->external_id
                && $request['transaction_details']['gross_amount'] === 99_000
                && count($request['item_details']) === 1
                && $request['item_details'][0]['price'] === 99_000
                && $request['item_details'][0]['quantity'] === 1
                && $request['expiry']['duration'] === 24
                && $request['callbacks']['finish'] === route('billing.payment.callback')
                && ! isset($request['customer_details']);
        });
    }

    public function test_plan_must_match_the_account_role(): void
    {
        $company = User::factory()->company()->create();
        $this->fakeSnap();

        $this->actingAs($company)
            ->post(route('billing.subscribe'), ['plan' => 'premium_eo'])
            ->assertSessionHasErrors('plan');

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_sandbox_guard_rejects_wrong_mode_key_or_missing_signature_before_http(): void
    {
        $this->fakeSnap();

        $cases = [
            ['subscription.midtrans.server_key' => 'Mid-server-production'],
            ['subscription.midtrans.mode' => 'production'],
            ['subscription.midtrans.signature_secret_key' => ''],
        ];

        foreach ($cases as $overrides) {
            foreach ($overrides as $key => $value) {
                config()->set($key, $value);
            }

            $user = User::factory()->create();

            $this->actingAs($user)
                ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
                ->assertSessionHasErrors('billing');

            $this->assertSame(0, Payment::count());

            // Kembalikan konfigurasi valid untuk kasus berikutnya.
            config()->set('subscription.midtrans.mode', 'sandbox');
            config()->set('subscription.midtrans.server_key', self::SERVER_KEY);
            config()->set('subscription.midtrans.signature_secret_key', self::SIGNATURE_SECRET);
        }

        Http::assertNothingSent();
    }

    public function test_failed_snap_creation_marks_failed_and_redacts_secrets(): void
    {
        $user = User::factory()->create();

        $this->resetHttp();
        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'status_message' => self::SERVER_KEY.' dan '.self::SIGNATURE_SECRET.' ditolak',
            ], 401),
        ]);

        $this->actingAs($user)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
            ->assertSessionHasErrors('billing');

        $payment = Payment::firstOrFail();

        $this->assertSame('failed', $payment->status);
        $this->assertSame(0, Subscription::count());
        $this->assertStringNotContainsString(self::SERVER_KEY, (string) $payment->payload['message']);
        $this->assertStringNotContainsString(self::SIGNATURE_SECRET, (string) $payment->payload['message']);
    }

    public function test_one_pending_transaction_per_user_and_plan_is_reused(): void
    {
        $user = User::factory()->create();
        $this->fakeSnap();

        $this->actingAs($user)->post(route('billing.subscribe'));
        $this->actingAs($user)->post(route('billing.subscribe'));

        $this->assertSame(1, Payment::count());
        Http::assertSentCount(1);
    }

    public function test_correct_signature_is_accepted_and_wrong_or_empty_signature_is_rejected(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($payment, ['signature_key' => 'salah'])->assertForbidden();
        $this->webhook($payment, ['signature_key' => ''])->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, PaymentWebhookEvent::count());

        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_server_key_signature_is_rejected_when_signature_secret_differs(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        // Pada setUp, Signature Secret Key berbeda dari Server Key. Signature
        // yang dihitung dengan Server Key karena itu harus ditolak.
        $payload = $this->notificationPayload($payment);

        $wrong = $payload;
        $wrong['signature_key'] = hash('sha512', $payload['order_id'].$payload['status_code'].$payload['gross_amount'].self::SERVER_KEY);

        $this->postJson(route('webhooks.midtrans.notification'), $wrong)->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_webhook_accepts_signature_when_signature_secret_equals_server_key(): void
    {
        // Akun lama dapat memakai Signature Secret Key yang sama dengan
        // Server Key; nilai itu sah dan tetap diverifikasi dengan hash_equals.
        config()->set('subscription.midtrans.signature_secret_key', self::SERVER_KEY);

        $payment = $this->createPendingPayment(User::factory()->create());

        // notificationPayload() menandatangani dengan signature secret yang
        // sekarang bernilai sama dengan Server Key.
        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_webhook_fails_closed_when_signature_secret_is_missing(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        config()->set('subscription.midtrans.signature_secret_key', '');

        $this->webhook($payment)->assertStatus(500);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_settlement_activates_premium_once_and_duplicate_is_idempotent(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment)->assertOk();
        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame('Subscription', $user->fresh()->status_subscription);
        $this->assertSame(1, PaymentWebhookEvent::count());
        $this->assertSame(1, $user->notifications()->where('type', PaymentSuccessNotification::class)->count());
        $this->assertTrue(app(SubscriptionService::class)->isPremium($user));
    }

    public function test_capture_accept_activates_but_capture_challenge_does_not(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($payment, [
            'transaction_status' => 'capture',
            'fraud_status' => 'challenge',
        ])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $this->webhook($payment, [
            'transaction_status' => 'capture',
            'fraud_status' => 'accept',
        ])->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(2, PaymentWebhookEvent::count());
    }

    public function test_pending_deny_cancel_expire_and_failure_do_not_activate(): void
    {
        foreach ([
            'pending' => 'pending',
            'deny' => 'failed',
            'cancel' => 'failed',
            'expire' => 'expired',
            'failure' => 'failed',
        ] as $transactionStatus => $expected) {
            $payment = $this->createPendingPayment(User::factory()->create());

            $this->webhook($payment, ['transaction_status' => $transactionStatus])->assertOk();

            $this->assertSame($expected, $payment->fresh()->status, $transactionStatus);
            $this->assertSame(0, Subscription::count(), $transactionStatus);
        }
    }

    public function test_settlement_with_non_200_status_code_does_not_activate(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($payment, ['status_code' => '201'])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_reversed_notification_after_settlement_is_ignored(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($payment)->assertOk();

        $this->webhook($payment, ['transaction_status' => 'pending'])->assertOk();
        $this->webhook($payment, ['transaction_status' => 'expire'])->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, $payment->fresh()->subscription_id ? 1 : 0);
    }

    public function test_amount_or_currency_mismatch_marks_payment_failed(): void
    {
        $amountPayment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($amountPayment, ['gross_amount' => '1.00'])->assertOk();

        $this->assertSame('failed', $amountPayment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $notification = User::query()->findOrFail($amountPayment->user_id)->notifications()->firstOrFail();
        $this->assertSame(PaymentProblemNotification::class, $notification->type);
        $this->assertSame('payment_failed', $notification->data['kind']);

        $currencyPayment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($currencyPayment, ['currency' => 'USD'])->assertOk();

        $this->assertSame('failed', $currencyPayment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_unknown_order_id_is_acknowledged_without_effect(): void
    {
        $response = $this->webhookPayload([
            'order_id' => 'SM-tidak-dikenal',
            'transaction_status' => 'settlement',
            'status_code' => '200',
            'gross_amount' => '49000.00',
            'currency' => 'IDR',
        ]);

        $response->assertOk();

        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_status_api_confirms_but_can_also_reject_a_notification(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        // Webhook mengaku settlement, Status API masih pending → jangan aktifkan.
        $this->webhook($payment, [], [
            'status_code' => '201',
            'transaction_status' => 'pending',
            'gross_amount' => $this->grossAmount($payment),
            'currency' => 'IDR',
        ])->assertOk();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, PaymentWebhookEvent::count());

        // Status API mengonfirmasi settlement → aktifkan.
        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
    }

    public function test_status_api_temporary_failure_returns_503_for_retry(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $this->webhook($payment, [], ['status_message' => 'gangguan'], 500)->assertStatus(503);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_verify_with_status_api_can_be_disabled(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        config()->set('subscription.midtrans.verify_with_status_api', false);

        $this->resetHttp();
        $this->webhookWithoutStatusFake($payment)->assertOk();

        Http::assertNothingSent();
        $this->assertSame('paid', $payment->fresh()->status);
    }

    public function test_redirect_finish_does_not_activate_but_manual_check_does(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->actingAs($user)
            ->get(route('billing.payment.callback'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $this->fakeStatus($this->successfulStatus($payment));

        $this->actingAs($user)
            ->post(route('billing.payments.check', $payment))
            ->assertRedirect();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, PaymentWebhookEvent::count());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api.sandbox.midtrans.com/v2/'.$payment->external_id.'/status');
    }

    public function test_renewal_stacks_from_the_last_active_ends_at(): void
    {
        $user = User::factory()->create();

        $firstPayment = $this->createPendingPayment($user);
        $this->webhook($firstPayment)->assertOk();
        $first = Subscription::firstOrFail();
        $firstEnd = $first->ends_at->copy();

        $secondPayment = $this->createPendingPayment($user);
        $this->webhook($secondPayment)->assertOk();

        $second = Subscription::query()->whereKeyNot($first->id)->firstOrFail();

        $this->assertTrue($second->starts_at->equalTo($firstEnd));
        $this->assertTrue($second->ends_at->equalTo($firstEnd->copy()->addDays(30)));
        $this->assertSame(2, Subscription::count());
        $this->assertSame(2, Payment::where('status', 'paid')->count());
    }

    public function test_account_is_checked_when_buying_but_not_when_webhook_arrives(): void
    {
        $unverified = User::factory()->unsubmitted()->create();
        $this->fakeSnap();

        $this->actingAs($unverified)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($unverified)])
            ->assertSessionHasErrors('billing');

        $this->assertSame(0, Payment::count());

        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $user->forceFill([
            'account_status' => AccountStatus::Suspended->value,
            'verification_status' => VerificationStatus::Unsubmitted->value,
            'isActive' => false,
        ])->save();

        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
    }

    public function test_suspended_banned_and_admin_cannot_start_checkout(): void
    {
        $this->fakeSnap();

        foreach (['suspended', 'banned'] as $state) {
            $user = User::factory()->{$state}()->create();

            $this->actingAs($user)
                ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
                ->assertRedirect(route('account.status'));
        }

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('billing.subscribe'))
            ->assertRedirect(route('admin.dashboard'));

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_user_cannot_check_someone_elses_payment(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $payment = $this->createPendingPayment($owner);

        $this->fakeStatus($this->successfulStatus($payment));

        $this->actingAs($stranger)
            ->post(route('billing.payments.check', $payment))
            ->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_legacy_xendit_row_stays_readable_but_check_is_disabled(): void
    {
        $user = User::factory()->create();
        $payment = Payment::create([
            'user_id' => $user->id,
            'provider' => 'xendit',
            'external_id' => 'xendit-legacy-order',
            'plan_key' => 'premium',
            'role' => 'eo',
            'amount' => 49_000,
            'currency' => 'IDR',
            'status' => 'pending',
            'xendit_invoice_id' => 'inv_legacy',
            'invoice_url' => 'https://checkout.xendit.test/legacy',
        ]);

        $this->actingAs($user)
            ->post(route('billing.payments.check', $payment))
            ->assertStatus(422);

        $this->assertSame('pending', $payment->fresh()->status);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('billing/Index')
                ->where('invoices.0.provider', 'xendit')
                ->where('invoices.0.can_check', false)
                ->where('invoices.0.check_unavailable_message', 'Pengecekan status otomatis hanya tersedia untuk pembayaran Midtrans.')
            );
    }

    public function test_locally_expired_payment_is_reactivated_by_confirmed_settlement(): void
    {
        $payment = $this->createPendingPayment(User::factory()->create());

        $payment->update(['status' => 'expired']);

        $this->webhook($payment)->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
    }

    /**
     * Laravel menggabungkan stub, bukan menggantinya. Untuk setiap skenario
     * HTTP yang berbeda, facade di-reset supaya stub lama tidak menang.
     */
    private function resetHttp(): void
    {
        Http::swap(new Factory);
    }

    private function fakeSnap(): void
    {
        $this->resetHttp();

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-token-test',
                'redirect_url' => $this->redirectUrl(),
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function fakeStatus(array $status, int $httpStatus = 200): void
    {
        $this->resetHttp();

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/*/status' => Http::response($status, $httpStatus),
        ]);
    }

    private function createPendingPayment(User $user): Payment
    {
        $this->fakeSnap();

        $this->actingAs($user)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
            ->assertRedirect($this->redirectUrl());

        return Payment::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>|null  $statusOverrides
     */
    private function webhook(
        Payment $payment,
        array $overrides = [],
        ?array $statusOverrides = null,
        int $statusHttp = 200,
    ): TestResponse {
        $payload = $this->notificationPayload($payment, $overrides);

        $this->fakeStatus($statusOverrides ?? [
            'status_code' => $payload['status_code'],
            'transaction_status' => $payload['transaction_status'],
            'fraud_status' => $payload['fraud_status'],
            'gross_amount' => $payload['gross_amount'],
            'currency' => $payload['currency'],
        ], $statusHttp);

        return $this->postJson(route('webhooks.midtrans.notification'), $payload);
    }

    private function webhookWithoutStatusFake(Payment $payment, array $overrides = []): TestResponse
    {
        return $this->postJson(
            route('webhooks.midtrans.notification'),
            $this->notificationPayload($payment, $overrides),
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function notificationPayload(Payment $payment, array $overrides = []): array
    {
        $orderId = (string) ($overrides['order_id'] ?? $payment->external_id);
        $statusCode = (string) ($overrides['status_code'] ?? '200');
        $grossAmount = (string) ($overrides['gross_amount'] ?? $this->grossAmount($payment));
        $transactionStatus = (string) ($overrides['transaction_status'] ?? 'settlement');
        $fraudStatus = (string) ($overrides['fraud_status'] ?? ($transactionStatus === 'capture' ? 'accept' : ''));
        $currency = (string) ($overrides['currency'] ?? 'IDR');

        $payload = [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => $transactionStatus,
            'fraud_status' => $fraudStatus,
            'currency' => $currency,
            'transaction_id' => 'midtrans-transaction-1',
        ];

        $payload['signature_key'] = $overrides['signature_key']
            ?? $this->signature($orderId, $statusCode, $grossAmount);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function webhookPayload(array $payload): TestResponse
    {
        $payload['signature_key'] = $payload['signature_key']
            ?? $this->signature(
                (string) $payload['order_id'],
                (string) $payload['status_code'],
                (string) $payload['gross_amount'],
            );

        return $this->postJson(route('webhooks.midtrans.notification'), $payload);
    }

    private function signature(string $orderId, string $statusCode, string $grossAmount, ?string $secret = null): string
    {
        $secret ??= (string) config('subscription.midtrans.signature_secret_key');

        return hash('sha512', $orderId.$statusCode.$grossAmount.$secret);
    }

    private function grossAmount(Payment $payment): string
    {
        return number_format((int) $payment->amount, 2, '.', '');
    }

    /**
     * @return array<string, mixed>
     */
    private function successfulStatus(Payment $payment): array
    {
        return [
            'status_code' => '200',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'gross_amount' => $this->grossAmount($payment),
            'currency' => 'IDR',
            'transaction_id' => 'midtrans-transaction-1',
        ];
    }

    private function redirectUrl(): string
    {
        return 'https://app.sandbox.midtrans.com/snap/v4/redirection/snap-token-test';
    }

    private function planKey(User $user): string
    {
        return $user->isCompany() ? 'premium_company' : 'premium_eo';
    }
}
