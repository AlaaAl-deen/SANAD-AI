<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;

class PendingRegistration extends Model
{
    protected $fillable = [
        'email', 'token_hash', 'token_expires_at', 'registration_expires_at',
        'resend_count', 'last_sent_at', 'verified_at',
    ];

    protected function casts(): array
    {
        return [
            'token_expires_at' => 'datetime',
            'registration_expires_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }
}
