<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['personal_profile_id', 'phone_number'])]
class ProfilePhoneNumber extends Model
{
    public function personalProfile(): BelongsTo
    {
        return $this->belongsTo(PersonalProfile::class);
    }
}
