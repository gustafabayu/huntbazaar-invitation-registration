<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'registration_id',
    'status_id',
    'channel',
    'template_key',
    'recipient_email_snapshot',
    'deduplication_key',
    'scheduled_at',
    'sent_at',
    'attempt_count',
    'provider_message_id',
    'last_error_code',
])]
class Notification extends Model
{
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'attempt_count' => 'integer',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(NotificationStatus::class, 'status_id');
    }
}
