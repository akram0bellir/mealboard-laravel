<?php

namespace App\Support;

/**
 * The User_Type roles (same rules as the PHP API's lib/auth.php).
 *
 *   employee / responsible / intern  the employee pages
 *   manager                          admin side, but not an admin
 *   admin / super_admin              the whole admin side
 *   door                             the desktop door app only
 */
class Roles
{
    /** The data has old spellings; anything unknown is an employee. */
    public static function normalize(?string $value): string
    {
        return match (strtolower(trim((string) $value))) {
            'responsible' => 'responsible',
            'intern' => 'intern',
            'manager', 'manger', 'meal_manager' => 'manager',
            'admin', 'admain' => 'admin',
            'super_admin', 'super admin', 'super_admain', 'superadmin' => 'super_admin',
            'door' => 'door',
            default => 'employee',
        };
    }

    public static function isDoor(?string $value): bool
    {
        return self::normalize($value) === 'door';
    }

    /** admin, super_admin and manager open the admin side. */
    public static function opensAdminSide(?string $value): bool
    {
        return in_array(self::normalize($value), ['admin', 'super_admin', 'manager'], true);
    }

    public static function isAdmin(?string $value): bool
    {
        return in_array(self::normalize($value), ['admin', 'super_admin'], true);
    }

    public static function isSuper(?string $value): bool
    {
        return self::normalize($value) === 'super_admin';
    }

    /** Roles only a super admin may give or take away. */
    public static function isProtected(?string $value): bool
    {
        return in_array(self::normalize($value), ['manager', 'admin', 'super_admin', 'door'], true);
    }

    /** Roles that an account may assign and accounts whose role may be managed. */
    public static function editableRoles(?string $value): array
    {
        return match (self::normalize($value)) {
            'super_admin' => ['employee', 'responsible', 'intern', 'manager', 'admin', 'super_admin', 'door'],
            'admin' => ['employee', 'responsible', 'intern', 'manager'],
            'manager' => ['employee', 'responsible', 'intern'],
            default => [],
        };
    }

    public static function canManage(?string $actorType, ?string $targetType): bool
    {
        $actor = self::normalize($actorType);
        $target = self::normalize($targetType);

        return match ($actor) {
            'super_admin' => true,
            'admin' => in_array($target, ['employee', 'responsible', 'intern', 'manager'], true),
            'manager' => in_array($target, ['employee', 'responsible', 'intern'], true),
            default => false,
        };
    }

    /**
     * The shared kitchen login: an ordinary employee account whose username is listed in
     * MEALBOARD_KITCHEN_USERNAMES (default "kitchen"). It only gets the kitchen counts.
     */
    public static function isKitchen(?string $username): bool
    {
        $names = array_filter(array_map(fn ($n) => mb_strtolower(trim($n)), explode(',', (string) config('mealboard.kitchen_usernames', 'kitchen'))));
        return $username !== null && $username !== '' && in_array(mb_strtolower(trim($username)), $names, true);
    }

    /** Where this account lands after signing in. */
    public static function home(?string $value): string
    {
        return self::opensAdminSide($value) ? '/admin' : '/week';
    }
}
