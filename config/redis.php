<?php

declare(strict_types=1);

/**
 * Redis 命名连接。每项使用 host、port、username、password、database（库索引）、tls 与 prefix。
 */
return [
    'default' => env('REDIS_CONNECTION', 'default'),
    'connections' => [
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => env('REDIS_PORT', '6379'),
            'username' => env('REDIS_USERNAME', ''),
            'password' => env('REDIS_PASSWORD', ''),
            'database' => env('REDIS_DB', '0'),
            'tls' => env_bool('REDIS_TLS', false),
            'prefix' => env('REDIS_PREFIX', 'loom:'),
        ],
    ],
];