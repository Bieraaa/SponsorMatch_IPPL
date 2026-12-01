<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Models\AccountSanction;
use App\Models\User;
use App\Services\AccountStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `account_status` adalah sumber kebenaran; `isActive` hanya turunan.
 */
class AccountStatusServiceTest extends TestCase
{
    use RefreshDatabase;

    private AccountStatusService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(AccountStatusService::class);
    }

    public function test_suspend_sets_status_and_derived_flag_and_records_sanction(): void
    {
        $user = User::factory()->create();

        $sanction = $this->service->suspend(
            $user,
            'Melanggar pedoman komunitas.',
            now()->addDays(3),
            'Catatan internal.',
        );

        $user->refresh();

        $this->assertSame(AccountStatus::Suspended, $user->account_status);
        $this->assertFalse($user->isActive);
        $this->assertSame(AccountSanction::TYPE_SUSPENSION, $sanction->type);
        $this->assertSame('Melanggar pedoman komunitas.', $sanction->reason_public);
        $this->assertNotNull($sanction->ends_at);
    }

    public function test_ban_sets_status_and_removes_database_sessions(): void
    {
        config(['session.driver' => 'database', 'session.table' => 'sessions']);

        $user = User::factory()->create();

        DB::table('sessions')->insert([
            'id' => 'session-uji',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'phpunit',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);

        $this->service->ban($user, 'Penipuan berulang.');

        $user->refresh();

        $this->assertSame(AccountStatus::Banned, $user->account_status);
        $this->assertFalse($user->isActive);
        $this->assertNull($user->remember_token);
        $this->assertDatabaseMissing('sessions', ['id' => 'session-uji']);
    }

    public function test_warning_does_not_change_access(): void
    {
        $user = User::factory()->create();

        $this->service->warn($user, 'Teguran pertama.');

        $user->refresh();

        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->isActive);
        $this->assertDatabaseHas('account_sanctions', [
            'user_id' => $user->id,
            'type' => AccountSanction::TYPE_WARNING,
        ]);
    }

    public function test_reinstate_lifts_sanctions_and_activates_account(): void
    {
        $user = User::factory()->create();

        $this->service->suspend($user, 'Sementara.');
        $this->service->reinstate($user);

        $user->refresh();

        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->isActive);
        $this->assertSame(
            0,
            $user->accountSanctions()->whereNull('lifted_at')->count(),
        );
    }

    public function test_expired_suspension_with_ends_at_is_recovered_automatically(): void
    {
        $user = User::factory()->create();

        $this->service->suspend($user, 'Tiga hari.', now()->subMinute());

        $this->assertTrue($this->service->recoverExpiredSuspension($user));

        $user->refresh();

        $this->assertSame(AccountStatus::Active, $user->account_status);
        $this->assertTrue($user->isActive);
    }

    public function test_suspension_without_ends_at_is_never_recovered_automatically(): void
    {
        $user = User::factory()->create();

        $this->service->suspend($user, 'Tanpa batas waktu.');

        $this->assertFalse($this->service->recoverExpiredSuspension($user));

        $user->refresh();

        $this->assertSame(AccountStatus::Suspended, $user->account_status);
        $this->assertFalse($user->isActive);
    }

    public function test_future_suspension_is_not_recovered_early(): void
    {
        $user = User::factory()->create();

        $this->service->suspend($user, 'Masih berjalan.', now()->addDays(2));

        $this->assertFalse($this->service->recoverExpiredSuspension($user));

        $this->assertSame(AccountStatus::Suspended, $user->refresh()->account_status);
    }

    public function test_expired_suspension_is_not_recovered_when_another_active_sanction_exists(): void
    {
        $user = User::factory()->create();

        // Suspensi lama yang sudah kedaluwarsa.
        $expired = $this->service->suspend($user, 'Kedaluwarsa.', now()->subMinute());

        // Ada sanksi aktif lain yang belum berakhir - akun tidak boleh pulih.
        $user->accountSanctions()->create([
            'type' => AccountSanction::TYPE_SUSPENSION,
            'reason_public' => 'Masih aktif.',
            'starts_at' => now(),
            'ends_at' => null,
            'lifted_at' => null,
            'source' => AccountSanction::SOURCE_ADMIN,
        ]);

        // Paksa status tetap suspended (sanction kedua dibuat langsung).
        $user->forceFill([
            'account_status' => AccountStatus::Suspended,
            'isActive' => false,
        ])->save();

        $this->assertFalse($this->service->recoverExpiredSuspension($user->refresh()));

        $user->refresh();
        $this->assertSame(AccountStatus::Suspended, $user->account_status);
        $this->assertFalse($user->isActive);
        $this->assertNull($expired->refresh()->lifted_at);
    }

    public function test_account_status_and_is_active_never_diverge(): void
    {
        $user = User::factory()->create();

        foreach ([
            AccountStatus::Suspended,
            AccountStatus::Banned,
            AccountStatus::Active,
        ] as $status) {
            $this->service->transition($user, $status);
            $user->refresh();

            $this->assertSame(
                $status === AccountStatus::Active,
                (bool) $user->isActive,
                "isActive tidak sesuai untuk status {$status->value}.",
            );
            $this->assertSame($status, $user->account_status);
        }
    }

    public function test_sync_derived_flag_repairs_drift(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['isActive' => false])->save();

        $this->service->syncDerivedFlag($user);

        $this->assertTrue($user->refresh()->isActive);
    }

    public function test_ban_deletes_database_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $table = config('session.table', 'sessions');

        if (! Schema::hasTable($table)) {
            Schema::create($table, function ($table): void {
                $table->string('id')->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
            });
        }

        DB::table($table)->insert([
            'id' => 'sess-test-ban',
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);

        $this->service->ban($user, 'Tes ban.');

        $this->assertDatabaseMissing($table, ['id' => 'sess-test-ban']);
    }
}
