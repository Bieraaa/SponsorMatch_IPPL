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
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class DatabaseSeederGuardTest extends TestCase
{
    use RefreshDatabase;

    private string $originalConfigEnv;

    private string|false $originalAppEnvPutenv;

    private string|false $originalAllowPutenv;

    private mixed $originalAppEnvGlobal;

    private mixed $originalAllowGlobal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConfigEnv = (string) config('app.env');
        $this->originalAppEnvPutenv = getenv('APP_ENV');
        $this->originalAllowPutenv = getenv('ALLOW_DEMO_SEED');
        $this->originalAppEnvGlobal = $_ENV['APP_ENV'] ?? null;
        $this->originalAllowGlobal = $_ENV['ALLOW_DEMO_SEED'] ?? null;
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

    public function test_admin_seeder_still_works_when_database_seeder_is_blocked(): void
    {
        $this->setGuardEnvironment('production', 'false');

        putenv('ADMIN_NAME=Admin');
        putenv('ADMIN_EMAIL=admin@example.test');
        putenv('ADMIN_PASSWORD=secret-password-123');
        $_ENV['ADMIN_NAME'] = 'Admin';
        $_ENV['ADMIN_EMAIL'] = 'admin@example.test';
        $_ENV['ADMIN_PASSWORD'] = 'secret-password-123';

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
        $this->restoreEnvironment('APP_ENV', $this->originalAppEnvPutenv, $this->originalAppEnvGlobal);
        $this->restoreEnvironment('ALLOW_DEMO_SEED', $this->originalAllowPutenv, $this->originalAllowGlobal);
        config()->set('app.env', $this->originalConfigEnv);

        putenv('ADMIN_NAME');
        putenv('ADMIN_EMAIL');
        putenv('ADMIN_PASSWORD');
        unset($_ENV['ADMIN_NAME'], $_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD']);

        parent::tearDown();
    }

    private function setGuardEnvironment(string $appEnv, string $allowDemoSeed): void
    {
        putenv('APP_ENV='.$appEnv);
        $_ENV['APP_ENV'] = $appEnv;
        putenv('ALLOW_DEMO_SEED='.$allowDemoSeed);
        $_ENV['ALLOW_DEMO_SEED'] = $allowDemoSeed;
        config()->set('app.env', $appEnv);
    }

    private function restoreEnvironment(string $key, string|false $putenvValue, mixed $globalValue): void
    {
        if ($putenvValue === false) {
            putenv($key);
        } else {
            putenv($key.'='.$putenvValue);
        }

        if ($globalValue === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $globalValue;
        }
    }
}
