<?php

namespace App\Modules\MedicationAdherence\Models;

use Illuminate\Database\Eloquent\Model;

final class DoseReminder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'recipient_account_id' => 'integer',
        ];
    }
}
