<?php

return [
    'master_seed' => [
        'enabled' => env('GESKITINFO_SEED_MASTER_ENABLED', false),
        'name' => env('GESKITINFO_MASTER_NAME'),
        'email' => env('GESKITINFO_MASTER_EMAIL'),
        'password' => env('GESKITINFO_MASTER_PASSWORD'),
    ],
];
