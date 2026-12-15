<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\CompanyProfile;
use App\Models\EoProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Direktori seluruh akun pengguna (EO & perusahaan) untuk admin.
 *
 * Halaman ini hanya untuk MELIHAT dan menyaring akun. Data sensitif
 * seperti NPWP/NIB, password, token, dan nomor identitas tidak pernah
 * dimuat ke props Inertia. Kolom profil yang diambil dibatasi lewat
 * eager loading selektif agar ciphertext identitas tidak ikut terkirim.
 */
class UserController extends Controller
{
    /**
     * Peran publik yang boleh muncul di direktori akun.
     *
     * Akun admin internal sengaja dikecualikan: direktori ini dipakai untuk
     * meninjau akun EO/perusahaan, bukan untuk mengelola sesama admin.
     *
     * @var array<int, string>
     */
    private const DIRECTORY_ROLES = [
        UserRole::Perusahaan->value,
        UserRole::EventOrganizer->value,
    ];

    public function index(Request $request): Response
    {
        $role = (string) $request->query('role', 'all');
        $search = mb_substr(trim((string) $request->query('search', '')), 0, 100);

        if (! in_array($role, self::DIRECTORY_ROLES, true)) {
            $role = 'all';
        }

        $users = $this->realDirectoryUsers()
            ->with([
                'companyProfile:idCompany,idUser,companyName,industry',
                'eoProfile:idEventOrganizer,idUser,eo_name,eo_field',
            ])
            ->when($role !== 'all', fn ($query) => $query->where('role', $role))
            ->when($search !== '', function ($query) use ($search): void {
                $like = '%'.$this->escapeLike($search).'%';

                $query->where(function ($query) use ($like): void {
                    $query->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('nomor_telepon', 'like', $like)
                        ->orWhereHas('companyProfile', fn ($profile) => $profile->where('companyName', 'like', $like))
                        ->orWhereHas('eoProfile', fn ($profile) => $profile->where('eo_name', 'like', $like));
                });
            })
            ->orderByDesc('id')
            ->paginate(20);

        $rows = array_map(
            fn (User $user): array => $this->toRow($user),
            $users->items(),
        );

        return Inertia::render('admin/users/Index', [
            'users' => [
                'data' => $rows,
                'current_page' => $users->currentPage(),
                'last_page' => $users->lastPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'from' => $users->firstItem(),
                'to' => $users->lastItem(),
            ],
            'filters' => [
                'role' => $role,
                'search' => $search,
            ],
            'counts' => [
                'all' => $this->realDirectoryUsers()->count(),
                'sponsor' => $this->realDirectoryUsers()->where('role', UserRole::Perusahaan->value)->count(),
                'eo' => $this->realDirectoryUsers()->where('role', UserRole::EventOrganizer->value)->count(),
                'pending_verification' => $this->realDirectoryUsers()
                    ->where('verification_status', VerificationStatus::Pending->value)
                    ->count(),
                'suspended_or_banned' => $this->realDirectoryUsers()
                    ->whereIn('account_status', [
                        AccountStatus::Suspended->value,
                        AccountStatus::Banned->value,
                    ])
                    ->count(),
            ],
        ]);
    }

    /**
     * Selaraskan direktori admin dengan Dashboard Admin: kecualikan akun
     * data contoh agar total operasional selalu konsisten.
     *
     * @return Builder<User>
     */
    private function realDirectoryUsers(): Builder
    {
        return User::query()
            ->whereIn('role', self::DIRECTORY_ROLES)
            ->where(function (Builder $query): void {
                $query->where('data_origin', '!=', 'dummy')->orWhereNull('data_origin');
            });
    }

    /**
     * Bentuk baris aman untuk ditampilkan di tabel admin.
     *
     * Nilai enum dibaca dari atribut mentah lalu diubah ke enum agar tidak
     * bergantung pada tipe properti dinamis Eloquent. Dengan begitu tipe
     * yang dikirim tetap konsisten tanpa membocorkan kolom sensitif.
     *
     * @return array<string, mixed>
     */
    private function toRow(User $user): array
    {
        $role = $this->roleOf($user);
        $verification = $this->verificationOf($user);
        $account = $this->accountOf($user);

        $company = $user->getRelation('companyProfile');
        $company = $company instanceof CompanyProfile ? $company : null;
        $companyName = $company instanceof CompanyProfile ? $company->companyName : null;
        $companyIndustry = $company instanceof CompanyProfile ? $company->industry : null;

        $eo = $user->getRelation('eoProfile');
        $eoName = $eo instanceof EoProfile ? $eo->eo_name : null;
        $eoField = $eo instanceof EoProfile ? $eo->eo_field : null;

        return [
            'id' => (int) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $role?->value,
            'role_label' => $role?->label(),
            'organization_name' => $companyName ?? $eoName,
            'industry' => $companyIndustry ?? $eoField,
            'verification_status' => $verification?->value,
            'verification_status_label' => $verification?->label(),
            'account_status' => $account?->value,
            'account_status_label' => $account?->label(),
            'created_at' => $this->isoDate($user->getRawOriginal('created_at')),
            'last_login_at' => $this->isoDate($user->getRawOriginal('last_login_at')),
        ];
    }

    private function roleOf(User $user): ?UserRole
    {
        $value = $user->getRawOriginal('role');

        return is_string($value) ? UserRole::tryFrom($value) : null;
    }

    private function verificationOf(User $user): ?VerificationStatus
    {
        $value = $user->getRawOriginal('verification_status');

        return is_string($value) ? VerificationStatus::tryFrom($value) : null;
    }

    private function accountOf(User $user): ?AccountStatus
    {
        $value = $user->getRawOriginal('account_status');

        return is_string($value) ? AccountStatus::tryFrom($value) : null;
    }

    private function isoDate(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toIso8601String();
    }

    /**
     * Netralkan wildcard LIKE dari input pencarian agar pengguna yang
     * mengetik "%" atau "_" tidak mengubah pola query.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
