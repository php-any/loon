<?php

declare(strict_types=1);

namespace Loom\Process;

/**
 * 用官方宿主已有的能力探测并结束其它进程（无 Loom Native 扩展）。
 *
 * Windows 与 dev-server.ps1 相同：Get-Process 的 Path 与 StartTime.ToUniversalTime().Ticks。
 * Linux：/proc/{pid}/exe 与 btime+starttime 换算为 .NET ticks，与 JSON 中 PowerShell ISO 对照。
 */
final class ProcessIdentity
{
    private const DOTNET_EPOCH_TICKS = 621355968000000000;

    /**
     * @return ?array{executable: string, started_ticks: int}
     */
    public static function probe(int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return self::probeWindows($pid);
        }

        return self::probeUnix($pid);
    }

    public static function exists(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return self::probeWindows($pid) !== null;
        }

        return is_dir("/proc/{$pid}");
    }

    public static function kill(int $pid): void
    {
        if ($pid <= 0) {
            throw new \InvalidArgumentException('invalid pid');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            self::killWindows($pid);

            return;
        }
        self::killUnix($pid);
    }

    /**
     * @return ?array{executable: string, started_ticks: int}
     */
    private static function probeWindows(int $pid): ?array
    {
        if (!\function_exists('shell_exec')) {
            throw new \RuntimeException('shell_exec is required to inspect processes on Windows');
        }
        $command = 'powershell -NoProfile -NonInteractive -Command '
            . escapeshellarg(
                '$p=Get-Process -Id ' . $pid . ' -ErrorAction SilentlyContinue;'
                . 'if($null -eq $p){exit 1};'
                . 'Write-Output ($p.Path.Trim() + "|" + $p.StartTime.ToUniversalTime().Ticks)',
            );
        $output = shell_exec($command);
        if ($output === null || $output === '') {
            return null;
        }
        $line = trim(explode("\n", trim($output))[0]);
        if ($line === '' || !str_contains($line, '|')) {
            return null;
        }
        [$executable, $ticks] = explode('|', $line, 2);
        $ticks = (int)trim($ticks);
        if ($executable === '' || $ticks <= 0) {
            return null;
        }

        return ['executable' => $executable, 'started_ticks' => $ticks];
    }

    private static function killWindows(int $pid): void
    {
        if (!\function_exists('shell_exec')) {
            throw new \RuntimeException('shell_exec is required to stop processes on Windows');
        }
        shell_exec(
            'powershell -NoProfile -NonInteractive -Command '
            . escapeshellarg('Stop-Process -Id ' . $pid . ' -Force -ErrorAction Stop'),
        );
    }

    /**
     * @return ?array{executable: string, started_ticks: int}
     */
    private static function probeUnix(int $pid): ?array
    {
        if (!is_dir("/proc/{$pid}")) {
            return null;
        }
        $executable = self::unixExecutable($pid);
        if ($executable === null) {
            return null;
        }
        $ticks = self::unixStartTicks($pid);
        if ($ticks === null) {
            return null;
        }

        return ['executable' => $executable, 'started_ticks' => $ticks];
    }

    private static function unixExecutable(int $pid): ?string
    {
        $link = "/proc/{$pid}/exe";
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (\function_exists('shell_exec')) {
                $path = shell_exec('readlink -f ' . escapeshellarg($link) . ' 2>/dev/null');
                if (is_string($path)) {
                    $path = trim($path);
                    if ($path !== '') {
                        return $path;
                    }
                }
            }
            if (is_link($link)) {
                $target = @file_get_contents($link);
                if (is_string($target) && $target !== '') {
                    return rtrim($target, "\0");
                }
            }
            usleep(2000);
        }

        return null;
    }

    private static function unixStartTicks(int $pid): ?int
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if ($stat === false) {
            return null;
        }
        $after = strrpos($stat, ') ');
        if ($after === false) {
            return null;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $after + 2)));
        if (!is_array($fields) || count($fields) < 20) {
            return null;
        }
        $startTicks = (int)$fields[19];
        $boot = self::kernelBootTime();
        if ($boot === null) {
            return null;
        }
        $hz = self::clockTicksPerSecond();

        return $boot * 10000000 + intdiv($startTicks * 10000000, $hz) + self::DOTNET_EPOCH_TICKS;
    }

    private static function clockTicksPerSecond(): int
    {
        static $cached;
        if (is_int($cached)) {
            return $cached;
        }
        $env = getenv('LOOM_PROC_HZ');
        if (is_string($env) && $env !== '' && ctype_digit($env)) {
            $cached = (int)$env;

            return $cached;
        }
        if (\function_exists('shell_exec')) {
            $clk = shell_exec('getconf CLK_TCK 2>/dev/null');
            if (is_string($clk) && ctype_digit(trim($clk))) {
                $cached = (int)trim($clk);

                return $cached;
            }
        }
        $cached = 100;

        return $cached;
    }

    private static function kernelBootTime(): ?int
    {
        $data = @file_get_contents('/proc/stat');
        if ($data === false) {
            return null;
        }
        foreach (explode("\n", $data) as $line) {
            if (str_starts_with($line, 'btime ')) {
                $parts = preg_split('/\s+/', trim($line));
                if (is_array($parts) && isset($parts[1])) {
                    return (int)$parts[1];
                }
            }
        }

        return null;
    }

    private static function killUnix(int $pid): void
    {
        if (\function_exists('posix_kill')) {
            if (!posix_kill($pid, \SIGKILL)) {
                throw new \RuntimeException('posix_kill failed for pid ' . $pid);
            }

            return;
        }
        if (\function_exists('shell_exec')) {
            shell_exec('kill -9 ' . $pid . ' 2>/dev/null');

            return;
        }
        throw new \RuntimeException('No supported way to signal processes on this platform');
    }

    public static function startedToTicks(string $started): int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})\.(\d{1,7})Z$/', $started, $matches)) {
            return 0;
        }
        $fraction = (int)str_pad($matches[7], 7, '0', STR_PAD_RIGHT);
        $seconds = gmmktime((int)$matches[4], (int)$matches[5], (int)$matches[6], (int)$matches[2], (int)$matches[3], (int)$matches[1]);
        if ($seconds === false) {
            return 0;
        }

        return $seconds * 10000000 + $fraction + self::DOTNET_EPOCH_TICKS;
    }

    public static function formatStartedTicks(int $ticks): string
    {
        $afterEpoch = $ticks - self::DOTNET_EPOCH_TICKS;
        $seconds = intdiv($afterEpoch, 10000000);
        $fraction = $afterEpoch % 10000000;
        if ($fraction < 0) {
            $fraction += 10000000;
            $seconds--;
        }

        return gmdate('Y-m-d\TH:i:s', $seconds) . '.' . str_pad((string)$fraction, 7, '0', STR_PAD_LEFT) . 'Z';
    }
}