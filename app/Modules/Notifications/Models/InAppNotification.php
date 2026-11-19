<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Notifications\Domain\InAppNotificationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

final class InAppNotification extends Model
{
    protected $table = 'in_app_notifications';

    protected $fillable = ['recipient_account_id', 'type', 'event_key', 'payload', 'read_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'read_at' => 'immutable_datetime'];
    }

    public function getTitleAttribute(): string
    {
        return InAppNotificationType::from($this->type)->title();
    }

    public function getMessageAttribute(): string
    {
        return InAppNotificationType::from($this->type)->message();
    }

    public function getActionUrlAttribute(): ?string
    {
        $route = InAppNotificationType::from($this->type)->actionRoute();

        return $route !== null && Route::has($route) ? route($route) : null;
    }
}
