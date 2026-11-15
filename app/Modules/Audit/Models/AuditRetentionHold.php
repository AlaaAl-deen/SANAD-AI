<?php

namespace App\Modules\Audit\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Current-state retention hold (U-38 Option A).
 *
 * One row per audit log. Re-holding after release overwrites the earlier
 * reason, operator, and timestamps. The row never modifies audit_logs.
 */
class AuditRetentionHold extends Model
{
    protected $table = 'audit_retention_holds';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'audit_log_id' => 'integer',
        'placed_by_user_id' => 'integer',
        'released_by_user_id' => 'integer',
        'placed_at' => 'datetime',
        'released_at' => 'datetime',
    ];

    public function auditLog(): BelongsTo
    {
        return $this->belongsTo(AuditLog::class, 'audit_log_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('released_at');
    }
}
