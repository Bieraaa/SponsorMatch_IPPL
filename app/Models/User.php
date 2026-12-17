<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Enums\VerificationStatus;
use App\Notifications\ResetPasswordNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * Akun pengguna — SATU-SATUNYA tabel user aplikasi (`users`).
 *
 * @property string $data_origin Penanda internal `real`/`dummy`; tidak pernah dikirim ke UI.
 */
/*
 * `role`, `verification_status`, dan `account_status` SENGAJA tidak masuk
 * fillable. Ketiganya hanya boleh diubah lewat jalur eksplisit:
 *   - role bisnis     : registrasi tervalidasi / seeder
 *   - status akun     : AccountStatusService
 *   - status verifikasi: alur pengajuan & keputusan admin
 *
 * `status_subscription` juga TIDAK fillable. Itu hanya kolom turunan yang
 * disinkronkan oleh SubscriptionService berdasarkan tabel `subscriptions`.
 *
 * Ini mencegah eskalasi hak akses lewat mass assignment.
 */
#[Fillable(['name', 'email', 'password', 'nomor_telepon', 'jabatan', 'avatar'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'data_origin'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * Stage pipeline yang dianggap sebagai kerja sama yang masih berjalan.
     *
     * `sent`/`viewed` masih berupa proposal yang belum disepakati, sedangkan
     * `done` dan `rejected` sudah selesai. `negotiating`, `deal`, dan
     * `waiting_report` berarti masih ada proses kerja sama yang aktif,
     * sehingga akun belum boleh dihapus.
     *
     * @var array<int, string>
     */
    public const ACTIVE_COLLABORATION_STAGES = [
        'negotiating',
        'deal',
        'waiting_report',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'role' => UserRole::class,
            'verification_status' => VerificationStatus::class,
            'account_status' => AccountStatus::class,
            'rating' => 'decimal:1',
            'isActive' => 'boolean',
            'last_login_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'ai_extraction_consent_at' => 'datetime',
        ];
    }

    /**
     * Apakah pengguna pernah menyetujui pengiriman dokumen ke Gemini.
     * Persetujuan tetap diminta per aksi di UI; kolom ini hanya jejak audit.
     */
    public function hasAiExtractionConsent(): bool
    {
        return $this->ai_extraction_consent_at !== null;
    }

    /**
     * URL publik foto profil.
     *
     * Di database hanya disimpan PATH relatif (mis. `avatars/12/x.jpg`).
     * Accessor ini mengubahnya menjadi URL yang bisa dipakai langsung oleh
     * `<img src>` / AvatarImage. Nilai absolut (mis. foto lama dari Google)
     * dibiarkan apa adanya.
     *
     * Gunakan `$user->getRawOriginal('avatar')` bila butuh path mentah
     * (mis. saat menghapus file lama dari storage).
     */
    protected function avatar(): Attribute
    {
        return Attribute::make(
            get: function (?string $value): ?string {
                if (blank($value)) {
                    return null;
                }

                if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
                    return $value;
                }

                return Storage::disk(config('sponsormatch.profile_photo.disk', 'public'))
                    ->url($value);
            },
        );
    }

    /**
     * Nama perusahaan untuk akun sponsor.
     *
     * `users.name` menyimpan nama orang yang mendaftar, sedangkan nama
     * badan usaha ada di `company_profiles.companyName`. Dashboard dan
     * topbar perusahaan memakai nama badan usaha agar sesuai desain.
     * Nilainya null untuk Event Organizer.
     */
    protected function companyName(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                if ($this->role !== UserRole::Perusahaan) {
                    return null;
                }

                return $this->companyProfile?->companyName;
            },
        );
    }

    /**
     * @return HasOne<EoProfile, $this>
     */
    public function eoProfile(): HasOne
    {
        return $this->hasOne(EoProfile::class, 'idUser', 'id');
    }

    /**
     * @return HasOne<CompanyProfile, $this>
     */
    public function companyProfile(): HasOne
    {
        return $this->hasOne(CompanyProfile::class, 'idUser', 'id');
    }

    /**
     * Campaign sponsorship milik akun perusahaan.
     *
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class, 'idUser', 'id');
    }

    /**
     * Proposal sponsorship milik akun Event Organizer.
     *
     * @return HasMany<Proposal, $this>
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class, 'idUser', 'id');
    }

    /**
     * Riwayat langganan Premium (tabel baru `subscriptions`, bukan
     * `subscription` legacy).
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'user_id', 'id')->orderByDesc('id');
    }

    /**
     * Tagihan langganan (tabel baru `payments`, bukan `transaksi` legacy).
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'user_id', 'id')->orderByDesc('id');
    }

    /**
     * Ledger token fitur Gratis.
     *
     * @return HasMany<UsageToken, $this>
     */
    public function usageTokens(): HasMany
    {
        return $this->hasMany(UsageToken::class, 'user_id', 'id');
    }

    /**
     * Ulasan yang diterima akun ini (ditulis akun lain).
     *
     * @return HasMany<Review, $this>
     */
    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'to_user_id', 'id');
    }

    /**
     * Ulasan yang ditulis akun ini untuk akun lain.
     *
     * @return HasMany<Review, $this>
     */
    public function reviewsWritten(): HasMany
    {
        return $this->hasMany(Review::class, 'from_user_id', 'id');
    }

    /**
     * Ringkasan rating yang benar-benar berasal dari ulasan diterima.
     *
     * `users.rating` adalah nilai cache untuk pengurutan/pencarian. Saat
     * ulasan sudah ada, rata-rata dari tabel `riviews` selalu diutamakan
     * agar angka pada profil tidak menyimpang dari bintang yang tampil.
     *
     * @return array{count: int, average: float|null, breakdown: array<int, int>}
     */
    public function reviewSummary(): array
    {
        $query = $this->reviewsReceived();
        $count = (clone $query)->count();

        $breakdown = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];

        if ($count > 0) {
            $rows = (clone $query)
                ->selectRaw('rating, COUNT(*) as total')
                ->groupBy('rating')
                ->pluck('total', 'rating');

            foreach ($rows as $rating => $total) {
                $star = (int) $rating;

                if (array_key_exists($star, $breakdown)) {
                    $breakdown[$star] = (int) $total;
                }
            }
        }

        return [
            'count' => $count,
            'average' => $count > 0
                ? round((float) ((clone $query)->avg('rating') ?? 0), 1)
                : null,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Jumlah kerja sama yang masih berjalan.
     *
     * EO dihitung dari proposal miliknya, sedangkan perusahaan dihitung
     * dari tracking pipeline yang ditujukan kepadanya. Stage final
     * (`done`/`rejected`) tidak dihitung karena kerja sama sudah selesai.
     */
    public function activeCollaborationCount(): int
    {
        $query = TrackingPipeline::query()
            ->whereIn('stage', self::ACTIVE_COLLABORATION_STAGES);

        if ($this->isCompany()) {
            $query->where('company_user_id', $this->getKey());
        } else {
            $query->whereHas(
                'proposal',
                fn ($proposalQuery) => $proposalQuery->where('idUser', $this->getKey()),
            );
        }

        return $query->count();
    }

    /**
     * Jumlah campaign perusahaan yang masih terhitung aktif.
     */
    public function activeCampaignCount(): int
    {
        if (! $this->isCompany()) {
            return 0;
        }

        return $this->campaigns()->active()->count();
    }

    /**
     * Jumlah proposal EO yang sudah terbit dan tanggal eventnya belum lewat.
     */
    public function activeProposalCount(): int
    {
        if (! $this->isEventOrganizer()) {
            return 0;
        }

        return $this->proposals()
            ->where('status', '!=', 'draft')
            ->notEnded()
            ->count();
    }

    /**
     * Ringkasan penghalang penghapusan akun (kolaborasi, campaign, atau proposal aktif).
     *
     * @return array{collaborations: int, campaigns: int, proposals: int, message: string|null}
     */
    public function accountDeletionBlockers(): array
    {
        $collaborations = $this->activeCollaborationCount();
        $campaigns = $this->activeCampaignCount();
        $proposals = $this->activeProposalCount();

        $reasons = [];

        if ($collaborations > 0) {
            $reasons[] = "{$collaborations} kolaborasi yang masih berjalan";
        }

        if ($campaigns > 0) {
            $reasons[] = "{$campaigns} campaign yang masih aktif";
        }

        if ($proposals > 0) {
            $reasons[] = "{$proposals} proposal yang masih aktif";
        }

        $message = $reasons !== []
            ? 'Akun tidak dapat dihapus karena masih ada '.implode(' dan ', $reasons).'. Selesaikan atau nonaktifkan terlebih dahulu.'
            : null;

        return [
            'collaborations' => $collaborations,
            'campaigns' => $campaigns,
            'proposals' => $proposals,
            'message' => $message,
        ];
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /**
     * Email verifikasi memakai notifikasi buatan aplikasi (bahasa Indonesia,
     * link bertanda tangan 5 menit), bukan notifikasi bawaan Laravel.
     *
     * Jalur utama verifikasi tetap kode OTP di /verify-otp; email ini adalah
     * cadangan bila OTP tidak masuk.
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    public function isEventOrganizer(): bool
    {
        return $this->role === UserRole::EventOrganizer;
    }

    public function isCompany(): bool
    {
        return $this->role === UserRole::Perusahaan;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isVerifiedAccount(): bool
    {
        return $this->verification_status === VerificationStatus::Verified;
    }

    public function hasActiveAccount(): bool
    {
        return $this->account_status === AccountStatus::Active;
    }

    public function isSuspended(): bool
    {
        return $this->account_status === AccountStatus::Suspended;
    }

    public function isBanned(): bool
    {
        return $this->account_status === AccountStatus::Banned;
    }

    /**
     * Akun boleh memakai fitur utama (dashboard, proposal, dsb.) hanya bila
     * identitasnya terverifikasi DAN akunnya aktif. Admin selalu dikecualikan
     * dari fitur milik EO/Perusahaan.
     */
    public function canUseMainFeatures(): bool
    {
        return ! $this->isAdmin()
            && $this->hasActiveAccount()
            && $this->isVerifiedAccount();
    }

    /**
     * Akun boleh muncul di pencarian, rekomendasi, dan profil publik.
     */
    public function isVisibleAccount(): bool
    {
        return in_array($this->role, [UserRole::EventOrganizer, UserRole::Perusahaan], true)
            && $this->isVerifiedAccount()
            && $this->hasActiveAccount()
            && (bool) $this->isActive;
    }

    /**
     * Pemilik akun dan admin tetap boleh membuka profil non-visible
     * (mis. untuk meninjau status), tetapi pengguna lain tidak.
     */
    public function canBeViewedBy(?User $viewer): bool
    {
        if ($this->isVisibleAccount()) {
            return true;
        }

        if ($viewer === null) {
            return false;
        }

        return (int) $viewer->id === (int) $this->id || $viewer->isAdmin();
    }

    /**
     * Hanya akun terverifikasi + aktif + berperan publik yang terlihat.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query
            ->whereIn('role', [UserRole::EventOrganizer->value, UserRole::Perusahaan->value])
            ->where('verification_status', VerificationStatus::Verified->value)
            ->where('account_status', AccountStatus::Active->value)
            ->where('isActive', true);
    }

    /**
     * @return HasMany<AccountSanction, $this>
     */
    public function accountSanctions(): HasMany
    {
        return $this->hasMany(AccountSanction::class, 'user_id', 'id')->orderByDesc('id');
    }

    /**
     * @return HasMany<VerificationHistory, $this>
     */
    public function verificationHistories(): HasMany
    {
        return $this->hasMany(VerificationHistory::class, 'user_id', 'id')->orderByDesc('id');
    }

    /**
     * @return HasMany<IdentityNumber, $this>
     */
    public function identityNumbers(): HasMany
    {
        return $this->hasMany(IdentityNumber::class, 'user_id', 'id');
    }

    /**
     * @return HasMany<VerificationSubmission, $this>
     */
    public function verificationSubmissions(): HasMany
    {
        return $this->hasMany(VerificationSubmission::class, 'user_id', 'id')->orderByDesc('id');
    }

    public function latestVerificationSubmission(): ?VerificationSubmission
    {
        return $this->verificationSubmissions()->with('documents')->first();
    }

    /**
     * Relasi notifikasi (tabel notifications standar Laravel).
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable')->orderByDesc('created_at');
    }

    /**
     * Notifikasi yang belum dibaca.
     */
    public function unreadNotifications(): MorphMany
    {
        return $this->notifications()->whereNull('read_at');
    }
}
