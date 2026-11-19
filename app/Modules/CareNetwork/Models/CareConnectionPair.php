<?php

namespace App\Modules\CareNetwork\Models;

use Illuminate\Database\Eloquent\Model;

final class CareConnectionPair extends Model
{
    protected $fillable = [
        'patient_profile_id',
        'caregiver_user_id',
        'pending_request_direction',
        'pending_request_id',
        'pending_expires_at',
    ];

    protected function casts(): array
    {
        return ['pending_expires_at' => 'immutable_datetime'];
    }
}
