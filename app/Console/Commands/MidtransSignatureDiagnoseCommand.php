<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Diagnosis signature notifikasi Midtrans Sandbox dari file JSON.
 *
 * Perintah ini READ-ONLY: tidak mengirim request, tidak menulis database,
 * dan tidak pernah mencetak Server Key, Signature Secret Key, atau nilai
 * signature yang dihitung. Keluarannya hanya "cocok/tidak" agar aman
 * ditempel ke tiket bantuan.
 */
class MidtransSignatureDiagnoseCommand extends Command
{
    protected $signature = 'midtrans:diagnose-signature
        {--file= : Path file JSON payload notifikasi Midtrans sandbox}';

    protected $description = 'Periksa apakah signature_key payload Midtrans cocok (tanpa mencetak kunci)';

    private const FIELDS = ['order_id', 'status_code', 'gross_amount', 'signature_key'];

    public function handle(): int
    {
        $path = $this->option('file');

        if (! is_string($path) || trim($path) === '') {
            $this->error('Opsi --file=<path-json> wajib diisi.');

            return self::FAILURE;
        }

        if (! is_file($path) || ! is_readable($path)) {
            $this->error('File payload tidak ditemukan atau tidak bisa dibaca.');

            return self::FAILURE;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            $this->error('File payload gagal dibaca.');

            return self::FAILURE;
        }

        $payload = json_decode($contents, true);

        if (! is_array($payload)) {
            $this->error('File bukan JSON objek yang valid.');

            return self::FAILURE;
        }

        $missing = array_values(array_filter(
            self::FIELDS,
            fn (string $field): bool => ! array_key_exists($field, $payload)
                || ! is_scalar($payload[$field]),
        ));

        if ($missing !== []) {
            $this->error('Payload tidak lengkap. Field wajib yang hilang/tidak valid: '.implode(', ', $missing).'.');

            return self::FAILURE;
        }

        $orderId = (string) $payload['order_id'];
        $statusCode = (string) $payload['status_code'];
        $grossAmount = (string) $payload['gross_amount'];
        // Bandingkan apa adanya seperti webhook; jangan memangkas spasi agar
        // diagnosis tidak menyatakan cocok untuk payload yang akan ditolak.
        $signature = (string) $payload['signature_key'];

        $secret = (string) config('subscription.midtrans.signature_secret_key', '');
        $serverKey = (string) config('subscription.midtrans.server_key', '');
        $mode = (string) config('subscription.midtrans.mode', '');

        $this->table(['Item', 'Nilai'], [
            ['File', $path],
            ['Mode konfigurasi', $mode === '' ? 'kosong' : $mode],
            ['order_id', $orderId === '' ? 'kosong' : $orderId],
            ['status_code', $statusCode === '' ? 'kosong' : $statusCode],
            ['gross_amount', $grossAmount === '' ? 'kosong' : $grossAmount],
            ['signature_key', $signature === '' ? 'kosong' : 'terisi'],
            ['Signature Secret Key', $secret === '' ? 'kosong' : 'terisi'],
            ['Server Key', $serverKey === '' ? 'kosong' : 'terisi'],
            ['Cocok dengan Signature Secret Key', $this->matchLabel($signature, $secret, $orderId, $statusCode, $grossAmount)],
            ['Cocok dengan Server Key', $this->matchLabel($signature, $serverKey, $orderId, $statusCode, $grossAmount)],
        ]);

        $matchesSecret = $this->matches($signature, $secret, $orderId, $statusCode, $grossAmount);
        $matchesServerKey = $this->matches($signature, $serverKey, $orderId, $statusCode, $grossAmount);

        if ($secret !== '' && $serverKey !== '' && $secret === $serverKey) {
            $this->line('Catatan: Signature Secret Key dan Server Key bernilai sama; keduanya menghasilkan signature yang sama.');
        }

        if ($matchesSecret) {
            $this->info('Signature cocok dengan Signature Secret Key.');

            return self::SUCCESS;
        }

        if ($matchesServerKey) {
            $this->warn('Signature cocok dengan Server Key, tetapi TIDAK cocok dengan Signature Secret Key.');

            return self::SUCCESS;
        }

        $this->warn(
            'Signature tidak cocok dengan kandidat mana pun. Pastikan nilai kunci disalin dari '
            .'dashboard Midtrans, order_id/status_code/gross_amount sama persis dengan payload, '
            .'dan payload berasal dari mode sandbox yang sama.'
        );

        return self::SUCCESS;
    }

    private function matchLabel(
        string $signature,
        string $candidate,
        string $orderId,
        string $statusCode,
        string $grossAmount,
    ): string {
        if ($candidate === '') {
            return 'tidak dapat dihitung (kunci kosong)';
        }

        if ($signature === '') {
            return 'tidak (signature_key kosong)';
        }

        return $this->matches($signature, $candidate, $orderId, $statusCode, $grossAmount)
            ? 'cocok'
            : 'tidak';
    }

    private function matches(
        string $signature,
        string $candidate,
        string $orderId,
        string $statusCode,
        string $grossAmount,
    ): bool {
        if ($signature === '' || $candidate === '') {
            return false;
        }

        $expected = hash('sha512', $orderId.$statusCode.$grossAmount.$candidate);

        return hash_equals($expected, $signature);
    }
}
