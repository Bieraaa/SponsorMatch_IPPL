<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'admin_user_id',
    'target_user_id',
    'verification_submission_id',
    'verification_document_id',
    'action',
    'metadata',
])]
class VerificationAccessLog extends Model
{
    protected $table = 'admin_activity_logs';

    public const ACTION_VIEW_DOCUMENT = 'view_document';

    public const ACTION_REVEAL_NUMBER = 'reveal_number';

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
        return $this->belongsTo(User::class, 'admin_user_id', 'id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function targetUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id', 'id');
    }
}
