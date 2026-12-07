<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// A customer's points account.
// IMPORTANT: "balance" is not fillable on purpose. Only LoyaltyService changes it,
// and always together with a LoyaltyTransaction row.
class LoyaltyAccount extends Model
{
    protected $fillable = ['user_id'];

    protected function casts(): array
    {
        return [
            'balance' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // The history, newest first
    public function transactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class, 'account_id')->orderByDesc('id');
    }
}
