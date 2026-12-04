<?php

namespace App\Modules\Telegram\Models;

use Illuminate\Database\Eloquent\Model;

final class TelegramUpdateReceipt extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    protected $table = 'telegram_update_receipts';

    protected $primaryKey = 'update_id';

    public $incrementing = false;

    protected $keyType = 'int';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'claimed_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'response_sent_at' => 'immutable_datetime',
            'callback_acknowledged_at' => 'immutable_datetime',
        ];
    }
}
