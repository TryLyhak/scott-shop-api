<?php

namespace App\Models;

use App\Notifications\ResetPasswordLink;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements HasLocalePreference
{
    use HasApiTokens, HasFactory, Notifiable;

    // Columns we are allowed to fill with create() / update()
    protected $fillable = [
        'name',
        'email',
        'phone',
        'avatar',
        'language',
        'is_active',
        'password',
    ];

    // Columns that must never appear in JSON responses
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',  // hashes the password automatically
            'is_active' => 'boolean',
        ];
    }

    // A user can have many roles (uses the role_user table)
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    // A user can save many delivery addresses
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    // A user has at most one cart
    public function cart(): HasOne
    {
        return $this->hasOne(Cart::class);
    }

    // The customer's points account (created the first time it is needed)
    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class);
    }

    // All the orders this customer has placed
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    // Scope: real customers only. They hold the customer role and no other role,
    // so staff accounts can never be reached through the customer screens.
    public function scopeCustomers(Builder $query): Builder
    {
        return $query
            ->whereHas('roles', fn ($roles) => $roles->where('name', 'customer'))
            ->whereDoesntHave('roles', fn ($roles) => $roles->where('name', '!=', 'customer'));
    }

    // Scope: staff accounts. They hold at least one role other than the customer role.
    public function scopeStaff(Builder $query): Builder
    {
        return $query->whereHas('roles', fn ($roles) => $roles->where('name', '!=', 'customer'));
    }

    // Is this a staff account? (any role other than "customer", like scopeStaff above)
    public function isStaff(): bool
    {
        return $this->roles()->where('name', '!=', 'customer')->exists();
    }

    // The language for emails sent to this user (Laravel reads it through HasLocalePreference)
    public function preferredLocale(): string
    {
        return in_array($this->language, ['en', 'km'], true) ? $this->language : 'en';
    }

    // Laravel's password broker calls this with a fresh reset token:
    // send OUR email, whose link opens the Angular reset page
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordLink($token));
    }

    // Does this user have a role with this name? e.g. $user->hasRole('super_admin')
    public function hasRole(string $roleName): bool
    {
        return $this->roles()->where('name', $roleName)->exists();
    }

    // Does any of this user's roles give this permission?
    public function hasPermission(string $permissionName): bool
    {
        return $this->roles()
            ->whereHas('permissions', fn ($query) => $query->where('name', $permissionName))
            ->exists();
    }
}
