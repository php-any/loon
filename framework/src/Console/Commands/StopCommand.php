<?php

declare(strict_types=1);

namespace Loom\Console\Commands;

final class StopCommand extends \Loom\Console\Command
{
    protected string $signature = 'stop';
    protected string $description = '停止后台开发服务进程（与 dev 脚本 -Stop 相同身份校验）';

    public function __construct(private \Loom\Process\BackgroundServices $background)
    {
    }

    public function handle(): int
    {
        if (!$this->background->hasState()) {
            $this->line('未记录后台开发服务，无需停止。');
            return 0;
        }
        $result = $this->background->stop();
        if ($result['refused'] !== []) {
            foreach ($result['refused'] as $row) {
                $this->error(sprintf('%s  pid=%d  %s', $row['name'], $row['pid'], $row['reason']));
            }
            return 1;
        }
        if ($result['stopped'] === []) {
            $this->line('记录的后台进程均已退出，已清理状态文件。');
            return 0;
        }
        foreach ($result['stopped'] as $row) {
            $this->line(sprintf('已停止 %s  pid=%d', $row['name'], $row['pid']));
        }

        return 0;
    }
}