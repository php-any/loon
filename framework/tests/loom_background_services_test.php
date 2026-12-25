<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

function bgCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (!\function_exists('Loom\\Native\\processProbe')) {
    echo "loom_background_services_test: SKIP (no Loom host)\n";
    exit(0);
}

$root = sys_get_temp_dir() . '/loom-bg-' . bin2hex(random_bytes(6));
mkdir($root . '/storage/run', 0700, true);
$config = new \Loom\Config($root);
$services = new \Loom\Process\BackgroundServices($config);

// 无状态文件
bgCheck($services->status() === [], 'no state files');
$result = $services->stop();
bgCheck($result['stopped'] === [] && $result['refused'] === [], 'stop with no state');

$sleepChild = [PHP_BINARY, '-r', 'sleep(60);'];
$pipes = [];
$process = proc_open($sleepChild, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
if (!is_resource($process)) {
    throw new RuntimeException('Cannot start probe child');
}
$status = proc_get_status($process);
$pid = (int)$status['pid'];
$liveJson = \Loom\Native\processProbe($pid);
$live = json_decode($liveJson, true);
bgCheck(is_array($live) && $live['executable'] !== '', 'probe live child');
$statePath = $root . '/storage/run/dev-server.json';
file_put_contents($statePath, json_encode([
    'pid' => $pid,
    'executable' => $live['executable'],
    'started' => $live['started'],
], JSON_THROW_ON_ERROR));

$rows = $services->status();
bgCheck(count($rows) === 1 && $rows[0]['state'] === 'running', 'matching live process');

$stale = [
    'pid' => $pid,
    'executable' => $live['executable'] . '.other',
    'started' => $live['started'],
];
file_put_contents($statePath, json_encode($stale, JSON_THROW_ON_ERROR));
$rows = $services->status();
bgCheck($rows[0]['state'] === 'reused', 'reused pid must not match');
$stopResult = $services->stop();
bgCheck($stopResult['refused'] !== [] && $stopResult['stopped'] === [], 'stop refuses reused pid');
bgCheck(is_file($statePath), 'state kept when stop refused');

while (proc_get_status($process)['running']) {
    usleep(10000);
}
foreach ($pipes as $pipe) {
    fclose($pipe);
}
proc_close($process);

file_put_contents($statePath, json_encode([
    'pid' => $pid,
    'executable' => $live['executable'],
    'started' => $live['started'],
], JSON_THROW_ON_ERROR));
$rows = $services->status();
bgCheck($rows[0]['state'] === 'exited', 'recorded process exited');
$stopResult = $services->stop();
bgCheck($stopResult['stopped'] === [] && $stopResult['refused'] === [], 'stop clears exited record');
bgCheck(!is_file($statePath), 'state removed after stop exited');

$process = proc_open($sleepChild, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
$status = proc_get_status($process);
$pid = (int)$status['pid'];
$live = json_decode(\Loom\Native\processProbe($pid), true);
file_put_contents($statePath, json_encode([
    'pid' => $pid,
    'executable' => $live['executable'],
    'started' => $live['started'],
], JSON_THROW_ON_ERROR));
$stopResult = $services->stop();
bgCheck(count($stopResult['stopped']) === 1 && $stopResult['refused'] === [], 'stop kills matching process');
foreach ($pipes as $pipe) {
    fclose($pipe);
}
while (proc_get_status($process)['running']) {
    usleep(50000);
}
proc_close($process);
bgCheck(!is_file($statePath), 'state removed after kill');

@rmdir($root . '/storage/run');
@rmdir($root . '/storage');
@rmdir($root);

echo "loom_background_services_test: OK\n";