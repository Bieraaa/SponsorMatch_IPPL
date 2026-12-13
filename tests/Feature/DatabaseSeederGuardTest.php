<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $originalConfigEnv;

    /** @var array<string, mixed> */
    private array $originalDemoConfig;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();

        $this->originalConfigEnv = (string) config('app.env');
        /** @var array<string, mixed> $demo */
        $demo = (array) config('demo', []);
        $this->originalDemoConfig = $demo;

        // Semua nilai seeder contoh dibaca dari config, bukan env langsung.
        config()->set('demo.allow_seed', false);
        config()->set('demo.force_seed', false);
        config()->set('demo.user_password', 'password');
    }

    public function test_production_environment_refuses_database_seeder_without_truncating(): void
    {
        $this->setGuardEnvironment('production', 'true');
        DB::table('kategori')->insert([
            'name' => 'Baris Penjaga',
            'deskripsiKategori' => 'Baris yang tidak boleh hilang.',
        ]);

        try {
            (new DatabaseSeeder)->run();
            $this->fail('DatabaseSeeder seharusnya menolak dijalankan di environment production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('APP_ENV', $exception->getMessage());
            $this->assertStringContainsString('ALLOW_DEMO_SEED', $exception->getMessage());
            $this->assertStringContainsString('db:seed', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('kategori')->count());
        $this->assertSame('Baris Penjaga', DB::table('kategori')->value('name'));
    }

    public function test_user_seeder_refuses_production_and_preserves_existing_users(): void
    {
        $this->setGuardEnvironment('production', 'true');
        User::factory()->create(['email' => 'tetap@example.test']);
        $before = User::withTrashed()->count();

        try {
            (new UserSeeder)->run();
            $this->fail('UserSeeder seharusnya menolak dijalankan di environment production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('production', $exception->getMessage());
        }

        $this->assertSame($before, User::withTrashed()->count());
        $this->assertDatabaseHas('users', ['email' => 'tetap@example.test']);
    }

    public function test_testing_environment_with_false_opt_in_refuses_without_truncating(): void
    {
        $this->setGuardEnvironment('testing', 'false');
        DB::table('kategori')->insert([
            'name' => 'Baris Penjaga False',
            'deskripsiKategori' => 'Baris yang tidak boleh hilang.',
        ]);

        try {
            (new DatabaseSeeder)->run();
            $this->fail('DatabaseSeeder seharusnya menolak bila ALLOW_DEMO_SEED=false.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ALLOW_DEMO_SEED=true', $exception->getMessage());
        }

        $this->assertSame('Baris Penjaga False', DB::table('kategori')->value('name'));
    }

    public function test_testing_environment_with_empty_opt_in_refuses_without_truncating(): void
    {
        $this->setGuardEnvironment('testing', '');
        DB::table('kategori')->insert([
            'name' => 'Baris Penjaga Kosong',
            'deskripsiKategori' => 'Baris yang tidak boleh hilang.',
        ]);

        try {
            (new DatabaseSeeder)->run();
            $this->fail('DatabaseSeeder seharusnya menolak bila ALLOW_DEMO_SEED kosong.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ALLOW_DEMO_SEED=true', $exception->getMessage());
        }

        $this->assertSame('Baris Penjaga Kosong', DB::table('kategori')->value('name'));
    }

    public function test_testing_environment_with_explicit_opt_in_allows_seeding(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        $this->createLegacySeedTables();
        DB::table('kategori')->insert([
            'name' => 'Baris Lama',
            'deskripsiKategori' => 'Baris contoh sebelum seeding.',
        ]);

        (new DatabaseSeeder)->run();

        $this->assertDatabaseHas('kategori', ['name' => 'Musik & Konser']);
        $this->assertDatabaseHas('users', ['email' => 'budi@eosnusantara.id']);
        $this->assertDatabaseHas('payments', ['provider' => 'xendit', 'payment_method' => 'demo']);
        $this->assertDatabaseMissing('kategori', ['name' => 'Baris Lama']);
    }

    public function test_staging_environment_with_opt_in_allows_seeding(): void
    {
        $this->setGuardEnvironment('staging', 'true');
        $this->createLegacySeedTables();

        (new DatabaseSeeder)->run();

        $this->assertDatabaseHas('users', [
            'email' => 'budi@eosnusantara.id',
            'data_origin' => 'dummy',
        ]);
        $this->assertDatabaseHas('proposal', [
            'title' => 'Festival Musik Nusantara',
            'data_origin' => 'dummy',
        ]);
    }

    public function test_production_is_refused_even_with_force(): void
    {
        $this->setGuardEnvironment('production', 'true');
        config()->set('demo.force_seed', true);
        $this->createLegacySeedTables();

        try {
            (new DatabaseSeeder)->run();
            $this->fail('DatabaseSeeder seharusnya tetap menolak production meski --force.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('production', $exception->getMessage());
        }

        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_real_data_without_force_is_rejected_and_preserved(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        $this->createLegacySeedTables();

        User::factory()->create(['email' => 'nyata@example.test']);

        try {
            (new DatabaseSeeder)->run();
            $this->fail('Seeder harus menolak bila sudah ada data nyata tanpa --force.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('--force', $exception->getMessage());
        }

        $this->assertDatabaseHas('users', ['email' => 'nyata@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'budi@eosnusantara.id']);
        $this->assertSame(1, User::withTrashed()->count());
    }

    public function test_force_purges_only_demo_rows_and_keeps_real_rows(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        config()->set('demo.force_seed', true);
        $this->createLegacySeedTables();

        User::factory()->create(['email' => 'nyata@example.test']);

        $demo = User::factory()->create(['email' => 'demo-lama@example.test']);
        $demo->forceFill(['data_origin' => 'dummy'])->save();

        (new DatabaseSeeder)->run();

        $this->assertDatabaseHas('users', ['email' => 'nyata@example.test']);
        $this->assertDatabaseMissing('users', ['email' => 'demo-lama@example.test']);
        $this->assertDatabaseHas('users', [
            'email' => 'budi@eosnusantara.id',
            'data_origin' => 'dummy',
        ]);
    }

    public function test_demo_account_password_comes_from_config(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        config()->set('demo.user_password', 'rahasia-demo-uji');
        $this->createLegacySeedTables();

        (new DatabaseSeeder)->run();

        $user = User::query()->where('email', 'budi@eosnusantara.id')->firstOrFail();

        $this->assertTrue(Hash::check('rahasia-demo-uji', $user->password));
        $this->assertFalse(Hash::check('password', $user->password));
    }

    public function test_empty_demo_password_fails_with_clear_message_and_creates_no_user(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        config()->set('demo.user_password', '');
        $this->createLegacySeedTables();

        try {
            (new DatabaseSeeder)->run();
            $this->fail('Seeder harus gagal bila password akun contoh kosong.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('DEMO_USER_PASSWORD', $exception->getMessage());
            $this->assertStringContainsString('wajib diisi', $exception->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => 'budi@eosnusantara.id']);
        $this->assertSame(0, User::withTrashed()->count());
    }

    public function test_demo_data_is_marked_dummy_with_relative_dates_and_active_campaigns(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        $this->createLegacySeedTables();

        (new DatabaseSeeder)->run();

        $this->assertGreaterThanOrEqual(6, DB::table('users')->where('data_origin', 'dummy')->count());
        $this->assertGreaterThanOrEqual(4, DB::table('proposal')->where('data_origin', 'dummy')->count());

        // Proposal published harus belum berakhir (tanggal relatif, bukan hardcode).
        $this->assertGreaterThanOrEqual(
            3,
            DB::table('proposal')
                ->where('data_origin', 'dummy')
                ->where('status', 'published')
                ->where('end_date', '>=', now()->toDateString())
                ->count(),
        );

        // Campaign contoh harus aktif dan periodenya masih berjalan.
        $this->assertGreaterThanOrEqual(
            1,
            DB::table('campaign')
                ->where('data_origin', 'dummy')
                ->where('status', 'active')
                ->where('periodEnd', '>=', now()->toDateString())
                ->count(),
        );

        // Profil perusahaan contoh punya rentang anggaran dan kategori.
        $profiles = DB::table('company_profiles')
            ->whereNotNull('sponsorship_min')
            ->whereNotNull('sponsorship_max')
            ->count();
        $this->assertGreaterThanOrEqual(3, $profiles);
        $this->assertGreaterThanOrEqual(6, DB::table('company_categories')->count());
    }

    public function test_seeded_user_visible_text_has_no_demo_markers(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        $this->createLegacySeedTables();

        (new DatabaseSeeder)->run();

        $visible = [];
        foreach (DB::table('users')->select(['name', 'email'])->get() as $row) {
            $visible[] = (string) $row->name;
            $visible[] = (string) $row->email;
        }
        foreach (DB::table('eo_profiles')->pluck('eo_name') as $name) {
            $visible[] = (string) $name;
        }
        foreach (DB::table('company_profiles')->pluck('companyName') as $name) {
            $visible[] = (string) $name;
        }
        foreach (DB::table('proposal')->select(['title', 'desctiption'])->get() as $row) {
            $visible[] = (string) $row->title;
            $visible[] = (string) $row->desctiption;
        }
        foreach (DB::table('campaign')->select(['title', 'description'])->get() as $row) {
            $visible[] = (string) $row->title;
            $visible[] = (string) $row->description;
        }
        foreach (DB::table('payments')->select(['external_id', 'plan_key', 'provider'])->get() as $row) {
            $visible[] = (string) $row->external_id;
            $visible[] = (string) $row->plan_key;
            $visible[] = (string) $row->provider;
        }
        foreach (DB::table('transaksi')->select(['idOrder', 'provider', 'provider_ref'])->get() as $row) {
            $visible[] = (string) $row->idOrder;
            $visible[] = (string) $row->provider;
            $visible[] = (string) $row->provider_ref;
        }

        $this->assertNotSame([], $visible);

        foreach ($visible as $text) {
            $this->assertDoesNotMatchRegularExpression(
                '/\b(demo|dummy|contoh|seed|test)\b|\bdata\s+uji\b/i',
                $text,
            );
        }
    }

    public function test_seeded_main_pages_for_each_role_do_not_leak_demo_markers(): void
    {
        $this->setGuardEnvironment('testing', 'true');
        $this->createLegacySeedTables();

        (new DatabaseSeeder)->run();

        $eo = User::where('email', UserSeeder::EO_EMAILS[0])->firstOrFail();
        $company = User::where('email', UserSeeder::COMPANY_EMAILS[0])->firstOrFail();
        $admin = User::factory()->admin()->create([
            'name' => 'Administrator Utama',
            'email' => 'admin@sponsormatch.id',
        ]);

        $pages = [
            'EO' => [
                $eo,
                [
                    'dashboard EO' => route('dashboard'),
                    'proposal EO' => route('proposals.index'),
                    'rekomendasi EO' => route('recommendations.index'),
                    'riwayat kolaborasi EO' => route('collaborations.index'),
                ],
            ],
            'Perusahaan' => [
                $company,
                [
                    'dashboard perusahaan' => route('dashboard'),
                    'rekomendasi perusahaan' => route('company.recommendations.index'),
                    'kampanye perusahaan' => route('company.campaigns.index'),
                    'billing perusahaan' => route('billing.index'),
                ],
            ],
            'Admin' => [
                $admin,
                [
                    'daftar akun admin' => route('admin.users.index'),
                    'daftar laporan admin' => route('admin.reports.index'),
                    'dashboard admin' => route('admin.dashboard'),
                ],
            ],
        ];

        foreach ($pages as $role => [$user, $urls]) {
            foreach ($urls as $label => $url) {
                $response = $this->actingAs($user)->get($url);
                $response->assertOk();

                /** @var array<string, mixed>|null $page */
                $page = $response->viewData('page');
                $this->assertIsArray($page);

                $encoded = json_encode(
                    $page['props'] ?? [],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
                $this->assertIsString($encoded);
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(demo|dummy|contoh|seed|test)\b|\bdata\s+uji\b/i',
                    $encoded,
                    'Props halaman '.$label.' ('.$role.') memuat kata terlarang.',
                );
                foreach (['data_origin', 'ai_is_dummy'] as $internalKey) {
                    $this->assertStringNotContainsStringIgnoringCase(
                        $internalKey,
                        $encoded,
                        'Props halaman '.$label.' ('.$role.') membocorkan kolom internal: '.$internalKey,
                    );
                }
            }
        }
    }

    public function test_factories_and_language_files_have_no_demo_markers(): void
    {
        $directories = [database_path('factories')];

        foreach ([resource_path('lang'), base_path('lang')] as $langDir) {
            if (is_dir($langDir)) {
                $directories[] = $langDir;
            }
        }

        $hits = [];

        foreach ($directories as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );

            /** @var \SplFileInfo $file */
            foreach ($iterator as $file) {
                if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'json'], true)) {
                    continue;
                }

                $contents = (string) file_get_contents($file->getPathname());

                if (preg_match('/\b(demo|dummy|contoh|seed|test)\b|\bdata\s+uji\b/i', $contents, $match) === 1) {
                    $hits[] = $file->getPathname().' → '.$match[0];
                }
            }
        }

        $this->assertSame(
            [],
            $hits,
            'Teks contoh di factory/berkas bahasa memuat kata terlarang: '.implode(', ', $hits),
        );
    }

    public function test_vue_templates_have_no_forbidden_demo_markers_in_visible_text(): void
    {
        $vueRoot = resource_path('js');
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($vueRoot, \FilesystemIterator::SKIP_DOTS),
        );

        /**
         * Allowlist eksplisit yang dikecualikan dari pemindaian `<template>`:
         *
         * 1. Komentar HTML (`<!-- ... -->`): tidak dirender ke teks yang dilihat pengguna.
         * 2. Atribut `data-test="..."`: selector hook pengujian otomatis bawaan starter kit
         *    (login, register, OTP, profil, navigasi), bukan teks tampilan.
         * 3. Atribut `placeholder="Contoh: ..."` statis: petunjuk format isian input form
         *    berbahasa Indonesia, bukan penanda data demo/dummy/uji.
         * 4. String literal `'Contoh: ...'` / `"Contoh: ..."` di dalam binding `:placeholder="..."`:
         *    petunjuk format isian input form dinamis (mis. jenis bantuan barang/jasa),
         *    bukan penanda data demo/dummy/uji.
         */
        $allowlistPatterns = [
            // 1. Komentar HTML non-terlihat.
            '/<!--.*?-->/s',
            // 2. Atribut data-test untuk selector pengujian otomatis.
            '/\bdata-test\s*=\s*"[^"]*"/',
            '/\bdata-test\s*=\s*\'[^\']*\'/',
            // 3. Placeholder statis generik berawalan "Contoh:".
            '/\bplaceholder\s*=\s*"Contoh:[^"]*"/u',
            '/\bplaceholder\s*=\s*\'Contoh:[^\']*\'/u',
        ];

        $forbiddenPattern = '/\b(demo|dummy|contoh|seed|test)\b|\bdata\s+uji\b|\bdata_origin\b|\bai_is_dummy\b/i';

        $scannedCount = 0;
        $hits = [];

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'vue') {
                continue;
            }

            $scannedCount++;
            $contents = (string) file_get_contents($file->getPathname());

            $openPos = strpos($contents, '<template>');
            $closePos = strrpos($contents, '</template>');

            if ($openPos === false || $closePos === false || $closePos <= $openPos) {
                continue;
            }

            $template = substr($contents, $openPos + strlen('<template>'), $closePos - ($openPos + strlen('<template>')));

            // Hapus allowlist 1-3 (komentar HTML, data-test, placeholder statis "Contoh:...").
            $sanitized = (string) preg_replace($allowlistPatterns, '', $template);

            // Allowlist 4: hapus literal 'Contoh: ...' / "Contoh: ..." di dalam binding :placeholder="...".
            $sanitized = (string) preg_replace_callback(
                '/:placeholder\s*=\s*"([^"]*)"/s',
                static function (array $matches): string {
                    $cleanedExpr = (string) preg_replace("/'Contoh:[^']*'/u", "''", $matches[1]);

                    return ':placeholder="'.$cleanedExpr.'"';
                },
                $sanitized,
            );
            $sanitized = (string) preg_replace_callback(
                "/:placeholder\\s*=\\s*'([^']*)'/s",
                static function (array $matches): string {
                    $cleanedExpr = (string) preg_replace('/"Contoh:[^"]*"/u', '""', $matches[1]);

                    return ":placeholder='".$cleanedExpr."'";
                },
                $sanitized,
            );

            $normalized = (string) preg_replace('/\s+/', ' ', $sanitized);

            if (preg_match($forbiddenPattern, $normalized, $match) === 1) {
                $relativePath = str_replace('\\', '/', str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()));
                $hits[] = $relativePath.' → '.$match[0];
            }
        }

        $this->assertGreaterThan(0, $scannedCount, 'Tidak ada berkas Vue yang dipindai.');
        $this->assertSame(
            [],
            $hits,
            'Template Vue memuat kata terlarang pada teks terlihat: '.implode(', ', $hits),
        );
    }

    public function test_admin_seeder_still_works_when_database_seeder_is_blocked(): void
    {
        $this->setGuardEnvironment('production', 'false');

        config([
            'admin.seed.name' => 'Admin',
            'admin.seed.email' => 'admin@example.test',
            'admin.seed.password' => 'secret-password-123',
        ]);

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        $this->assertSame(UserRole::Admin, $admin->role);
    }

    /**
     * Seeder data contoh masih mengisi beberapa tabel legacy yang sudah tidak
     * dibuat migrasi baru. Buat versi minimal hanya di test SQLite ini supaya
     * seluruh seeder bisa dijalankan sampai selesai.
     */
    private function createLegacySeedTables(): void
    {
        Schema::create('subscriptionplans', function (Blueprint $table): void {
            $table->increments('idSubsPlans');
            $table->string('name');
            $table->integer('price');
            $table->string('targetRole');
            $table->integer('durationDays');
            $table->boolean('isActive');
        });

        Schema::create('subscription', function (Blueprint $table): void {
            $table->increments('idSubscription');
            $table->unsignedInteger('idUser');
            $table->unsignedInteger('idSubsPlans');
            $table->dateTime('starts');
            $table->dateTime('ends');
            $table->string('status');
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updateAt')->nullable();
        });

        Schema::create('transaksi', function (Blueprint $table): void {
            $table->increments('idTransaksi');
            $table->unsignedInteger('idSubscription');
            $table->string('idOrder');
            $table->string('provider');
            $table->string('provider_ref');
            $table->integer('amount');
            $table->string('status');
            $table->timestamp('paidAt')->nullable();
            $table->timestamp('createdAt')->nullable();
            $table->timestamp('updateAt')->nullable();
        });

        Schema::create('campaignviewlogs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('idCampaign');
            $table->unsignedInteger('idViewer');
            $table->dateTime('viewedAt');
        });

        Schema::create('notification', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('idUser');
            $table->string('type');
            $table->string('message');
            $table->string('link');
            $table->dateTime('createdAt');
            $table->dateTime('readAt')->nullable();
        });

        Schema::create('bookmark', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('idUser');
            $table->unsignedInteger('saved_user_id');
        });

        Schema::create('usage_ai', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('idUser');
            $table->string('type');
            $table->date('usage_date');
            $table->integer('used');
        });
    }

    protected function tearDown(): void
    {
        config()->set('app.env', $this->originalConfigEnv);
        config()->set('demo', $this->originalDemoConfig);

        putenv('ADMIN_NAME');
        putenv('ADMIN_EMAIL');
        putenv('ADMIN_PASSWORD');
        unset($_ENV['ADMIN_NAME'], $_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD']);

        parent::tearDown();
    }

    private function setGuardEnvironment(string $appEnv, string $allowDemoSeed): void
    {
        config()->set('app.env', $appEnv);
        config()->set('demo.allow_seed', filter_var($allowDemoSeed, FILTER_VALIDATE_BOOL));
    }
}
