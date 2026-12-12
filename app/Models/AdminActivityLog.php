<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catatan aktivitas admin pada tabel bersama `admin_activity_logs`.
 *
 * Dipakai bersama oleh verifikasi (dokumen/nomor) dan moderasi laporan.
 * `metadata` tidak boleh memuat isi dokumen atau data pribadi.
 */
#[Fillable([
    'admin_user_id',
    'target_user_id',
    'verification_submission_id',
    'verification_document_id',
    'action',
    'metadata',
])]
class AdminActivityLog extends Model
{
    protected $table = 'admin_activity_logs';

    public const ACTION_REPORT_MARK_UNDER_REVIEW = 'report_mark_under_review';

    public const ACTION_REPORT_CLOSE_NO_ACTION = 'report_close_no_action';

    public const ACTION_REPORT_WARN = 'report_warn';

    public const ACTION_REPORT_SUSPEND = 'report_suspend';

    public const ACTION_REPORT_BAN = 'report_ban';

    public const ACTION_REPORT_LIFT_SANCTION = 'report_lift_sanction';

    public const ACTION_REPORT_REOPEN = 'report_reopen';

    public const ACTION_REPORT_VIEW_EVIDENCE = 'report_view_evidence';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_user_id', 'id')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id', 'id')->withTrashed();
    }
}
