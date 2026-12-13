<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'label', 'description'])]
class EmailDeliveryStatus extends Model
{
    public function deliveries(): HasMany
    {
        return $this->hasMany(InvitationEmailDelivery::class, 'status_id');
    }
}
