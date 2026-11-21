<?php

namespace App\Modules\HealthData\Models;

use Illuminate\Database\Eloquent\Model;

final class HealthReadingCorrection extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['previous_values' => 'array', 'corrected_values' => 'array', 'corrected_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static fn () => throw new \LogicException('Correction history is append-only.'));
        self::deleting(static fn () => throw new \LogicException('Correction history is append-only.'));
    }
}
