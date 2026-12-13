<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'invitation_id',
    'status_id',
    'recipient_email_snapshot',
    'message_type',
    'deduplication_key',
    'attempt_count',
    'provider_message_id',
    'scheduled_at',
    'sent_at',
    'last_attempt_at',
    'last_error_code',
])]
class InvitationEmailDelivery extends Model
{
    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'attempt_count' => 'integer',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(EmailDeliveryStatus::class, 'status_id');
    }
}
