<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaregiverProfile extends Model
{
    protected $fillable = [
        'personal_profile_id',
    ];

    public function personalProfile(): BelongsTo
    {
        return $this->belongsTo(PersonalProfile::class);
    }
}
