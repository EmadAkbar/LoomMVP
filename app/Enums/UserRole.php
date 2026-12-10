<?php

namespace App\Enums;

/**
 * Roles managed through spatie/laravel-permission.
 *
 * super_admin: every permission (granted through Gate::before), can manage other admins.
 * admin:       admin console access; can manage members but not other admins.
 * member:      default role given to every self-registered account.
 */
enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case Admin = 'admin';
    case Member = 'member';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super admin',
            self::Admin => 'Admin',
            self::Member => 'Member',
        };
    }

    /** @return list<string> */
    public static function adminRoles(): array
    {
        return [self::SuperAdmin->value, self::Admin->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $role) => $role->value, self::cases());
    }
}
