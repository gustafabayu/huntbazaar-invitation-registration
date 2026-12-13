<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'email',
    'email_normalized',
    'status_id',
    'invited_by_user_id',
    'first_sent_at',
    'last_sent_at',
    'first_accessed_at',
    'registered_at',
    'expired_at',
    'revoked_at',
])]
class Invitation extends Model
{
    protected function casts(): array
    {
        return [
            'first_sent_at' => 'datetime',
            'last_sent_at' => 'datetime',
            'first_accessed_at' => 'datetime',
            'registered_at' => 'datetime',
            'expired_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(InvitationStatus::class, 'status_id');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(InvitationToken::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(InvitationEmailDelivery::class);
    }

    public function registration(): HasOne
    {
        return $this->hasOne(Registration::class);
    }
}
