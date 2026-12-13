@extends('portal.layout', ['title' => '账户总览'])

@section('content')
    @php
        $periods = $dashboard['period_traffic'];
        $account = $dashboard['account'];
        $connection = $connectionSummary['observed_devices'] ?? null;
        $quota = $dashboard['quota_bytes'];
        $used = $dashboard['used_bytes'];
        $ratio = is_numeric($quota) && is_numeric($used) && (float) $quota > 0 && (float) $used >= 0
            ? min(100, 100 * ((float) $used / (float) $quota)) : null;
        $stats = [
            '账号状态' => App\Support\PortalDisplay::status($dashboard['status']),
            '到期时间' => $dashboard['expired_at'] === null ? '长期有效'
                : App\Support\PortalDisplay::timestamp($dashboard['expired_at'], '已到期'),
            '登记设备' => $dashboard['registered_devices'] . ' 台',
            '观测在线设备' => $connection === null ? '未知' : $connection . ' 台',
            '最近代理活动' => App\Support\PortalDisplay::timestamp($dashboard['last_activity_at']),
            '最近登录' => App\Support\PortalDisplay::timestamp($dashboard['last_login_at']),
        ];
    @endphp
    <header class="portal-page-heading">
        <div class="min-w-0">
            <p class="portal-kicker">ACCOUNT / OVERVIEW</p>
            <h1 class="portal-title">账户总览</h1>
            <p class="portal-muted mt-2 break-all">{{ $account['username'] ?: $account['email'] }}</p>
        </div>
        <a class="portal-control portal-primary" href="{{ route('portal.account', ['section' => 'subscription'], false) }}"><x-portal.icon name="network" />打开订阅中心</a>
    </header>
    <x-portal.feedback />
    <section class="portal-balance" aria-labelledby="balance-title">
        <div>
            <p class="portal-balance-code">QUOTA / ACCOUNT</p>
            <h2 id="balance-title" class="mt-2 text-sm font-semibold">账面剩余额度</h2>
            <p class="portal-balance-value">{{ App\Support\PortalDisplay::bytes($dashboard['remaining_bytes']) }}</p>
            <p class="portal-balance-note">节点预留或未确认写入可能让实际可用量更低。</p>
        </div>
        <div class="portal-balance-detail">
            <dl>
                <div><dt>已入账</dt><dd>{{ App\Support\PortalDisplay::bytes($used) }}</dd></div>
                <div><dt>总配额</dt><dd>{{ App\Support\PortalDisplay::bytes($quota) }}</dd></div>
            </dl>
            @if ($ratio !== null)
                <label for="portal-quota-meter" class="sr-only">已入账占总配额比例</label>
                <meter id="portal-quota-meter" min="0" max="100" value="{{ round($ratio, 1) }}" class="portal-meter">{{ round($ratio, 1) }}%</meter>
            @endif
        </div>
    </section>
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
        <p class="portal-muted mt-2 text-sm">用量采用 UTC，仅汇总能归属到该周期的流量。节点预留和未确认写入可能减少当前可用额度。</p>
        <div class="grid gap-5 pt-4 sm:grid-cols-2">
            @foreach (['daily' => '今日', 'monthly' => '本月'] as $period => $label)
                @php($bucket = $periods[$period])
                <div class="portal-period grid content-start gap-2">
                    <h3 class="font-semibold">{{ $label }} <span class="portal-muted text-sm font-normal">{{ $bucket['period'] }}</span></h3>
                    <dl class="portal-metrics">
                        <div><dt>上传</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['upload_bytes']) }}</dd></div>
                        <div><dt>下载</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['download_bytes']) }}</dd></div>
                        <div><dt>已入账</dt><dd>{{ App\Support\PortalDisplay::bytes($bucket['used_bytes']) }}</dd></div>
                        <div><dt>账面剩余额度</dt><dd>{{ $bucket['quota_bytes'] === null ? '未设置' : App\Support\PortalDisplay::bytes($bucket['remaining_bytes']) }}</dd></div>
                    </dl>
                    @if ($bucket['unattributed_events'] > 0)
                        <p class="portal-muted text-sm">本期有无法归属的旧节点记录，实际用量未知。</p>
                    @elseif ($bucket['measurement_status'] === 'unknown')
                        <p class="portal-muted text-sm">本期暂无可核对的计量记录。</p>
                    @elseif ($bucket['measurement_status'] === 'uncertain')
                        <p class="portal-muted text-sm">仅有未确认流量。</p>
                    @endif
                    @if ($bucket['exhausted'])
                        <p class="portal-muted text-sm">本期配额已用尽。</p>
                    @elseif ($bucket['warning'])
                        <p class="portal-muted text-sm">本期配额即将耗尽。</p>
                    @endif
                    @if ($bucket['uncertain_events'] && $bucket['measurement_status'] !== 'uncertain')
                        <p class="portal-muted text-sm">另有未确认的流量记录。</p>
                    @endif
                </div>
            @endforeach
        </div>
    </section>
@endsection
