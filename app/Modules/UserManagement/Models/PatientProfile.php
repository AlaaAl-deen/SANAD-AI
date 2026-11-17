<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PatientProfile extends Model
{
    protected $fillable = [
        'personal_profile_id',
        'patient_number',
        'created_by_user_id',
    ];

    public function personalProfile(): BelongsTo
    {
        return $this->belongsTo(PersonalProfile::class);
    }
}
