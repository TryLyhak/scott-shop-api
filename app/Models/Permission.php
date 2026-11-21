<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = ['name', 'display_name', 'group'];

    // A permission can belong to many roles (uses the permission_role table)
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }
}
