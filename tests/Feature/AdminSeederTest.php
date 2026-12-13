<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * AdminSeeder membaca kredensial dari `config('admin.seed.*')` (config/admin.php),
 * bukan `env()` langsung, supaya tetap bekerja setelah `config:cache`.
 * Tes memakai config()->set, bukan putenv.
 */
class AdminSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        putenv('ADMIN_NAME');
        putenv('ADMIN_EMAIL');
        putenv('ADMIN_PASSWORD');
        unset($_ENV['ADMIN_NAME'], $_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD']);

        parent::tearDown();
    }

    public function test_admin_seeder_fails_when_password_is_empty(): void
    {
        config([
            'admin.seed.name' => 'Admin',
            'admin.seed.email' => 'admin@example.test',
            'admin.seed.password' => '',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_PASSWORD');

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_fails_when_name_is_empty(): void
    {
        config([
            'admin.seed.name' => '',
            'admin.seed.email' => 'admin@example.test',
            'admin.seed.password' => 'secret-password-123',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_NAME');

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_fails_when_email_is_empty(): void
    {
        config([
            'admin.seed.name' => 'Admin',
            'admin.seed.email' => '',
            'admin.seed.password' => 'secret-password-123',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_EMAIL');

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_sets_email_verified_and_admin_role_from_config_even_when_env_is_empty(): void
    {
        putenv('ADMIN_NAME=');
        putenv('ADMIN_EMAIL=');
        putenv('ADMIN_PASSWORD=');
        unset($_ENV['ADMIN_NAME'], $_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD']);

        config([
            'admin.seed.name' => 'Admin SponsorMatch',
            'admin.seed.email' => 'admin@example.test',
            'admin.seed.password' => 'secret-password-123',
        ]);

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertNotNull($admin->email_verified_at);
        $this->assertTrue($admin->isActive);
    }
}
