<?php

namespace App\Http\Controllers;

use App\Exceptions\MidtransRequestException;
use App\Services\MidtransClient;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook notifikasi Midtrans — satu-satunya sumber kebenaran pembayaran.
 *
 * Route ini sengaja DI LUAR grup auth/status akun dan dikecualikan CSRF
 * hanya untuk path webhook (lihat bootstrap/app.php). Signature diverifikasi
 * dengan `hash_equals` memakai SIGNATURE SECRET KEY, bukan Server Key.
 */
class MidtransWebhookController extends Controller
{
    public function notification(
        Request $request,
        MidtransClient $client,
        PaymentService $payments,
    ): JsonResponse {
        $secret = $client->signatureSecret();

        // Gagal tertutup: signature secret belum diisi → jangan pernah
        // menerima webhook. Pesan tidak memuat nilai konfigurasi.
        if ($secret === '') {
            Log::warning('Midtrans webhook ditolak: signature secret belum dikonfigurasi.');

            return response()->json(['message' => 'Webhook belum dikonfigurasi.'], 500);
        }

        $payload = $request->all();
        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signature = (string) ($payload['signature_key'] ?? '');

        $expected = $client->signature($orderId, $statusCode, $grossAmount);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('Midtrans webhook ditolak: signature tidak valid.', [
                'order_id' => $orderId,
            ]);

            return response()->json(['message' => 'Signature tidak valid.'], 403);
        }

        try {
            $payments->handleNotification($payload);
        } catch (MidtransRequestException $exception) {
            // Kegagalan sementara (mis. Status API tidak dapat dihubungi)
            // dibalas 5xx agar Midtrans mencoba lagi.
            Log::warning('Midtrans webhook gagal sementara: '.$exception->getMessage(), [
                'order_id' => $orderId,
            ]);

            return response()->json(['message' => 'Coba lagi.'], 503);
        }

        // Balas cepat; aktivasi sudah selesai di dalam transaksi.
        return response()->json(['message' => 'ok']);
    }
}
