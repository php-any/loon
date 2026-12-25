<?php

declare(strict_types=1);

namespace Loom\Process;

/**
 * 读取 dev-server / dev-stack 状态文件，核对后台进程身份，并执行 status / stop。
 *
 * 状态文件由 scripts/dev-server.ps1 与 scripts/dev-stack.ps1 写入；前台 serve 不会创建它们。
 */
final class BackgroundServices
{
    private const DOTNET_EPOCH_TICKS = 621355968000000000;

    public function __construct(private \Loom\Config $config)
    {
    }

    /**
     * @return list<array{name: string, pid: int, executable: string, started: string, state: string}>
     */
    public function status(): array
    {
        $entries = $this->loadEntries();
        if ($entries === []) {
            return [];
        }
        return array_map(function (array $entry): array {
            $entry['state'] = $this->classify($entry)['state'];

            return $entry;
        }, $entries);
    }

    /**
     * @return array{stopped: list<array{name: string, pid: int}>, refused: list<array{name: string, pid: int, reason: string}>}
     */
    public function stop(): array
    {
        $entries = $this->loadEntries();
        if ($entries === []) {
            return ['stopped' => [], 'refused' => []];
        }
        $stopped = [];
        $refused = [];
        $toKill = [];
        foreach ($entries as $entry) {
            $class = $this->classify($entry);
            if ($class['state'] === 'exited') {
                continue;
            }
            if ($class['state'] === 'reused') {
                $refused[] = ['name' => $entry['name'], 'pid' => $entry['pid'], 'reason' => 'PID 已被其他进程占用，拒绝停止'];
                continue;
            }
            $toKill[] = $entry;
        }
        if ($refused !== []) {
            return ['stopped' => [], 'refused' => $refused];
        }
        foreach ($toKill as $entry) {
            $this->killPid($entry['pid']);
            $stopped[] = ['name' => $entry['name'], 'pid' => $entry['pid']];
        }
        if ($this->stackPath() !== null) {
            $this->removeFile($this->stackPath());
        }
        if ($this->serverPath() !== null) {
            $this->removeFile($this->serverPath());
        }

        return ['stopped' => $stopped, 'refused' => []];
    }

    public function hasState(): bool
    {
        return $this->loadEntries() !== [];
    }

    /**
     * @return list<array{name: string, pid: int, executable: string, started: string}>
     */
    private function loadEntries(): array
    {
        $entries = [];
        $serverPath = $this->serverPath();
        if ($serverPath !== null && is_file($serverPath)) {
            $decoded = $this->readJson($serverPath);
            if (is_array($decoded) && isset($decoded['pid'])) {
                $entries[] = $this->normalizeEntry('http', $decoded);
            }
        }
        $stackPath = $this->stackPath();
        if ($stackPath !== null && is_file($stackPath)) {
            $decoded = $this->readJson($stackPath);
            if (is_array($decoded)) {
                foreach ($decoded as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $entries[] = $this->normalizeEntry((string)($row['name'] ?? 'unknown'), $row);
                }
            }
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{name: string, pid: int, executable: string, started: string}
     */
    private function normalizeEntry(string $name, array $row): array
    {
        return [
            'name' => $name,
            'pid' => (int)$row['pid'],
            'executable' => (string)$row['executable'],
            'started' => (string)$row['started'],
        ];
    }

    /**
     * @param array{name: string, pid: int, executable: string, started: string} $entry
     * @return array{state: string}
     */
    private function classify(array $entry): array
    {
        $live = $this->probe($entry['pid']);
        if ($live === null) {
            return ['state' => 'exited'];
        }
        if (!$this->executableMatches($entry['executable'], $live['executable']) || !$this->startedMatches($entry['started'], $live)) {
            return ['state' => 'reused'];
        }

        return ['state' => 'running'];
    }

    /**
     * @return ?array{executable: string, started: string, started_ticks: int}
     */
    private function probe(int $pid): ?array
    {
        if (!\function_exists('Loom\\Native\\processProbe')) {
            throw new \RuntimeException('当前宿主未提供进程探测能力');
        }
        $json = \Loom\Native\processProbe($pid);
        if ($json === 'null') {
            return null;
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return null;
        }

        return [
            'executable' => (string)($decoded['executable'] ?? ''),
            'started' => (string)($decoded['started'] ?? ''),
            'started_ticks' => (int)($decoded['started_ticks'] ?? 0),
        ];
    }

    private function killPid(int $pid): void
    {
        if (!\function_exists('Loom\\Native\\processKill')) {
            throw new \RuntimeException('当前宿主未提供进程终止能力');
        }
        \Loom\Native\processKill($pid);
    }

    private function executableMatches(string $recorded, string $live): bool
    {
        $recorded = $this->normalizePath($recorded);
        $live = $this->normalizePath($live);
        if (PHP_OS_FAMILY === 'Windows') {
            return strcasecmp($recorded, $live) === 0;
        }

        return $recorded === $live;
    }

  /**
   * @param array{executable: string, started: string, started_ticks: int} $live
   */
    private function startedMatches(string $recordStarted, array $live): bool
    {
        $recordTicks = $this->startedToTicks($recordStarted);
        if ($live['started_ticks'] > 0 && $recordTicks > 0) {
            return $recordTicks === $live['started_ticks'];
        }
        $recordTime = $this->parseStarted($recordStarted);
        $liveTime = $this->parseStarted($live['started']);
        if ($recordTime === null || $liveTime === null) {
            return false;
        }

        return abs($recordTime - $liveTime) < 0.002;
    }

    private function startedToTicks(string $started): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})\.(\d{1,7})Z$/', $started, $matches)) {
            return 0;
        }
        $fraction = str_pad($matches[7], 7, '0', STR_PAD_RIGHT);
        try {
            $date = new \DateTimeImmutable(sprintf(
                '%s-%s-%sT%s:%s:%sZ',
                $matches[1],
                $matches[2],
                $matches[3],
                $matches[4],
                $matches[5],
                $matches[6],
            ));
        } catch (\Exception) {
            return 0;
        }

        return $date->getTimestamp() * 10000000 + (int)$fraction + self::DOTNET_EPOCH_TICKS;
    }

    private function parseStarted(string $started): ?float
    {
        try {
            $date = new \DateTimeImmutable($started);
        } catch (\Exception) {
            return null;
        }

        return (float)$date->format('U.u');
    }

    private function normalizePath(string $path): string
    {
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $resolved = realpath($path);

        return $resolved !== false ? $resolved : $path;
    }

    private function serverPath(): ?string
    {
        return $this->config->root() . '/storage/run/dev-server.json';
    }

    private function stackPath(): ?string
    {
        return $this->config->root() . '/storage/run/dev-stack.json';
    }

    /**
     * @return mixed
     */
    private function readJson(string $path): mixed
    {
        $raw = file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }

        return json_decode($raw, true);
    }

    private function removeFile(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }
}