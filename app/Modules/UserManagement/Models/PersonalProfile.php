<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'user_id',
    'full_name',
    'date_of_birth',
    'gender',
    'profile_completion_status',
    'address',
])]
class PersonalProfile extends Model
{
    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'role_selection_locked_at' => 'datetime',
        ];
    }

    public function phoneNumbers(): HasMany
    {
        return $this->hasMany(ProfilePhoneNumber::class);
    }

    public function roleSelections(): HasMany
    {
        return $this->hasMany(PersonalProfileRoleSelection::class);
    }

    public function patientProfile(): HasOne
    {
        return $this->hasOne(PatientProfile::class);
    }
}
