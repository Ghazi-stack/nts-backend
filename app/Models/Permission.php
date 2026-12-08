<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{

    protected $connection = 'central';

    protected $fillable = [
        'group',
        'name',
        'label',
        'slug',
        'sort_order',
    ];

    /**
     * BigCommerce user roles. A role is a preset: picking it ticks the
     * permission groups below. "custom" means the permissions are chosen
     * one by one. Only permissions are stored; the role is worked out from them.
     */
    public const ROLE_GROUPS = [
        'sales_staff'         => ['sales_staff'],
        'sales_manager'       => ['sales_staff', 'sales_manager'],
        'store_administrator' => ['sales_staff', 'sales_manager', 'system_admin'],
    ];

    public const ROLES = ['sales_staff', 'sales_manager', 'store_administrator', 'custom'];

    /** Permission IDs of a preset role, or null for "custom". */
    public static function idsForRole(?string $role): ?array
    {
        if (!$role || !isset(self::ROLE_GROUPS[$role])) {
            return null;
        }

        return static::whereIn('group', self::ROLE_GROUPS[$role])
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Role slug => userRole number (roles table, user_role_id). */
    public const ROLE_NUMBERS = [
        'store_owner'         => 1,
        'sales_staff'         => 3,
        'sales_manager'       => 4,
        'store_administrator' => 5,
        'custom'              => 6,
    ];

    /** userRole number of a role slug, or null when unknown. */
    public static function roleNumber(?string $role): ?int
    {
        return self::ROLE_NUMBERS[$role] ?? null;
    }

    /** The preset role that exactly matches these permission IDs, else "custom". */
    public static function roleForIds(array $ids): string
    {
        $ids = array_map('intval', $ids);
        sort($ids);

        foreach (array_keys(self::ROLE_GROUPS) as $role) {
            if ($ids === self::idsForRole($role)) {
                return $role;
            }
        }

        return 'custom';
    }

    /** Every permission, grouped the same way as the permission API responses. */
    public static function allGrouped()
    {
        return static::orderBy('group')
            ->orderBy('sort_order')
            ->get()
            ->groupBy('group')
            ->map(fn ($items, $group) => [
                'group' => $group,
                'permissions' => $items->map(fn ($p) => [
                    'id'    => $p->id,
                    'name'  => $p->name,
                    'label' => $p->label,
                    'slug'  => $p->slug,
                ])->values(),
            ])->values();
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            CentralUser::class,
            'user_permissions',
            'permission_id',
            'user_id'
        )
            ->withPivot('store_id')
            ->withTimestamps();
    }
}
