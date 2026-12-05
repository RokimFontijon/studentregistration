<?php

return [
    // Default document deadline, used only the first time the settings row is created (YYYY-MM-DD).
    'deadline' => env('ENROLLMENT_DEADLINE', '2026-11-30'),

    // First registrar account, created by `php artisan db:seed`.
    'registrar' => [
        'email' => env('REGISTRAR_EMAIL', 'registrar@pup.local'),
        'password' => env('REGISTRAR_PASSWORD'),
        'name' => env('REGISTRAR_NAME', 'Registrar'),
    ],

    'max_file_kb' => 5120,
];
