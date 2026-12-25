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
            if (ProcessIdentity::exists($entry['pid'])) {
                return ['state' => 'reused'];
            }

            return ['state' => 'exited'];
        }
        if (!$this->executableMatches($entry['executable'], $live['executable']) || !$this->startedMatches($entry['started'], $live)) {
            return ['state' => 'reused'];
        }

        return ['state' => 'running'];
    }

    /**
     * @return ?array{executable: string, started_ticks: int}
     */
    private function probe(int $pid): ?array
    {
        return ProcessIdentity::probe($pid);
    }

    private function killPid(int $pid): void
    {
        ProcessIdentity::kill($pid);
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
     * @param array{executable: string, started_ticks: int} $live
     */
    private function startedMatches(string $recordStarted, array $live): bool
    {
        $recordTicks = ProcessIdentity::startedToTicks($recordStarted);
        if ($live['started_ticks'] > 0 && $recordTicks > 0) {
            return $recordTicks === $live['started_ticks'];
        }

        return false;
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