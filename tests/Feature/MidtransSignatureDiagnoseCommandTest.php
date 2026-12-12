<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Perintah diagnosis signature bersifat read-only dan tidak boleh membocorkan
 * nilai Server Key/Signature Secret Key ke output terminal.
 */
class MidtransSignatureDiagnoseCommandTest extends TestCase
{
    private const SERVER_KEY = 'SB-Mid-server-diagnose';

    private const SIGNATURE_SECRET = 'signature-secret-diagnose';

    private const ORDER_ID = 'SM-100-ABCDEFGHIJ';

    private const STATUS_CODE = '200';

    private const GROSS_AMOUNT = '49000.00';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('subscription.midtrans.mode', 'sandbox');
        config()->set('subscription.midtrans.server_key', self::SERVER_KEY);
        config()->set('subscription.midtrans.signature_secret_key', self::SIGNATURE_SECRET);
    }

    public function test_reports_a_match_with_signature_secret_without_printing_keys(): void
    {
        [$exitCode, $output] = $this->diagnose([
            'order_id' => self::ORDER_ID,
            'status_code' => self::STATUS_CODE,
            'gross_amount' => self::GROSS_AMOUNT,
            'signature_key' => $this->signature(self::SIGNATURE_SECRET),
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('cocok', $output);
        $this->assertStringContainsString('Cocok dengan Signature Secret Key', $output);
        $this->assertStringNotContainsString(self::SIGNATURE_SECRET, $output);
        $this->assertStringNotContainsString(self::SERVER_KEY, $output);
    }

    public function test_reports_a_match_with_server_key_when_payload_uses_it(): void
    {
        [$exitCode, $output] = $this->diagnose([
            'order_id' => self::ORDER_ID,
            'status_code' => self::STATUS_CODE,
            'gross_amount' => self::GROSS_AMOUNT,
            'signature_key' => $this->signature(self::SERVER_KEY),
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Signature cocok dengan Server Key', $output);
        $this->assertStringNotContainsString(self::SERVER_KEY, $output);
        $this->assertStringNotContainsString(self::SIGNATURE_SECRET, $output);
    }

    public function test_accepts_equal_signature_secret_and_server_key(): void
    {
        config()->set('subscription.midtrans.signature_secret_key', self::SERVER_KEY);

        [$exitCode, $output] = $this->diagnose([
            'order_id' => self::ORDER_ID,
            'status_code' => self::STATUS_CODE,
            'gross_amount' => self::GROSS_AMOUNT,
            'signature_key' => $this->signature(self::SERVER_KEY),
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('bernilai sama', $output);
        $this->assertStringContainsString('Signature cocok dengan Signature Secret Key', $output);
        $this->assertStringNotContainsString(self::SERVER_KEY, $output);
    }

    public function test_reports_no_match_for_wrong_or_empty_signature(): void
    {
        foreach (['salah', ''] as $signature) {
            [$exitCode, $output] = $this->diagnose([
                'order_id' => self::ORDER_ID,
                'status_code' => self::STATUS_CODE,
                'gross_amount' => self::GROSS_AMOUNT,
                'signature_key' => $signature,
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('tidak', $output);
            $this->assertStringNotContainsString(self::SERVER_KEY, $output);
            $this->assertStringNotContainsString(self::SIGNATURE_SECRET, $output);
        }
    }

    public function test_rejects_invalid_json_without_printing_contents(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'midtrans-json-');
        $this->assertNotFalse($path);
        file_put_contents($path, '{"order_id": "rahasia-yang-tidak-boleh-dicetak"');

        try {
            $exitCode = Artisan::call('midtrans:diagnose-signature', ['--file' => $path]);
            $output = Artisan::output();
        } finally {
            @unlink($path);
        }

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('bukan JSON objek yang valid', $output);
        $this->assertStringNotContainsString('rahasia-yang-tidak-boleh-dicetak', $output);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: int, 1: string}
     */
    private function diagnose(array $payload): array
    {
        $path = tempnam(sys_get_temp_dir(), 'midtrans-json-');
        $this->assertNotFalse($path);
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));

        try {
            $exitCode = Artisan::call('midtrans:diagnose-signature', ['--file' => $path]);
            $output = Artisan::output();
        } finally {
            @unlink($path);
        }

        return [$exitCode, $output];
    }

    private function signature(string $secret): string
    {
        return hash('sha512', self::ORDER_ID.self::STATUS_CODE.self::GROSS_AMOUNT.$secret);
    }
}
