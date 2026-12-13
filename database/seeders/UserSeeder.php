<?php

namespace Database\Seeders;

use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\Kategori;
use App\Models\Payment;
use App\Models\User;
use App\Services\SubscriptionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Data contoh akun: beberapa Event Organizer dan beberapa Perusahaan.
 *
 * PENTING: password TIDAK ditulis di kode. Nilainya dibaca dari
 * `config('demo.user_password')` (berasal dari `DEMO_USER_PASSWORD`) dan
 * di-hash lewat Hash::make (bcrypt), sehingga akun contoh tidak menyimpan
 * password dalam bentuk terbaca.
 *
 * Semua akun yang dibuat seeder ini diberi `data_origin=dummy`. Penanda ini
 * hanya kolom internal dan tidak pernah dikirim ke UI.
 *
 * NPWP/NIB perusahaan contoh dienkripsi otomatis oleh model
 * CompanyProfile (cast `encrypted`) + hash HMAC-nya dihitung di event
 * `saving`. Jadi seeder ini tetap aman meski nilainya ditulis apa adanya
 * di kode — yang tersimpan di database adalah ciphertext.
 */
class UserSeeder extends Seeder
{
    /**
     * @var array<int, string>
     */
    public const EO_EMAILS = [
        'budi@eosnusantara.id',
        'rina@techmeet.id',
        'agus@sportfest.id',
    ];

    /**
     * @var array<int, string>
     */
    public const COMPANY_EMAILS = [
        'siti@majujaya.co.id',
        'dewi@nusantarabank.co.id',
        'hendra@teknoelektrik.co.id',
        'nadia@awandata.co.id',
        'rudi@karyabeton.co.id',
        'maya@sehatalami.co.id',
    ];

    public function run(): void
    {
        // Seeder ini membuat akun dengan password yang sama untuk semua akun
        // contoh. Tolak dengan keras bila dijalankan di production, termasuk
        // lewat `db:seed --class=UserSeeder` yang melewati DatabaseSeeder.
        $guard = new DemoSeedGuard;
        $guard->assertEnvironment();

        $password = $this->demoPassword();

        // ---------------- Event Organizer ----------------
        $eos = [
            [
                'name' => 'Budi Santoso',
                'email' => self::EO_EMAILS[0],
                'nomor_telepon' => '081234500001',
                'jabatan' => 'Ketua Umum',
                'eo_name' => 'EO Seni Nusantara',
                'eo_field' => 'Seni & Budaya',
            ],
            [
                'name' => 'Rina Wijaya',
                'email' => self::EO_EMAILS[1],
                'nomor_telepon' => '081234500002',
                'jabatan' => 'Event Director',
                'eo_name' => 'TechMeet Indonesia',
                'eo_field' => 'Teknologi',
                'premium' => true,
            ],
            [
                'name' => 'Agus Pratama',
                'email' => self::EO_EMAILS[2],
                'nomor_telepon' => '081234500003',
                'jabatan' => 'Koordinator Acara',
                'eo_name' => 'SportFest Community',
                'eo_field' => 'Olahraga',
            ],
        ];

        foreach ($eos as $eo) {
            $user = $this->demoUser($eo['email'], [
                'name' => $eo['name'],
                'role' => 'eo',
                'verification_status' => 'verified',
                'account_status' => 'active',
                'nomor_telepon' => $eo['nomor_telepon'],
                'jabatan' => $eo['jabatan'],
                'status_subscription' => 'Reguler',
                'isActive' => true,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            EoProfile::query()->updateOrCreate(
                ['idUser' => $user->id],
                [
                    'eo_name' => $eo['eo_name'],
                    'eo_field' => $eo['eo_field'],
                    'eo_email' => $eo['email'],
                ],
            );

            // Satu EO demo diberi Premium aktif (selain company demo).
            if (! empty($eo['premium'])) {
                $this->grantDemoPremium($user, 'eo');
            }
        }

        // ---------------- Perusahaan ----------------
        $companies = [
            [
                'name' => 'Siti Aminah',
                'email' => self::COMPANY_EMAILS[0],
                'nomor_telepon' => '082134500001',
                'jabatan' => 'Marketing Manager',
                'companyName' => 'PT Maju Jaya',
                'npwp' => '01.234.567.8-901.000',
                'nib' => '1234567890123',
                'industry' => 'Consumer Goods',
                'description' => 'Perusahaan barang konsumsi dan minuman siap saji yang menyasar konsumen muda serta komunitas gaya hidup aktif di Indonesia.',
                'campaign_Target' => 'Gen Z, Milenial muda',
                'rating' => 4.5,
                'premium' => true,
                'categories' => ['Musik & Konser', 'Seni & Budaya', 'Olahraga'],
                'sponsorship_min' => 40_000_000,
                'sponsorship_max' => 150_000_000,
            ],
            [
                'name' => 'Dewi Lestari',
                'email' => self::COMPANY_EMAILS[1],
                'nomor_telepon' => '082134500002',
                'jabatan' => 'CSR Lead',
                'companyName' => 'Bank Nusantara',
                'npwp' => '02.345.678.9-012.000',
                'nib' => '2234567890123',
                'industry' => 'Perbankan',
                'description' => 'Bank nasional dengan program tanggung jawab sosial di bidang pendidikan, kesehatan keluarga, pelestarian lingkungan, dan literasi keuangan digital.',
                'campaign_Target' => 'UMKM, Komunitas lokal, Keluarga',
                'rating' => 4.8,
                'categories' => ['Pendidikan', 'Kesehatan', 'Olahraga', 'Teknologi'],
                'sponsorship_min' => 20_000_000,
                'sponsorship_max' => 100_000_000,
            ],
            [
                'name' => 'Hendra Gunawan',
                'email' => self::COMPANY_EMAILS[2],
                'nomor_telepon' => '082134500003',
                'jabatan' => 'Brand Partnership',
                'companyName' => 'PT Tekno Elektrik',
                'npwp' => '03.456.789.0-123.000',
                'nib' => '3234567890123',
                'industry' => 'Elektronik',
                'description' => 'Produsen perangkat elektronik konsumen, audio panggung, dan gawai kebugaran untuk mahasiswa, pengembang, serta komunitas olahraga.',
                'campaign_Target' => 'Mahasiswa, Startup, Penggemar gadget',
                'rating' => 4.2,
                'categories' => ['Teknologi', 'Olahraga', 'Musik & Konser'],
                'sponsorship_min' => 30_000_000,
                'sponsorship_max' => 120_000_000,
            ],
            [
                'name' => 'Nadia Kusuma',
                'email' => self::COMPANY_EMAILS[3],
                'nomor_telepon' => '082134500004',
                'jabatan' => 'Developer Relations',
                'companyName' => 'PT Awan Data Mandiri',
                'npwp' => '04.567.890.1-234.000',
                'nib' => '4234567890123',
                'industry' => 'Komputasi Awan & SaaS',
                'description' => 'Penyedia infrastruktur komputasi awan B2B dan platform kecerdasan buatan khusus bagi pengembang perangkat lunak, insinyur data, dan perguruan tinggi.',
                'campaign_Target' => 'Developer, Insinyur AI, Mahasiswa informatika',
                'rating' => 4.6,
                'categories' => ['Teknologi', 'Pendidikan', 'Musik & Konser'],
                'sponsorship_min' => 30_000_000,
                'sponsorship_max' => 100_000_000,
            ],
            [
                'name' => 'Rudi Hartono',
                'email' => self::COMPANY_EMAILS[4],
                'nomor_telepon' => '082134500005',
                'jabatan' => 'Corporate Affairs',
                'companyName' => 'PT Karya Beton Sejahtera',
                'npwp' => '05.678.901.2-345.000',
                'nib' => '5234567890123',
                'industry' => 'Konstruksi & Material Industri',
                'description' => 'Produsen beton pracetak dan material konstruksi berat B2B untuk kontraktor jalan tol, pelabuhan, serta pengembangan kawasan industri.',
                'campaign_Target' => 'Kontraktor B2B, Insinyur sipil, Pengembang kawasan industri',
                'rating' => 4.1,
                'categories' => ['Teknologi', 'Olahraga', 'Musik & Konser'],
                'sponsorship_min' => 25_000_000,
                'sponsorship_max' => 110_000_000,
            ],
            [
                'name' => 'Maya Puspita',
                'email' => self::COMPANY_EMAILS[5],
                'nomor_telepon' => '082134500006',
                'jabatan' => 'Community Partnership',
                'companyName' => 'PT Sehat Alami Herbal',
                'npwp' => '06.789.012.3-456.000',
                'nib' => '6234567890123',
                'industry' => 'Kesehatan & Nutrisi',
                'description' => 'Produsen minuman herbal, vitamin keluarga, dan nutrisi alami berbahan ramah lingkungan yang aktif mendukung gaya hidup bugar serta kelestarian alam.',
                'campaign_Target' => 'Keluarga, Komunitas olahraga, Pegiat hidup sehat',
                'rating' => 4.7,
                'categories' => ['Olahraga', 'Kesehatan', 'Musik & Konser', 'Teknologi'],
                'sponsorship_min' => 20_000_000,
                'sponsorship_max' => 90_000_000,
            ],
        ];

        foreach ($companies as $company) {
            $user = $this->demoUser($company['email'], [
                'name' => $company['name'],
                'role' => 'sponsor',
                'verification_status' => 'verified',
                'account_status' => 'active',
                'nomor_telepon' => $company['nomor_telepon'],
                'jabatan' => $company['jabatan'],
                'status_subscription' => 'Subscription',
                'rating' => $company['rating'],
                'isActive' => true,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);

            $profile = CompanyProfile::query()->updateOrCreate(
                ['idUser' => $user->id],
                [
                    'companyName' => $company['companyName'],
                    'npwp' => $company['npwp'],
                    'nib' => $company['nib'],
                    'industry' => $company['industry'],
                    'description' => $company['description'],
                    'campaign_Target' => $company['campaign_Target'],
                    'sponsorship_min' => $company['sponsorship_min'],
                    'sponsorship_max' => $company['sponsorship_max'],
                    'event_types' => implode(', ', $company['categories']),
                    'target_audience' => $company['campaign_Target'],
                ],
            );

            $categoryIds = Kategori::query()
                ->whereIn('name', $company['categories'])
                ->pluck('idKategori')
                ->all();

            $profile->categories()->sync($categoryIds);

            // Satu company demo diberi Premium aktif. Sumber kebenaran ada
            // di tabel `subscriptions` + `payments`, bukan kolom legacy.
            if (! empty($company['premium'])) {
                $this->grantDemoPremium($user, 'sponsor');
            }
        }
    }

    private function demoPassword(): string
    {
        // Dibaca dari config (bukan env langsung) supaya tetap tersedia
        // setelah `php artisan config:cache` di staging.
        $password = (string) config('demo.user_password', '');

        if ($password === '') {
            throw new RuntimeException(
                'DEMO_USER_PASSWORD wajib diisi (lewat config/demo.php) untuk membuat '
                .'akun contoh. Tidak ada password bawaan di kode.'
            );
        }

        return $password;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function demoUser(string $email, array $attributes): User
    {
        /** @var User|null $user */
        $user = User::query()->withTrashed()->where('email', $email)->first();

        if ($user === null) {
            $user = new User;
        } elseif ($user->trashed()) {
            $user->restore();
        }

        $user->forceFill($attributes + [
            'email' => $email,
            'data_origin' => 'dummy',
        ])->save();

        return $user;
    }

    /**
     * Buat pasangan subscription + payment aktif untuk akun demo.
     * external_id memakai awalan netral (bukan penanda demo) agar tidak
     * bocor ke UI sebagai teks "seed"/"demo".
     */
    private function grantDemoPremium(User $user, string $role): void
    {
        $subscriptions = app(SubscriptionService::class);

        // Idempoten: jangan menumpuk langganan bila seeder dijalankan ulang.
        if ($subscriptions->isPremium($user)) {
            return;
        }

        $subscription = $subscriptions->grant($user);

        $payment = Payment::create([
            'user_id' => $user->id,
            'provider' => 'xendit',
            'external_id' => 'INV-SUB-'.strtoupper($role).'-'.$user->id,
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
