<?php

namespace App\Modules\MedicationAdherence\Models;

use Illuminate\Database\Eloquent\Model;

final class DoseAdherenceEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['recorded_at' => 'immutable_datetime', 'actual_intake_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static fn () => throw new \LogicException('Adherence events are append-only.'));
        self::deleting(static fn () => throw new \LogicException('Adherence events are append-only.'));
    }
}
