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
use Tests\TestCase;

/**
 * Tahap 3 — invoice Xendit sandbox, webhook, idempotensi, dan aktivasi.
 */
class XenditPaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('subscription.xendit.mode', 'sandbox');
        config()->set('subscription.xendit.secret_key', 'xnd_development_secret');
        config()->set('subscription.xendit.callback_token', 'callback-token');
    }

    public function test_checkout_uses_server_price_even_when_client_sends_another(): void
    {
        $user = User::factory()->create();
        $this->fakeInvoice();

        $this->actingAs($user)
            ->post(route('billing.subscribe'), [
                'plan' => $this->planKey($user),
                'amount' => 1,
                'price' => 1,
            ])
            ->assertRedirect($this->invoiceUrl());

        $payment = Payment::firstOrFail();

        $this->assertSame(49_000, $payment->amount);
        $this->assertSame('IDR', $payment->currency);
        $this->assertSame('pending', $payment->status);
        $this->assertSame($this->invoiceUrl(), $payment->invoice_url);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://api.xendit.co/v2/invoices'
                && $request['amount'] === 49_000
                && $request['currency'] === 'IDR'
                && $request['external_id'] === Payment::firstOrFail()->external_id;
        });
    }

    public function test_plan_must_match_the_account_role(): void
    {
        $company = User::factory()->company()->create();
        $this->fakeInvoice();

        $this->actingAs($company)
            ->post(route('billing.subscribe'), ['plan' => 'premium_eo'])
            ->assertSessionHasErrors('plan');

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_non_sandbox_secret_key_is_rejected_before_any_http_call(): void
    {
        config()->set('subscription.xendit.secret_key', 'xnd_production_secret');

        $user = User::factory()->create();
        $this->fakeInvoice();

        $this->actingAs($user)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
            ->assertSessionHasErrors('billing');

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_one_pending_invoice_per_user_and_plan_is_reused(): void
    {
        $user = User::factory()->create();
        $this->fakeInvoice();

        $this->actingAs($user)->post(route('billing.subscribe'));
        $this->actingAs($user)->post(route('billing.subscribe'));

        $this->assertSame(1, Payment::count());
        Http::assertSentCount(1);
    }

    public function test_failed_invoice_creation_marks_payment_failed_without_subscription(): void
    {
        $user = User::factory()->create();
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'message' => 'xnd_development_secret ditolak',
            ], 400),
        ]);

        $this->actingAs($user)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
            ->assertSessionHasErrors('billing');

        $payment = Payment::firstOrFail();

        $this->assertSame('failed', $payment->status);
        $this->assertSame(0, Subscription::count());
        $this->assertStringNotContainsString(
            'xnd_development_secret',
            (string) $payment->payload['message'],
        );
    }

    public function test_paid_webhook_activates_premium_once_and_is_idempotent(): void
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

    public function test_wrong_or_empty_callback_token_is_rejected(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'PAID', null, 'IDR', 'salah-token')
            ->assertUnauthorized();
        $this->webhook($payment, 'PAID', null, 'IDR', '')
            ->assertUnauthorized();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_webhook_fails_closed_when_callback_token_is_not_configured(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        config()->set('subscription.xendit.callback_token', '');

        $this->webhook($payment)->assertStatus(500);

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_unknown_external_id_is_acknowledged_without_effect(): void
    {
        $response = $this->postJson(route('webhooks.xendit.invoice'), [
            'external_id' => 'SM-tidak-dikenal',
            'status' => 'PAID',
            'paid_amount' => 49_000,
            'currency' => 'IDR',
        ], ['x-callback-token' => 'callback-token']);

        $response->assertOk();
        $this->assertSame(0, Payment::count());
        $this->assertSame(0, PaymentWebhookEvent::count());
    }

    public function test_amount_mismatch_marks_payment_failed_without_subscription(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'PAID', 1)->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $notification = $user->notifications()->firstOrFail();
        $this->assertSame(PaymentProblemNotification::class, $notification->type);
        $this->assertSame('payment_failed', $notification->data['kind']);
        $this->assertStringNotContainsString(
            'xnd_development_secret',
            json_encode($notification->data) ?: '',
        );
    }

    public function test_currency_mismatch_does_not_activate_premium(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'SETTLED', null, 'USD')->assertOk();

        $this->assertSame('failed', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    public function test_expired_webhook_marks_payment_expired_without_subscription(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'EXPIRED')->assertOk();

        $this->assertSame('expired', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
        $this->assertSame('payment_expired', $user->notifications()->firstOrFail()->data['kind']);
    }

    public function test_expired_webhook_after_paid_is_ignored(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'PAID')->assertOk();
        $this->webhook($payment, 'EXPIRED')->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, $user->notifications()->where('type', PaymentSuccessNotification::class)->count());
    }

    public function test_paid_webhook_reactivates_a_payment_that_was_locally_expired(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user);

        $this->webhook($payment, 'EXPIRED')->assertOk();
        $this->assertSame('expired', $payment->fresh()->status);

        $this->webhook($payment, 'PAID')->assertOk();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
    }

    public function test_renewal_stacks_from_the_last_active_ends_at(): void
    {
        $user = User::factory()->create();

        $firstPayment = $this->createPendingPayment($user, ['id' => 'inv_first']);
        $this->webhook($firstPayment)->assertOk();
        $first = Subscription::firstOrFail();
        $firstEnd = $first->ends_at->copy();

        $secondPayment = $this->createPendingPayment($user, ['id' => 'inv_second']);
        $this->webhook($secondPayment)->assertOk();

        $second = Subscription::query()->whereKeyNot($first->id)->firstOrFail();

        $this->assertTrue($second->starts_at->equalTo($firstEnd));
        $this->assertTrue($second->ends_at->equalTo($firstEnd->copy()->addDays(30)));
        $this->assertSame(2, Subscription::count());
        $this->assertSame(2, Payment::where('status', 'paid')->count());
    }

    public function test_redirect_callback_does_not_activate_but_manual_check_does(): void
    {
        $user = User::factory()->create();
        $payment = $this->createPendingPayment($user, ['id' => 'inv_manual']);

        $this->actingAs($user)
            ->get(route('billing.payment.callback'))
            ->assertRedirect(route('billing.index'));

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());

        $this->resetHttp();
        Http::fake([
            'https://api.xendit.co/v2/invoices/inv_manual' => Http::response([
                'id' => 'inv_manual',
                'status' => 'PAID',
                'paid_amount' => 49_000,
                'currency' => 'IDR',
            ]),
        ]);

        $this->actingAs($user)
            ->post(route('billing.payments.check', $payment))
            ->assertRedirect();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame(1, Subscription::count());
        $this->assertSame(1, PaymentWebhookEvent::count());
    }

    public function test_account_is_checked_when_buying_but_not_when_webhook_arrives(): void
    {
        $unverified = User::factory()->unsubmitted()->create();
        $this->fakeInvoice();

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

    public function test_suspended_and_banned_accounts_cannot_start_checkout(): void
    {
        $this->fakeInvoice();

        foreach (['suspended', 'banned'] as $state) {
            $user = User::factory()->{$state}()->create();

            $this->actingAs($user)
                ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
                ->assertRedirect(route('account.status'));
        }

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_admin_cannot_start_checkout(): void
    {
        $admin = User::factory()->admin()->create();
        $this->fakeInvoice();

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

        Http::fake([
            'https://api.xendit.co/v2/invoices/*' => Http::response([
                'status' => 'PAID',
                'paid_amount' => 49_000,
                'currency' => 'IDR',
            ]),
        ]);

        $this->actingAs($stranger)
            ->post(route('billing.payments.check', $payment))
            ->assertForbidden();

        $this->assertSame('pending', $payment->fresh()->status);
        $this->assertSame(0, Subscription::count());
    }

    /**
     * Laravel menggabungkan stub, bukan menggantinya. Untuk setiap skenario
     * invoice yang berbeda, facade di-reset supaya stub lama tidak menang.
     */
    private function resetHttp(): void
    {
        Http::swap(new Factory);
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function fakeInvoice(array $invoice = []): void
    {
        $this->resetHttp();

        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response(array_merge([
                'id' => 'inv_default',
                'invoice_url' => $this->invoiceUrl(),
                'status' => 'PENDING',
            ], $invoice)),
            'https://api.xendit.co/v2/invoices/*' => Http::response(array_merge([
                'id' => 'inv_default',
                'status' => 'PENDING',
                'paid_amount' => null,
                'currency' => 'IDR',
            ], $invoice)),
        ]);
    }

    private function createPendingPayment(User $user, array $invoice = []): Payment
    {
        $this->fakeInvoice($invoice);

        $this->actingAs($user)
            ->post(route('billing.subscribe'), ['plan' => $this->planKey($user)])
            ->assertRedirect($this->invoiceUrl());

        return Payment::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $invoice
     */
    private function webhook(
        Payment $payment,
        string $status = 'PAID',
        ?int $amount = null,
        string $currency = 'IDR',
        ?string $token = 'callback-token',
    ): TestResponse {
        $headers = $token === null ? [] : ['x-callback-token' => $token];

        return $this->postJson(route('webhooks.xendit.invoice'), [
            'id' => $payment->xendit_invoice_id ?? 'inv_default',
            'external_id' => $payment->external_id,
            'status' => $status,
            'paid_amount' => $amount ?? $payment->amount,
            'currency' => $currency,
        ], $headers);
    }

    private function invoiceUrl(): string
    {
        return 'https://checkout.xendit.test/inv_default';
    }

    private function planKey(User $user): string
    {
        return $user->isCompany() ? 'premium_company' : 'premium_eo';
    }
}
