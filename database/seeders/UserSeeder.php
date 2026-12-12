<?php

namespace Database\Seeders;

use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\Payment;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Data contoh akun: beberapa Event Organizer dan beberapa Perusahaan.
 *
 * PENTING: password di-hash lewat Hash::make (bcrypt), sehingga akun
 * contoh TIDAK menyimpan password dalam bentuk terbaca. Password semua
 * akun demo di bawah adalah "password".
 *
 * NPWP/NIB perusahaan contoh dienkripsi otomatis oleh model
 * CompanyProfile (cast `encrypted`) + hash HMAC-nya dihitung di event
 * `saving`. Jadi seeder ini tetap aman meski nilainya ditulis apa adanya
 * di kode — yang tersimpan di database adalah ciphertext.
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        // Seeder ini membuat akun dengan password demo yang sama untuk semua
        // akun. Tolak dengan keras bila dijalankan di production, termasuk
        // lewat `db:seed --class=UserSeeder` yang melewati guard DatabaseSeeder.
        if ((string) config('app.env') === 'production') {
            throw new RuntimeException(
                'UserSeeder menolak dijalankan di production: akun demo memakai '
                .'password yang sama dan tidak boleh masuk ke database nyata.'
            );
        }

        // ---------------- Event Organizer ----------------
        $eos = [
            [
                'name' => 'Budi Santoso',
                'email' => 'budi@eosnusantara.id',
                'nomor_telepon' => '081234500001',
                'jabatan' => 'Ketua Umum',
                'eo_name' => 'EO Seni Nusantara',
                'eo_field' => 'Seni & Budaya',
            ],
            [
                'name' => 'Rina Wijaya',
                'email' => 'rina@techmeet.id',
                'nomor_telepon' => '081234500002',
                'jabatan' => 'Event Director',
                'eo_name' => 'TechMeet Indonesia',
                'eo_field' => 'Teknologi',
                'premium' => true,
            ],
            [
                'name' => 'Agus Pratama',
                'email' => 'agus@sportfest.id',
                'nomor_telepon' => '081234500003',
                'jabatan' => 'Koordinator Acara',
                'eo_name' => 'SportFest Community',
                'eo_field' => 'Olahraga',
            ],
        ];

        foreach ($eos as $e) {
            // forceCreate dipakai karena `role`/`verification_status`/
            // `account_status` sengaja tidak fillable (anti mass assignment).
            $user = User::forceCreate([
                'name' => $e['name'],
                'email' => $e['email'],
                'role' => 'eo',
                'verification_status' => 'verified',
                'account_status' => 'active',
                'nomor_telepon' => $e['nomor_telepon'],
                'jabatan' => $e['jabatan'],
                'status_subscription' => 'Reguler',
                'isActive' => true,
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]);

            EoProfile::create([
                'idUser' => $user->id,
                'eo_name' => $e['eo_name'],
                'eo_field' => $e['eo_field'],
                'eo_email' => $e['email'],
            ]);

            // Satu EO demo diberi Premium aktif (selain company demo).
            if (! empty($e['premium'])) {
                $this->grantDemoPremium($user, 'eo');
            }
        }

        // ---------------- Perusahaan ----------------
        $companies = [
            [
                'name' => 'Siti Aminah',
                'email' => 'siti@majujaya.co.id',
                'nomor_telepon' => '082134500001',
                'jabatan' => 'Marketing Manager',
                'companyName' => 'PT Maju Jaya',
                'npwp' => '01.234.567.8-901.000',
                'nib' => '1234567890123',
                'industry' => 'Consumer Goods',
                'campaign_Target' => 'Gen Z, Milenial muda',
                'rating' => 4.5,
                'premium' => true,
            ],
            [
                'name' => 'Dewi Lestari',
                'email' => 'dewi@nusantarabank.co.id',
                'nomor_telepon' => '082134500002',
                'jabatan' => 'CSR Lead',
                'companyName' => 'Bank Nusantara',
                'npwp' => '02.345.678.9-012.000',
                'nib' => '2234567890123',
                'industry' => 'Perbankan',
                'campaign_Target' => 'UMKM, Komunitas lokal',
                'rating' => 4.8,
            ],
            [
                'name' => 'Hendra Gunawan',
                'email' => 'hendra@teknoelektrik.co.id',
                'nomor_telepon' => '082134500003',
                'jabatan' => 'Brand Partnership',
                'companyName' => 'PT Tekno Elektrik',
                'npwp' => '03.456.789.0-123.000',
                'nib' => '3234567890123',
                'industry' => 'Elektronik',
                'campaign_Target' => 'Mahasiswa, Startup',
                'rating' => 4.2,
            ],
        ];

        foreach ($companies as $c) {
            $user = User::forceCreate([
                'name' => $c['name'],
                'email' => $c['email'],
                'role' => 'sponsor',
                'verification_status' => 'verified',
                'account_status' => 'active',
                'nomor_telepon' => $c['nomor_telepon'],
                'jabatan' => $c['jabatan'],
                'status_subscription' => 'Subscription',
                'rating' => $c['rating'],
                'isActive' => true,
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]);

            CompanyProfile::create([
                'idUser' => $user->id,
                'companyName' => $c['companyName'],
                'npwp' => $c['npwp'],
                'nib' => $c['nib'],
                'industry' => $c['industry'],
                'campaign_Target' => $c['campaign_Target'],
            ]);

            // Satu company demo diberi Premium aktif. Sumber kebenaran ada
            // di tabel `subscriptions` + `payments`, bukan kolom legacy.
            if (! empty($c['premium'])) {
                $this->grantDemoPremium($user, 'sponsor');
            }
        }
    }

    /**
     * Buat pasangan subscription + payment aktif untuk akun demo.
     * external_id berawalan SEED- supaya mudah dibedakan dari transaksi
     * gateway asli dan tidak tertukar saat peninjauan.
     */
    private function grantDemoPremium(User $user, string $role): void
    {
        $subscription = app(SubscriptionService::class)->grant($user);

        $payment = Payment::create([
            'user_id' => $user->id,
            'provider' => 'xendit',
            'external_id' => 'SEED-'.strtoupper($role).'-'.$user->id,
            'plan_key' => $subscription->plan_key,
            'role' => $role,
            'amount' => (int) config("subscription.plans.{$role}.price", 0),
            'currency' => 'IDR',
            'status' => 'paid',
            'payment_method' => 'demo',
            'payment_channel' => 'seed',
            'paid_at' => now(),
        ]);

        // Satu pembayaran = satu langganan (lihat unique payment_id).
        $subscription->update(['payment_id' => $payment->id]);
    }
}
