<?php

namespace App\Modules\Audit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * Append-only audit record.
 *
 * Reads are allowed. Model-level updates and deletes are rejected; the
 * recorder writes through the query builder and the purge command deletes
 * through the query builder after explicit eligibility checks.
 */
class AuditLog extends Model
{
    protected $table = 'audit_logs';

    public $timestamps = false;

    protected $guarded = ['id', 'created_at'];

    protected $casts = [
        'actor_id' => 'integer',
        'metadata' => 'array',
        'occurred_at' => 'datetime',
        'retain_until' => 'datetime',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Audit log records are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new LogicException('Audit log records are append-only and cannot be deleted through the model.');
        });
    }

    public function retentionHold(): HasOne
    {
        return $this->hasOne(AuditRetentionHold::class, 'audit_log_id');
    }
}
