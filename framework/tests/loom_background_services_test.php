<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

function bgCheck(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (PHP_OS_FAMILY !== 'Windows' && !is_readable('/proc/stat')) {
    echo "loom_background_services_test: SKIP (no /proc)\n";
    exit(0);
}

$root = sys_get_temp_dir() . '/loom-bg-' . bin2hex(random_bytes(6));
mkdir($root . '/storage/run', 0700, true);
$config = new \Loom\Config($root);
$services = new \Loom\Process\BackgroundServices($config);
$statePath = $root . '/storage/run/dev-server.json';

// 无状态文件
bgCheck($services->status() === [], 'no state files');
$emptyStop = $services->stop();
bgCheck($emptyStop['stopped'] === [] && $emptyStop['refused'] === [], 'stop with no state');

/**
 * @return array{process: resource, pid: int, live: array{executable: string, started_ticks: int}, pipes: array<int, resource>}
 */
function spawnSleepChild(): array
{
    $pipes = [];
    $marker = 'loom-bg-' . bin2hex(random_bytes(4));
    $process = proc_open(
        [PHP_BINARY, '-r', 'sleep(300); // ' . $marker],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        is_string($GLOBALS['bgTestRoot'] ?? null) ? $GLOBALS['bgTestRoot'] : null,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start probe child');
    }
    $pid = (int)proc_get_status($process)['pid'];
    $live = null;
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $live = \Loom\Process\ProcessIdentity::probe($pid);
        if (is_array($live)) {
            break;
        }
        usleep(5000);
    }
    if (!is_array($live)) {
        proc_terminate($process);
        proc_close($process);
        throw new RuntimeException('Cannot probe child pid ' . $pid);
    }

    return ['process' => $process, 'pid' => $pid, 'live' => $live, 'pipes' => $pipes];
}

/**
 * @param array{process: resource, pipes: array<int, resource>} $child
 */
function stopChild(array $child): void
{
    if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
        proc_terminate($child['process']);
    }
    foreach ($child['pipes'] as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    if (is_resource($child['process'])) {
        proc_close($child['process']);
    }
}

$GLOBALS['bgTestRoot'] = $root;

// 匹配中的后台进程
$child = spawnSleepChild();
try {
    file_put_contents($statePath, json_encode([
        'pid' => $child['pid'],
        'executable' => $child['live']['executable'],
        'started' => \Loom\Process\ProcessIdentity::formatStartedTicks($child['live']['started_ticks']),
    ], JSON_THROW_ON_ERROR));
    $rows = $services->status();
    bgCheck(count($rows) === 1 && $rows[0]['state'] === 'running', 'matching live process');
} finally {
    stopChild($child);
}

// PID 仍存活但启动时间不匹配 → 拒绝 stop
$child = spawnSleepChild();
try {
    file_put_contents($statePath, json_encode([
        'pid' => $child['pid'],
        'executable' => $child['live']['executable'],
        'started' => '2000-01-01T00:00:00.0000000Z',
    ], JSON_THROW_ON_ERROR));
    bgCheck($services->status()[0]['state'] === 'reused', 'reused pid must not match');
    $refusedStop = $services->stop();
    bgCheck($refusedStop['refused'] !== [] && $refusedStop['stopped'] === [], 'stop refuses reused pid');
    bgCheck(is_file($statePath), 'state kept when stop refused');
} finally {
    stopChild($child);
}

// 已退出进程：立刻终止并记录，不等待 sleep 结束
$child = spawnSleepChild();
$deadPid = $child['pid'];
$deadLive = $child['live'];
stopChild($child);
bgCheck(\Loom\Process\ProcessIdentity::probe($deadPid) === null, 'probe sees exited pid');
file_put_contents($statePath, json_encode([
    'pid' => $deadPid,
    'executable' => $deadLive['executable'],
    'started' => \Loom\Process\ProcessIdentity::formatStartedTicks($deadLive['started_ticks']),
], JSON_THROW_ON_ERROR));
bgCheck($services->status()[0]['state'] === 'exited', 'recorded process exited');
$exitedStop = $services->stop();
bgCheck($exitedStop['stopped'] === [] && $exitedStop['refused'] === [], 'stop clears exited record');
bgCheck(!is_file($statePath), 'state removed after stop exited');

// stop 结束匹配中的进程
$child = spawnSleepChild();
try {
    file_put_contents($statePath, json_encode([
        'pid' => $child['pid'],
        'executable' => $child['live']['executable'],
        'started' => \Loom\Process\ProcessIdentity::formatStartedTicks($child['live']['started_ticks']),
    ], JSON_THROW_ON_ERROR));
    $killStop = $services->stop();
    bgCheck(count($killStop['stopped']) === 1 && $killStop['refused'] === [], 'stop kills matching process');
    stopChild($child);
} finally {
    if (is_file($statePath)) {
        unlink($statePath);
    }
}
bgCheck(!is_file($statePath), 'state removed after kill');

@rmdir($root . '/storage/run');
@rmdir($root . '/storage');
@rmdir($root);

echo "loom_background_services_test: OK\n";