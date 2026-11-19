<?php

namespace App\Modules\CareNetwork\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CareInvitation extends Model
{
    protected $fillable = [
        'patient_profile_id',
        'inviter_user_id',
        'invitee_user_id',
        'request_direction',
        'status',
        'expires_at',
        'responded_at',
        'responded_by_user_id',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
        ];
    }

    public function permissionGroups(): HasMany
    {
        return $this->hasMany(CareInvitationPermission::class);
    }
}
