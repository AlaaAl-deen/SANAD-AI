<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'personal_profile_id',
    'role',
])]
class PersonalProfileRoleSelection extends Model
{
    public $timestamps = false;

    public function personalProfile(): BelongsTo
    {
        return $this->belongsTo(PersonalProfile::class);
    }
}
