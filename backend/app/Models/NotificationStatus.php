<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'label', 'description'])]
class NotificationStatus extends Model
{
    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class, 'status_id');
    }
}
