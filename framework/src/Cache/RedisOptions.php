<?php

declare(strict_types=1);

namespace Loom;

/**
 * Redis 命名连接选项，对应 config/redis.php。
 */
final class RedisOptions
{
    public string $default = 'default';

    /**
     * @var array<string, array{host?: string, port?: int|string, username?: string, password?: string, database?: int|string, tls?: bool|string, prefix?: string}>
     */
    public array $connections = [
        'default' => [
            'host' => '127.0.0.1',
            'port' => '6379',
            'username' => '',
            'password' => '',
            'database' => '0',
            'tls' => false,
            'prefix' => 'loom:',
        ],
    ];

    /**
     * @return array{url: string, prefix: string}
     */
    public function resolve(string $name): array
    {
        $config = $this->connections[$name] ?? null;
        if (!is_array($config)) {
            throw new \LogicException('Unknown Redis connection: ' . $name);
        }
        $prefix = (string)($config['prefix'] ?? '');
        if ($prefix === '') {
            $envPrefix = getenv('REDIS_PREFIX');
            $prefix = ($envPrefix === false || $envPrefix === '') ? 'loom:' : $envPrefix;
        }
        return ['url' => self::buildUrl($config), 'prefix' => $prefix];
    }

    public static function fromEnvironment(): self
    {
        $options = new self();
        $envPrefix = getenv('REDIS_PREFIX');
        $options->connections['default'] = [
            'host' => getenv('REDIS_HOST') ?: '127.0.0.1',
            'port' => getenv('REDIS_PORT') ?: '6379',
            'username' => getenv('REDIS_USERNAME') ?: '',
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => getenv('REDIS_DB') ?: '0',
            'tls' => self::envTls('REDIS_TLS'),
            'prefix' => ($envPrefix === false || $envPrefix === '') ? 'loom:' : $envPrefix,
        ];
        return $options;
    }

    /**
     * @param array{host?: string, port?: int|string, username?: string, password?: string, database?: int|string, tls?: bool|string} $config
     */
    public static function buildUrl(array $config): string
    {
        $tls = $config['tls'] ?? false;
        if (is_string($tls)) {
            $tls = in_array(strtolower($tls), ['1', 'true', 'yes', 'on'], true);
        }
        $scheme = $tls ? 'rediss' : 'redis';
        $host = (string)($config['host'] ?? '127.0.0.1');
        $port = (string)($config['port'] ?? '6379');
        $database = (string)($config['database'] ?? '0');
        $user = (string)($config['username'] ?? '');
        $pass = (string)($config['password'] ?? '');
        $auth = '';
        if ($user !== '' && $pass !== '') {
            $auth = rawurlencode($user) . ':' . rawurlencode($pass) . '@';
        } elseif ($user !== '') {
            $auth = rawurlencode($user) . '@';
        } elseif ($pass !== '') {
            $auth = ':' . rawurlencode($pass) . '@';
        }
        return $scheme . '://' . $auth . $host . ':' . $port . '/' . $database;
    }

    private static function envTls(string $name): bool
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            return false;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }
}