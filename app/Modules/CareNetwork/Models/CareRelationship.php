<?php

namespace App\Modules\CareNetwork\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class CareRelationship extends Model
{
    protected $fillable = [
        'patient_profile_id',
        'caregiver_user_id',
        'status',
        'activated_at',
        'terminated_at',
        'terminated_by_user_id',
        'source_invitation_id',
    ];

    protected function casts(): array
    {
        return [
            'activated_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime',
            'terminated_by_user_id' => 'integer',
        ];
    }

    public function permissionGroups(): HasMany
    {
        return $this->hasMany(CareRelationshipPermission::class);
    }
}
