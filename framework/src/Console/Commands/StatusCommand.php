<?php

declare(strict_types=1);

namespace Loom\Console\Commands;

final class StatusCommand extends \Loom\Console\Command
{
    protected string $signature = 'status';
    protected string $description = '查看后台开发服务进程状态';

    public function __construct(private \Loom\Process\BackgroundServices $background)
    {
    }

    public function handle(): int
    {
        $rows = $this->background->status();
        if ($rows === []) {
            $this->line('未记录后台开发服务。请先运行 scripts/dev-server.ps1 或 scripts/dev-stack.ps1。');
            return 0;
        }
        $reused = false;
        foreach ($rows as $row) {
            $label = match ($row['state']) {
                'running' => '运行中',
                'exited' => '已退出',
                'reused' => 'PID 已被占用（非记录中的服务）',
                default => $row['state'],
            };
            if ($row['state'] === 'reused') {
                $reused = true;
            }
            $this->line(sprintf('%s  pid=%d  %s', $row['name'], $row['pid'], $label));
        }

        return $reused ? 1 : 0;
    }
}