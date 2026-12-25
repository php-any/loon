<?php

declare(strict_types=1);

/**
 * 数据库连接，写法与 Laravel 的 config/database.php 相同，环境变量用 env() 读取。
 * default 是连接名，connections 里每一项是一个库。未声明连接的模型使用 default。
 * 当前驱动使用 MySQL。mysql 与 mariadb 都走 MySQL 协议；sqlite、pgsql、sqlsrv 会拒绝。
 *
 * 每项连接使用 host、port、database、username、password、unix_socket、charset。
 * collation、prefix、prefix_indexes、strict、engine、options 可以按 Laravel 原样保留，连接建立不使用表前缀。
 * 配置加载后会缓存，修改后重启相关服务和工作进程。
 *
 * 再加一个库时按同样的键追加，例如 connections.reporting，模型声明 protected static ?string $connection = 'reporting'。
 */
return [
    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    */
    'default' => env('DB_CONNECTION', 'mysql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    */
    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'loom'),
            'username' => env('DB_USERNAME', ''),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => [],
        ],
    ],
];