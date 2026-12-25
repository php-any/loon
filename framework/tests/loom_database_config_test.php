<?php

declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

class DatabaseNamedModel extends \Loom\Model
{
    protected static ?string $connection = 'reporting';

    public static function declaredConnection(): ?string
    {
        return static::$connection;
    }
}

class DatabaseDefaultModel extends \Loom\Model
{
    public static function declaredConnection(): ?string
    {
        return static::$connection;
    }
}

$config = new \Loom\Config(dirname(__DIR__, 2));
$database = new \Loom\Database($config);
$envKeys = ['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_CHARSET', 'DB_CONNECTION'];
$previous = [];
foreach ($envKeys as $key) {
    $previous[$key] = getenv($key);
}
try {
    foreach (['storage/database/test.db', ':memory:', 'pgsql:host=localhost;dbname=test'] as $dsn) {
        $rejected = false;
        try {
            $database->open($dsn);
        } catch (InvalidArgumentException $error) {
            $rejected = str_contains($error->getMessage(), 'MySQL DSN');
        }
        if (!$rejected) {
            throw new RuntimeException('Database must reject non-MySQL DSNs before connecting');
        }
    }
    putenv('DB_HOST=127.0.0.1');
    putenv('DB_PORT=13306');
    putenv('DB_DATABASE=test');
    putenv('DB_CHARSET=utf8mb4');
    $config = new \Loom\Config(dirname(__DIR__, 2));
    $mysql = $config->get('database.connections.mysql');
    $loaded = new \Loom\Database($config);
    $expectedPdo = 'mysql:host=127.0.0.1;port=13306;dbname=test;charset=utf8mb4';
    if (($mysql['host'] ?? '') !== '127.0.0.1' || ($mysql['database'] ?? '') !== 'test' || $loaded->pdoDsn() !== $expectedPdo) {
        throw new RuntimeException('MySQL connection fields must be preserved without filesystem path resolution');
    }
    putenv('DB_DATABASE=changed');
    if ($config->get('database.connections.mysql.database') !== 'test' || $loaded->pdoDsn() !== $expectedPdo) {
        throw new RuntimeException('Environment values must be cached with PHP configuration');
    }
    $fresh = new \Loom\Config(dirname(__DIR__, 2));
    $changed = $fresh->get('database.connections.mysql');
    $changedPdo = 'mysql:host=127.0.0.1;port=13306;dbname=changed;charset=utf8mb4';
    if (($changed['database'] ?? '') !== 'changed' || (new \Loom\Database($fresh))->pdoDsn() !== $changedPdo) {
        throw new RuntimeException('A new configuration must load the current environment');
    }
    $expectedDefault = getenv('DB_CONNECTION');
    if ($expectedDefault === false || $expectedDefault === '') {
        $expectedDefault = 'mysql';
    }
    if ($fresh->get('database.default') !== $expectedDefault) {
        throw new RuntimeException('Default connection name must follow DB_CONNECTION');
    }
    if ($fresh->get('database.connections.' . $fresh->get('database.default') . '.database') !== 'changed') {
        throw new RuntimeException('Default connection must follow DB_DATABASE');
    }
    $root = sys_get_temp_dir() . '/loom-database-' . bin2hex(random_bytes(6));
    $fieldsRoot = sys_get_temp_dir() . '/loom-database-legacy-' . bin2hex(random_bytes(6));
    $previousUser = getenv('DB_USERNAME');
    $previousPassword = getenv('DB_PASSWORD');
    try {
        mkdir($root . '/config', 0777, true);
        file_put_contents($root . '/config/database.php', <<<'PHP'
<?php
return [
    'default' => 'mysql',
    'connections' => [
        'mysql' => [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '3306',
            'database' => 'primary',
            'username' => 'primary-user',
            'password' => 'primary-secret',
            'charset' => 'utf8mb4',
        ],
        'reporting' => [
            'driver' => 'mysql',
            'host' => '10.0.0.8',
            'port' => '3307',
            'database' => 'reports',
            'username' => 'report-user',
            'password' => 'report-secret',
            'charset' => 'utf8mb4',
        ],
        'socketed' => [
            'driver' => 'mysql',
            'unix_socket' => '/tmp/mysql.sock',
            'database' => 'sockdb',
            'username' => 'sock-user',
            'password' => 'sock-secret',
        ],
        'broken' => [
            'driver' => 'mysql',
            'unix_socket' => '/tmp/../mysql.sock',
            'database' => 'sockdb',
        ],
        'postgres' => [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'database' => 'reports',
        ],
        'analytics' => [
            'driver' => 'mysql',
            'host' => '10.1.0.9',
            'port' => '3308',
            'database' => 'analytics',
            'username' => 'analytics-user',
            'password' => 'analytics-secret',
            'charset' => 'utf8mb4',
        ],
    ],
];
PHP);
        $many = new \Loom\Database(new \Loom\Config($root));
        if ($many->name() !== 'mysql' || $many->connection() !== $many || $many->connection('mysql') !== $many) {
            throw new RuntimeException('The default connection must be stable on the scoped database');
        }
        $reports = $many->connection('reporting');
        if ($reports === $many || $reports->name() !== 'reporting' || $many->connection('reporting') !== $reports) {
            throw new RuntimeException('A named connection must stay unique inside the scope');
        }
        if ($reports->connection() !== $many || $reports->connection('mysql') !== $many) {
            throw new RuntimeException('Omitting the name must return the default connection');
        }
        $primary = $many->driverDsn();
        $reportDriver = $reports->driverDsn();
        if ($primary === $reportDriver || !str_contains($primary, 'primary-user:') || !str_contains($primary, '@tcp(127.0.0.1:3306)/primary')) {
            throw new RuntimeException('Host settings must select the named MySQL database');
        }
        if (!str_contains($reportDriver, 'report-user:') || !str_contains($reportDriver, '@tcp(10.0.0.8:3307)/reports')) {
            throw new RuntimeException('Host settings must select the named MySQL database');
        }
        if (!str_contains($many->connection('socketed')->driverDsn(), '@unix(/tmp/mysql.sock)/sockdb')) {
            throw new RuntimeException('unix_socket must select that MySQL database');
        }
        $analytics = $many->connection('analytics')->driverDsn();
        if (!str_contains($analytics, 'analytics-user:') || !str_contains($analytics, '@tcp(10.1.0.9:3308)/analytics')) {
            throw new RuntimeException('Separate connection fields must select host, database, and username');
        }
        foreach (['missing' => 'Unknown database connection', 'postgres' => 'MySQL connection', 'broken' => 'MySQL DSN'] as $name => $message) {
            $rejected = false;
            try {
                $many->connection($name)->driverDsn();
            } catch (InvalidArgumentException $error) {
                $rejected = str_contains($error->getMessage(), $message);
            }
            if (!$rejected) {
                throw new RuntimeException('Connection ' . $name . ' must be rejected');
            }
        }
        mkdir($fieldsRoot . '/config', 0777, true);
        file_put_contents($fieldsRoot . '/config/database.php', '<?php return ["default" => "mysql", "connections" => ["mysql" => ["driver" => "mysql", "host" => "127.0.0.1", "port" => "3306", "database" => "legacy", "charset" => "utf8mb4"]]];');
        putenv('DB_USERNAME=legacy-user');
        putenv('DB_PASSWORD=legacy-secret');
        $legacy = new \Loom\Database(new \Loom\Config($fieldsRoot));
        $legacyDriver = $legacy->driverDsn();
        if ($legacy->name() !== 'mysql' || !str_contains($legacyDriver, 'legacy-user:') || !str_contains($legacyDriver, '@tcp(127.0.0.1:3306)/legacy')) {
            throw new RuntimeException('Field-only configuration must remain the default MySQL connection');
        }
        if (DatabaseNamedModel::declaredConnection() !== 'reporting' || DatabaseDefaultModel::declaredConnection() !== null) {
            throw new RuntimeException('A model must keep its declared connection name');
        }
    } finally {
        putenv($previousUser === false ? 'DB_USERNAME' : 'DB_USERNAME=' . $previousUser);
        putenv($previousPassword === false ? 'DB_PASSWORD' : 'DB_PASSWORD=' . $previousPassword);
        foreach ([$root, $fieldsRoot] as $directory) {
            if (!is_dir($directory . '/config')) {
                continue;
            }
            foreach (glob($directory . '/config/*') as $file) {
                unlink($file);
            }
            rmdir($directory . '/config');
            rmdir($directory);
        }
    }
} finally {
    foreach ($envKeys as $key) {
        $value = $previous[$key];
        putenv($value === false ? $key : $key . '=' . $value);
    }
}
echo "loom_database_config_test: OK\n";