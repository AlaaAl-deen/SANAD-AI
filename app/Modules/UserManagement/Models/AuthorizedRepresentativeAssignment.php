<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Model;

final class AuthorizedRepresentativeAssignment extends Model
{
    protected $fillable = [
        'patient_profile_id',
        'representative_user_id',
        'assigned_by_user_id',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return ['assigned_at' => 'immutable_datetime'];
    }
}
