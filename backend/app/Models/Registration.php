<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'invitation_id',
    'registration_code',
    'full_name',
    'birth_date',
    'gender_option_id',
    'registered_at',
])]
class Registration extends Model
{
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'registered_at' => 'datetime',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    public function genderOption(): BelongsTo
    {
        return $this->belongsTo(GenderOption::class, 'gender_option_id');
    }

    public function designers(): BelongsToMany
    {
        return $this->belongsToMany(Designer::class, 'registration_designer')
            ->withPivot('created_at');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }
}
