<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AdminSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_seeder_fails_when_password_is_empty(): void
    {
        putenv('ADMIN_NAME=Admin');
        putenv('ADMIN_EMAIL=admin@example.test');
        putenv('ADMIN_PASSWORD=');
        $_ENV['ADMIN_NAME'] = 'Admin';
        $_ENV['ADMIN_EMAIL'] = 'admin@example.test';
        $_ENV['ADMIN_PASSWORD'] = '';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ADMIN_PASSWORD');

        $this->seed(AdminSeeder::class);
    }

    public function test_admin_seeder_sets_email_verified_and_admin_role(): void
    {
        putenv('ADMIN_NAME=Admin SponsorMatch');
        putenv('ADMIN_EMAIL=admin@example.test');
        putenv('ADMIN_PASSWORD=secret-password-123');
        $_ENV['ADMIN_NAME'] = 'Admin SponsorMatch';
        $_ENV['ADMIN_EMAIL'] = 'admin@example.test';
        $_ENV['ADMIN_PASSWORD'] = 'secret-password-123';

        $this->seed(AdminSeeder::class);

        $admin = User::where('email', 'admin@example.test')->firstOrFail();

        $this->assertSame(UserRole::Admin, $admin->role);
        $this->assertNotNull($admin->email_verified_at);
        $this->assertTrue($admin->isActive);
    }

    protected function tearDown(): void
    {
        putenv('ADMIN_NAME');
        putenv('ADMIN_EMAIL');
        putenv('ADMIN_PASSWORD');
        unset($_ENV['ADMIN_NAME'], $_ENV['ADMIN_EMAIL'], $_ENV['ADMIN_PASSWORD']);

        parent::tearDown();
    }
}
