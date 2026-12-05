@extends('portal.layout', ['title' => '账户总览'])

@section('content')
    @php
        $periods = $dashboard['period_traffic'];
        $account = $dashboard['account'];
        $connection = $connectionSummary['observed_devices'] ?? null;
        $stats = [
            '账号状态' => App\Support\PortalDisplay::status($dashboard['status']),
            '到期时间' => $dashboard['expired_at'] === null ? '长期有效'
                : App\Support\PortalDisplay::timestamp($dashboard['expired_at'], '已到期'),
            '总流量配额' => App\Support\PortalDisplay::bytes($dashboard['quota_bytes']),
            '配额已入账' => App\Support\PortalDisplay::bytes($dashboard['used_bytes']),
            '账面剩余额度' => App\Support\PortalDisplay::bytes($dashboard['remaining_bytes']),
            '登记设备' => $dashboard['registered_devices'] . ' 台',
            '观测在线设备' => $connection === null ? '未知' : $connection . ' 台',
            '最近代理活动' => App\Support\PortalDisplay::timestamp($dashboard['last_activity_at']),
            '最近登录' => App\Support\PortalDisplay::timestamp($dashboard['last_login_at']),
        ];
    @endphp
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div class="min-w-0">
            <h1 class="portal-title">账户总览</h1>
            <p class="portal-muted mt-2 break-all">{{ $account['username'] ?: $account['email'] }}</p>
        </div>
        <a class="portal-control portal-primary" href="{{ route('portal.account', ['section' => 'subscription'], false) }}">打开订阅中心</a>
    </header>
    <x-portal.feedback />
    <section class="portal-card" aria-labelledby="account-state">
        <h2 id="account-state" class="mb-4 text-lg font-semibold">账户与设备</h2>
        <dl class="portal-metrics">
            @foreach ($stats as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
        @isset($connectionSummary['covered_nodes'], $connectionSummary['total_nodes'])
            <p class="portal-muted mt-4 text-sm">在线观测覆盖 {{ $connectionSummary['covered_nodes'] }} / {{ $connectionSummary['total_nodes'] }} 个节点。</p>
        @endisset
    </section>
    <section class="portal-card" aria-labelledby="account-traffic">
        <h2 id="account-traffic" class="text-lg font-semibold">分期流量 <small class="portal-muted font-normal">{{ $periods['timezone'] }}</small></h2>
        <p class="portal-muted mt-2 text-sm">用量按已送达面板的计量记录汇总，包含不同核心适配器和旧节点统计。节点预留及未确认写入可能使当前可用额度低于账面值。</p>
        <div class="grid gap-5 pt-4 sm:grid-cols-2">
            @foreach (['daily' => '今日', 'monthly' => '本月'] as $period => $label)
                @php($bucket = $periods[$period])
                <div class="grid content-start gap-2">
                    <h3 class="font-semibold">{{ $label }} <span class="portal-muted text-sm font-normal">{{ $bucket['period'] }}</span></h3>
                    <dl class="portal-metrics">
                        <div><dt>上传</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['upload_bytes']) }}</dd></div>
                        <div><dt>下载</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['download_bytes']) }}</dd></div>
                        <div><dt>已入账</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['used_bytes']) }}</dd></div>
                        <div><dt>账面剩余额度</dt><dd>{{ $bucket['quota_bytes'] === null ? '未设置' : App\Support\PortalDisplay::bytes($bucket['remaining_bytes']) }}</dd></div>
                    </dl>
                    @if ($bucket['measurement_status'] === 'unknown')<p class="portal-muted text-sm">本期尚未收到计量记录。</p>@endif
                    @if ($bucket['warning'])<p class="portal-muted text-sm">本期配额即将耗尽或已经用尽。</p>@endif
                    @if ($bucket['uncertain_events'])<p class="portal-muted text-sm">另有未确认的流量记录。</p>@endif
                </div>
            @endforeach
        </div>
    </section>
@endsection
