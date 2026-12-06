<?php

namespace App\Console\Commands;

use App\Services\VasmaX\TrafficCutover;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ConfirmTrafficCutover extends Command
{
    protected $signature = 'vasmax:confirm-traffic-cutover {server} {cutoff}
        {--legacy-proof= : 本地私有的最后一个兼容批次原始 JSON}
        {--legacy-proof-stdin : 从私有管道读原始 JSON}
        {--writers-stopped-and-reconciled : 已停旧写入方、排空并核对全部采样水位}';

    protected $description = '在核对旧账本后固定 FlowCore 切换边界';

    public function handle(): int
    {
        $id = filter_var($this->argument('server'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $cutoff = filter_var($this->argument('cutoff'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id || !$cutoff || !$this->option('writers-stopped-and-reconciled')) {
            $this->error('需要节点 ID、UTC 秒边界和明确停写对账确认。');
            return self::FAILURE;
        }
        $payload = null;
        $path = $this->option('legacy-proof');
        if ($this->option('legacy-proof-stdin') && $path !== null) {
            $this->error('只能指定一种兼容批次证据输入。');
            return self::FAILURE;
        }
        if ($this->option('legacy-proof-stdin')) {
            $payload = stream_get_contents(STDIN, 131073);
        } elseif ($path !== null) {
            if (!is_string($path) || !str_starts_with($path, '/') || is_link($path) || !is_file($path)
                || !is_readable($path) || (fileperms($path) & 0077) !== 0) {
                $this->error('采样证据必须为私有的绝对路径常规文件。');
                return self::FAILURE;
            }
            $payload = file_get_contents($path, length: 131073);
        }
        if ($payload !== null && (!is_string($payload) || $payload === '' || strlen($payload) > 131072)) {
            $this->error('未读取到有效的采样证据。');
            return self::FAILURE;
        }
        try {
            TrafficCutover::confirm($id, $cutoff, $payload);
        } catch (HttpExceptionInterface $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }

        $this->info('采样切换边界已固定。节点策略和转发需要单独核对。');
        return self::SUCCESS;
    }
}
