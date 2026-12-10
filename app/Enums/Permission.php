<?php

namespace App\Enums;

/**
 * Permission names stored in spatie's permissions table.
 * Keep RolesAndPermissionsSeeder in sync when adding cases.
 */
enum Permission: string
{
    case AdminAccess = 'admin.access';
    case UsersView = 'users.view';
    case UsersCreate = 'users.create';
    case UsersUpdate = 'users.update';
    case UsersSuspend = 'users.suspend';
    case UsersDelete = 'users.delete';
    case UsersResetPassword = 'users.reset-password';
    case UsersAssignRole = 'users.assign-role';
    case UsersVerifyEmail = 'users.verify-email'; // super_admin only
    case VideosView = 'videos.view';
    case VideosDelete = 'videos.delete';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }

    /**
     * Permissions given to the "admin" role. super_admin bypasses checks entirely.
     *
     * @return list<string>
     */
    public static function forAdmin(): array
    {
        return [
            self::AdminAccess->value,
            self::UsersView->value,
            self::UsersCreate->value,
            self::UsersUpdate->value,
            self::UsersSuspend->value,
            self::UsersResetPassword->value,
            self::VideosView->value,
            self::VideosDelete->value,
        ];
    }
}
