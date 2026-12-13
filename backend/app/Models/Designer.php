<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['name', 'normalized_name', 'slug', 'source_name', 'source_url', 'source_synced_at', 'is_active'])]
class Designer extends Model
{
    protected function casts(): array
    {
        return [
            'source_synced_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function registrations(): BelongsToMany
    {
        return $this->belongsToMany(Registration::class, 'registration_designer')
            ->withPivot('created_at');
    }
}
