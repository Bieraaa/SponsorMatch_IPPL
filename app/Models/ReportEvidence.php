<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bukti laporan akun (`report_evidences`).
 *
 * File disimpan di disk privat. Akses hanya untuk pengunggah dan admin
 * lewat route ber-Policy dengan header `no-store` dan `nosniff`.
 *
 * @property int $id
 * @property int $report_id
 * @property int $uploaded_by
 * @property string $file_path
 * @property string $original_name
 * @property string $mime_type
 * @property int $file_size
 */
#[Fillable([
    'report_id',
    'uploaded_by',
    'file_path',
    'original_name',
    'mime_type',
    'file_size',
])]
class ReportEvidence extends Model
{
    protected $table = 'report_evidences';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Report, $this>
     */
    public function report(): BelongsTo
    {
        return $this->belongsTo(Report::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by', 'id')->withTrashed();
    }
}
