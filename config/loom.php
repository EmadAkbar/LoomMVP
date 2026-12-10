<?php

$adminEmails = array_values(array_filter(array_map(
    static fn (string $email) => trim($email),
    explode(',', (string) env('LOOM_ADMIN_EMAILS', env('ADMIN_EMAIL', '')))
)));

return [
    'notifications' => [
        'admin_emails' => $adminEmails,
    ],

    // Page on the SPA (FRONTEND_URL) that the password reset email links to.
    // It receives ?token=...&email=... and posts them to /api/v1/auth/reset-password.
    'password_reset_path' => env('FRONTEND_RESET_PASSWORD_PATH', '/reset-password'),

    // The main super admin account. SuperAdminSeeder creates it (or promotes it,
    // if it already exists). Add more with: php artisan admin:make-super "a@x.com,b@y.com"
    // The password is only used when the account is first created.
    'super_admin' => [
        'email' => env('SUPER_ADMIN_EMAIL'),
        'name' => env('SUPER_ADMIN_NAME', 'Super Admin'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],
];
