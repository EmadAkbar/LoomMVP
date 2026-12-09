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
];
