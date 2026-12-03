<?php

namespace App\Models;

use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class CentralUser extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $connection = 'central';

    protected $table = 'users';

    protected $fillable = [
        'name',
        'email',
        'phone_number',
        'userRole',
        'two_factor_enabled',
        'two_factor_type',
        'two_factor_secret',
        'two_factor_otp',
        'two_factor_otp_expires_at',
        'two_factor_confirmed',
        'email_verified_at',
        'password',
        'remember_token',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        // Second factor material must never reach an API response.
        'two_factor_secret',
        'two_factor_otp',
        'two_factor_otp_expires_at',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_enabled' => 'boolean',
            'two_factor_confirmed' => 'boolean',
            'two_factor_otp_expires_at' => 'datetime',
        ];
    }

    public function tokens()
    {
        $relation = $this->morphMany(
            \App\Models\PersonalAccessToken::class,
            'tokenable'
        );

        $relation->getRelated()->setConnection('central');

        return $relation;
    }

    
    public function permissions()
    {
        return $this->belongsToMany(
            Permission::class,
            'user_permissions',
            'user_id',
            'permission_id'
        )
            ->withPivot('store_id')
            ->withTimestamps();
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'userRole', 'user_role_id');
    }

    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_user', 'user_id', 'store_id')
            ->withTimestamps();
    }

    public function hasPermission(string $name, ?int $storeId = null): bool
    {
        $storeId ??= function_exists('current_store_id') ? current_store_id() : null;

        return $storeId !== null && $this->permissions()
            ->where('permissions.name', $name)
            ->where('user_permissions.store_id', $storeId)
            ->exists();
    }

    public function hasAnyPermission(array $names, ?int $storeId = null): bool
    {
        $storeId ??= function_exists('current_store_id') ? current_store_id() : null;

        return $storeId !== null && $this->permissions()
            ->whereIn('permissions.name', $names)
            ->where('user_permissions.store_id', $storeId)
            ->exists();
    }

    /**
     * Whether this user owns the store (central stores.user_id).
     * $registryStoreId is central stores.id, never a legacy store ID.
     */
    public function ownsStore(?int $registryStoreId): bool
    {
        if (!$registryStoreId) {
            return false;
        }

        return Store::on('central')
            ->where('id', $registryStoreId)
            ->where('user_id', $this->id)
            ->exists();
    }

    /**
     * BigCommerce rule: the store owner implicitly has every permission.
     * Any other user needs at least one of $names assigned for this store.
     * $registryStoreId is central stores.id (the ID used by user_permissions).
     */
    public function canInStore(array $names, ?int $registryStoreId): bool
    {
        if (!$registryStoreId || (int) $this->userRole === 2) {
            return false;
        }

        if ($this->ownsStore($registryStoreId)) {
            return true;
        }

        return $this->permissions()
            ->whereIn('permissions.name', $names)
            ->where('user_permissions.store_id', $registryStoreId)
            ->exists();
    }

    /**
     * Permission ids in $permissionIds that this user may NOT grant in the
     * store: the owner may grant anything; anyone else only permissions they
     * hold there themselves (no privilege escalation through user management).
     *
     * @param  array<int|string>  $permissionIds
     * @return array<int>
     */
    public function ungrantablePermissionIds(array $permissionIds, ?int $registryStoreId): array
    {
        $requested = array_values(array_unique(array_map('intval', $permissionIds)));
        if ($requested === [] || $this->ownsStore($registryStoreId)) {
            return [];
        }

        $held = \Illuminate\Support\Facades\DB::connection('central')->table('user_permissions')
            ->where('user_id', $this->id)
            ->where('store_id', (int) $registryStoreId)
            ->pluck('permission_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_diff($requested, $held));
    }
}
