<?php

return [
    'guard' => 'web',
    'middleware' => ['web'],
    'auth_middleware' => 'auth',
    'username' => 'email',
    'email' => 'email',
    'views' => false,
    'home' => '/',
    'lowercase_usernames' => false,
    'limiters' => [
        'login' => 'shade-login',
        'two-factor' => 'shade-two-factor',
    ],
    // Enrollment and route integration are not enabled by this configuration.
    'features' => [],
];
