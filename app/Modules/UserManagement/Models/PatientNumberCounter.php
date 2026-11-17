<?php

namespace App\Modules\UserManagement\Models;

use Illuminate\Database\Eloquent\Model;

class PatientNumberCounter extends Model
{
    protected $table = 'patient_number_counters';

    protected $fillable = [
        'sequence_name',
        'last_issued_number',
    ];

    protected function casts(): array
    {
        return [
            'last_issued_number' => 'integer',
        ];
    }
}
