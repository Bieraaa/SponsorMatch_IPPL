<?php

namespace Tests\Qa;

use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Harness QA (TIDAK dijalankan oleh suite default karena berada di tests/Qa).
 *
 * Menguji komposisi middleware tiap route terhadap 12 kondisi akun dengan
 * mendaftarkan route sementara ber-middleware SAMA. Ini memisahkan aturan
 * akses route-group dari logika controller, sehingga bisa diuji untuk semua
 * route tanpa perlu menyiapkan parameter model.
 *
 * Jalankan:
 *   php artisan test tests/Qa/QaAccessMatrixTest.php
 */
class QaAccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{guest: bool, admin: bool, email_verified: bool, account_active: bool, identity_verified: bool, banned: bool}>
     */
    private function conditions(): array
    {
        return [
            'tamu' => $this->state(guest: true),
            'eo_gratis' => $this->state(),
            'perusahaan_gratis' => $this->state(),
            'admin' => $this->state(admin: true),
            'email_belum_verifikasi' => $this->state(emailVerified: false),
            'identitas_belum_diajukan' => $this->state(identityVerified: false),
            'pending' => $this->state(identityVerified: false),
            'revision' => $this->state(identityVerified: false),
            'rejected' => $this->state(identityVerified: false),
            'suspended' => $this->state(accountActive: false),
            'banned' => $this->state(accountActive: false, banned: true),
            'eo_premium' => $this->state(),
            'perusahaan_premium' => $this->state(),
        ];
    }

    /**
     * @return array{guest: bool, admin: bool, email_verified: bool, account_active: bool, identity_verified: bool, banned: bool}
     */
    private function state(
        bool $guest = false,
        bool $admin = false,
        bool $emailVerified = true,
        bool $accountActive = true,
        bool $identityVerified = true,
        bool $banned = false,
    ): array {
        return [
            'guest' => $guest,
            'admin' => $admin,
            'email_verified' => $emailVerified,
            'account_active' => $accountActive,
            'identity_verified' => $identityVerified,
            'banned' => $banned,
        ];
    }

    private function userFor(string $condition): ?User
    {
        if ($condition === 'tamu') {
            return null;
        }

        $attributes = [];

        if ($condition === 'perusahaan_gratis' || $condition === 'perusahaan_premium') {
            $attributes = ['role' => UserRole::Perusahaan->value];
        }

        $user = match ($condition) {
            'admin' => User::factory()->admin()->create(),
            'email_belum_verifikasi' => User::factory()->unverified()->create(),
            'identitas_belum_diajukan' => User::factory()->create([
                'verification_status' => VerificationStatus::Unsubmitted->value,
            ]),
            'pending' => User::factory()->create([
                'verification_status' => VerificationStatus::Pending->value,
            ]),
            'revision' => User::factory()->create([
                'verification_status' => VerificationStatus::Revision->value,
            ]),
            'rejected' => User::factory()->create([
                'verification_status' => VerificationStatus::Rejected->value,
            ]),
            'suspended' => User::factory()->suspended()->create(),
            'banned' => User::factory()->banned()->create(),
            default => User::factory()->create($attributes),
        };

        if (in_array($condition, ['eo_premium', 'perusahaan_premium'], true)) {
            Subscription::query()->create([
                'user_id' => $user->id,
                'plan_key' => $condition === 'eo_premium' ? 'premium_eo' : 'premium_sponsor',
                'role' => $condition === 'eo_premium' ? 'eo' : 'sponsor',
                'status' => 'active',
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addDays(29),
            ]);
        }

        return $user;
    }

    /**
     * @param  array{guest: bool, admin: bool, email_verified: bool, account_active: bool, identity_verified: bool, banned: bool}  $state
     * @param  array<int, string>  $middleware
     * @return array{status: int, blocked_by: string|null, reason: string}
     */
    private function expected(array $state, array $middleware): array
    {
        foreach ($middleware as $entry) {
            $name = explode(':', $entry, 2)[0];

            if (in_array($name, ['web', 'throttle', 'signed'], true)) {
                continue;
            }

            if ($name === 'guest') {
                if (! $state['guest']) {
                    return ['status' => 302, 'blocked_by' => 'guest', 'reason' => 'sudah login'];
                }

                continue;
            }

            if ($name === 'auth') {
                if ($state['guest']) {
                    return ['status' => 302, 'blocked_by' => 'auth', 'reason' => 'belum login'];
                }

                continue;
            }

            if ($name === 'verified') {
                if (! $state['guest'] && ! $state['email_verified']) {
                    return ['status' => 302, 'blocked_by' => 'verified', 'reason' => 'email belum verifikasi'];
                }

                continue;
            }

            if ($name === 'not-admin') {
                if (! $state['guest'] && $state['admin']) {
                    return ['status' => 302, 'blocked_by' => 'not-admin', 'reason' => 'admin memakai fitur EO/perusahaan'];
                }

                continue;
            }

            if ($name === 'admin') {
                if (! $state['guest'] && ! $state['admin']) {
                    return ['status' => 403, 'blocked_by' => 'admin', 'reason' => 'bukan admin'];
                }

                continue;
            }

            if ($name === 'account.active') {
                if (! $state['guest'] && ! $state['admin'] && ! $state['account_active']) {
                    return ['status' => 302, 'blocked_by' => 'account.active', 'reason' => 'akun tidak aktif'];
                }

                continue;
            }

            if ($name === 'account.verified') {
                if (! $state['guest'] && ! $state['admin'] && ! $state['identity_verified']) {
                    return ['status' => 302, 'blocked_by' => 'account.verified', 'reason' => 'identitas belum terverifikasi'];
                }

                continue;
            }

            if ($name === 'account.not-banned') {
                if (! $state['guest'] && $state['banned']) {
                    return ['status' => 302, 'blocked_by' => 'account.not-banned', 'reason' => 'akun diblokir'];
                }

                continue;
            }

            if ($name === 'password.confirm' || $name === 'Illuminate\Auth\Middleware\RequirePassword') {
                // Semua request uji dianggap sudah konfirmasi kata sandi.
                continue;
            }
        }

        return ['status' => 200, 'blocked_by' => null, 'reason' => 'lolos middleware'];
    }

    public function test_access_matrix(): void
    {
        $conditions = $this->conditions();
        $users = [];

        foreach ($conditions as $condition => $state) {
            $users[$condition] = $this->userFor($condition);
        }

        $routes = collect(Route::getRoutes())
            ->filter(function ($route): bool {
                $uri = $route->uri();

                if (str_starts_with($uri, '_inertia') || str_starts_with($uri, '.well-known')) {
                    return false;
                }

                if (in_array($uri, ['up', 'storage/{path}'], true)) {
                    return false;
                }

                return ! in_array('signed', $route->gatherMiddleware(), true);
            })
            ->values();

        $temp = [];
        $index = 0;

        foreach ($routes as $route) {
            $middleware = array_values(array_filter(
                $route->gatherMiddleware(),
                fn (string $entry): bool => ! str_starts_with($entry, 'throttle:'),
            ));

            $uri = '/__qa/access/'.$index++;
            $temp[] = ['route' => $route, 'middleware' => $middleware, 'uri' => $uri];

            Route::middleware($middleware)->get($uri, fn () => response('ok'));
        }

        $matrix = [];
        $mismatches = [];

        foreach ($temp as $row) {
            $route = $row['route'];
            $middleware = $row['middleware'];
            $perCondition = [];

            foreach ($conditions as $condition => $state) {
                $user = $users[$condition];

                if ($user !== null) {
                    $this->actingAs($user);
                    $this->withSession(['auth.password_confirmed_at' => time()]);
                }

                $response = $this->get($row['uri']);
                $actual = $response->getStatusCode();
                $expected = $this->expected($state, $middleware);

                $ok = $actual === $expected['status'];
                $perCondition[$condition] = [
                    'status' => $actual,
                    'expected' => $expected['status'],
                    'ok' => $ok,
                    'blocked_by' => $expected['blocked_by'],
                    'reason' => $expected['reason'],
                    'location' => $response->headers->get('Location'),
                ];

                if (! $ok) {
                    $mismatches[] = [
                        'route' => $route->getName() ?? $route->uri(),
                        'uri' => $route->uri(),
                        'condition' => $condition,
                        'expected' => $expected['status'],
                        'actual' => $actual,
                        'middleware' => $middleware,
                        'location' => $response->headers->get('Location'),
                    ];
                }
            }

            $matrix[] = [
                'name' => $route->getName(),
                'method' => implode('|', $route->methods()),
                'uri' => $route->uri(),
                'middleware' => $middleware,
                'conditions' => $perCondition,
            ];

            $this->app['auth']->forgetGuards();
        }

        $dir = base_path('docs/qa');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents(
            $dir.'/access-matrix.json',
            json_encode(['generated_at' => now()->toIso8601String(), 'routes' => $matrix, 'mismatches' => $mismatches], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
        );

        $lines = [
            '# Matriks Akses Otomatis (middleware)',
            '',
            'Dibuat oleh `php artisan test tests/Qa/QaAccessMatrixTest.php`.',
            '',
            '- Route diuji: '.count($matrix),
            '- Kondisi: '.implode(', ', array_keys($conditions)),
            '- Ketidaksesuaian: '.count($mismatches),
            '',
        ];

        if ($mismatches !== []) {
            $lines[] = '## Ketidaksesuaian';
            $lines[] = '';
            $lines[] = '| Route | Kondisi | Harapan | Aktual | Middleware |';
            $lines[] = '| --- | --- | --- | --- | --- |';

            foreach ($mismatches as $mismatch) {
                $lines[] = sprintf(
                    '| `%s` | %s | %d | %d | `%s` |',
                    $mismatch['uri'],
                    $mismatch['condition'],
                    $mismatch['expected'],
                    $mismatch['actual'],
                    implode(', ', $mismatch['middleware']),
                );
            }

            $lines[] = '';
        }

        $lines[] = '## Ringkasan per kelompok middleware';
        $lines[] = '';
        $lines[] = '| Middleware (tanpa web/throttle) | Jumlah route | Hasil |';
        $lines[] = '| --- | ---: | --- |';

        $groups = [];

        foreach ($matrix as $row) {
            $signature = implode(', ', array_values(array_filter(
                $row['middleware'],
                fn (string $entry): bool => ! in_array(explode(':', $entry, 2)[0], ['web', 'throttle'], true),
            )));
            $groups[$signature][] = $row;
        }

        ksort($groups);

        foreach ($groups as $signature => $rows) {
            $failed = 0;

            foreach ($rows as $row) {
                foreach ($row['conditions'] as $condition) {
                    if (! $condition['ok']) {
                        $failed++;
                    }
                }
            }

            $lines[] = sprintf('| `%s` | %d | %s |', $signature === '' ? '(publik)' : $signature, count($rows), $failed === 0 ? 'sesuai' : $failed.' selisih');
        }

        file_put_contents($dir.'/access-matrix.md', implode(PHP_EOL, $lines).PHP_EOL);

        $this->assertSame([], $mismatches, 'Ada ketidaksesuaian matriks akses; lihat docs/qa/access-matrix.md');
    }
}
