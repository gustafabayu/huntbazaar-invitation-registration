<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'label', 'description', 'is_terminal', 'display_order'])]
class InvitationStatus extends Model
{
    protected function casts(): array
    {
        return [
            'is_terminal' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class, 'status_id');
    }
}
