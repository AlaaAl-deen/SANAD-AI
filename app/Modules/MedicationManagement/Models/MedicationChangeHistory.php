<?php

namespace App\Modules\MedicationManagement\Models;

use Illuminate\Database\Eloquent\Model;

final class MedicationChangeHistory extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['previous_values' => 'array', 'new_values' => 'array', 'created_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static fn () => throw new \LogicException('Medication change history is append-only.'));
        self::deleting(static fn () => throw new \LogicException('Medication change history is append-only.'));
    }
}
