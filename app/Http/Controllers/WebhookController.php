<?php

namespace App\Http\Controllers;

use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook invoice Xendit — satu-satunya sumber kebenaran pembayaran.
 *
 * Route ini sengaja DI LUAR grup auth/status akun dan dikecualikan CSRF
 * hanya untuk path webhook (lihat bootstrap/app.php).
 */
class WebhookController extends Controller
{
    public function invoice(Request $request, PaymentService $payments): JsonResponse
    {
        $configuredToken = (string) config('subscription.xendit.callback_token', '');

        // Gagal tertutup: token belum diisi → jangan pernah menerima webhook.
        if ($configuredToken === '') {
            Log::warning('Xendit webhook ditolak: callback token belum dikonfigurasi.');

            return response()->json(['message' => 'Webhook belum dikonfigurasi.'], 500);
        }

        $providedToken = (string) $request->header('x-callback-token', '');

        if ($providedToken === '' || ! hash_equals($configuredToken, $providedToken)) {
            Log::warning('Xendit webhook ditolak: token tidak valid.');

            return response()->json(['message' => 'Token tidak valid.'], 401);
        }

        $payload = $request->all();
        $externalId = (string) ($payload['external_id'] ?? '');
        $status = strtoupper((string) ($payload['status'] ?? ''));

        // Payload tanpa external_id/status diterima dengan 200 tanpa efek.
        if ($externalId !== '' && $status !== '') {
            $payments->handleWebhook(
                $externalId,
                $status,
                isset($payload['paid_amount']) ? (int) $payload['paid_amount'] : null,
                strtoupper((string) ($payload['currency'] ?? 'IDR')),
                $payload,
            );
        }

        // Balas cepat; aktivasi sudah selesai di dalam transaksi.
        return response()->json(['message' => 'ok']);
    }
}
