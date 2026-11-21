<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    // Columns we are allowed to fill with create() / update()
    protected $fillable = ['name', 'display_name', 'description'];

    // A role has many permissions (uses the permission_role table)
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    // A role has many users (uses the role_user table)
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }
}
