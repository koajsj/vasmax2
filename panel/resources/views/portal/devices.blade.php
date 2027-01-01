@extends('portal.layout', ['title' => '设备管理'])

@section('content')
    <header class="portal-page-heading">
        <div>
            <p class="portal-kicker">ACCESS / DEVICES</p>
            <h1 class="portal-title">设备管理</h1>
            <p class="portal-muted mt-2 text-sm">管理独立凭证，查看流量和节点应用结果。</p>
        </div>
    </header>
    <x-portal.feedback />
    <section class="portal-card grid gap-3" aria-labelledby="device-register">
        <h2 id="device-register" class="text-lg font-semibold">登记设备</h2>
        <form class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]" method="POST"
              action="{{ route('portal.devices.store', [], false) }}" x-data="portalForm" x-on:submit="submit"
              @if (old('registration_key')) data-registration-name="{{ old('name') }}" data-registration-type="{{ old('type') }}" @endif>
            @csrf
            <input type="hidden" name="registration_key" value="{{ old('registration_key', $registrationKey) }}">
            <label class="portal-label">设备名称
                <input class="portal-input" name="name" maxlength="100" value="{{ old('registration_key') ? old('name') : '' }}" required>
            </label>
            <label class="portal-label">设备类型
                <select class="portal-input" name="type" required>
                    @foreach (['phone' => '手机', 'computer' => '电脑', 'tablet' => '平板', 'other' => '其他'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('type') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="portal-control portal-primary" x-bind:disabled="busy" x-text="busy ? '正在登记…' : '登记设备'">登记设备</button>
        </form>
    </section>

    @forelse ($devices['items'] as $device)
        @php
            $id = $device['id'];
            $enabled = $device['status'] === 'enabled';
            $deviceType = ['phone' => '手机', 'computer' => '电脑', 'tablet' => '平板', 'other' => '其他'][$device['type']] ?? $device['type'];
        @endphp
        <article class="portal-card grid gap-4" aria-labelledby="device-{{ $id }}">
            <header class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <h2 id="device-{{ $id }}" class="break-all text-lg font-semibold">{{ $device['name'] }}</h2>
                    <p class="portal-muted mt-1 break-all text-xs">{{ $id }}</p>
                </div>
                <span class="portal-pill">{{ $enabled ? '面板已启用' : '面板已停用' }}</span>
            </header>
            <dl class="portal-metrics">
                <div><dt>设备类型</dt><dd>{{ $deviceType }}</dd></div>
                <div><dt>节点同步</dt><dd>
                    @if ($device['node_sync_failed'])
                        {{ $enabled ? '有节点应用失败，请联系管理员' : '有节点撤销失败，旧凭证可能仍然有效' }}
                    @elseif (!$enabled && !$device['node_sync_confirmed'])
                        撤销待确认
                    @else
                        {{ App\Support\PortalDisplay::status($device['node_sync_status']) }}
                    @endif
                </dd></div>
                <div><dt>最近代理活动</dt><dd>{{ App\Support\PortalDisplay::timestamp($device['last_seen_at'] ?? null) }}</dd></div>
                <div><dt>最近来源 IP · 24 小时</dt><dd>{{ $device['recent_peer_ip'] ?? '未知' }}</dd></div>
            </dl>
            <details class="border-t border-(--panel-border) pt-3">
                <summary class="cursor-pointer font-medium">设备流量 · {{ $trafficTimezone }}</summary>
                <p class="portal-muted mt-3 text-sm">Xray 流量合计可能包含管道计量。以下端点写入来自本地写入接口。</p>
                <dl class="portal-metrics mt-3">
                    @foreach (['daily' => '今日', 'monthly' => '本月', 'total' => '累计'] as $period => $label)
                        @php($bucket = $traffic[$id][$period] ?? null)
                        <div>
                            <dt>{{ $label }}</dt>
                            @if (!$bucket || $bucket['measurement_status'] === 'unavailable')
                                <dd>未知</dd>
                            @elseif ($bucket['measurement_status'] === 'uncertain')
                                <dd class="text-sm">仅有未确认写入，上行最多 {{ $bucket['uncertain_upload_bytes'] }} B，下行最多 {{ $bucket['uncertain_download_bytes'] }} B。</dd>
                            @else
                                <dd class="text-sm">
                                    上行 {{ $bucket['upload_bytes'] }} B<br>
                                    下行 {{ $bucket['download_bytes'] }} B<br>
                                    合计 {{ bcadd($bucket['upload_bytes'], $bucket['download_bytes']) }} B
                                    @if ((string) $bucket['xray_endpoint_upload_bytes'] !== '0')
                                        <span class="portal-muted block text-xs">其中 Xray 上行端点写入 {{ $bucket['xray_endpoint_upload_bytes'] }} B</span>
                                    @endif
                                    @if ((string) $bucket['xray_endpoint_download_bytes'] !== '0')
                                        <span class="portal-muted block text-xs">其中 Xray 下行端点写入 {{ $bucket['xray_endpoint_download_bytes'] }} B</span>
                                    @endif
                                    @if ((string) ($bucket['uncertain_upload_bytes'] ?? '0') !== '0' || (string) ($bucket['uncertain_download_bytes'] ?? '0') !== '0')
                                        <span class="portal-muted block text-xs">另有未确认的流量。</span>
                                    @endif
                                </dd>
                            @endif
                        </div>
                    @endforeach
                </dl>
            </details>
            <details>
                <summary class="cursor-pointer font-medium">修改设备名称</summary>
                <form class="mt-3 flex flex-wrap items-end gap-2" method="POST" action="{{ route('portal.devices.rename', ['deviceId' => $id], false) }}"
                      x-data="portalForm" x-on:submit="submit">
                    @csrf
                    @method('PATCH')
                    <label class="portal-label min-w-0 grow sm:grow-0">新名称
                        <input class="portal-input" name="name" maxlength="100" value="{{ $device['name'] }}" required>
                    </label>
                    <button type="submit" class="portal-control" x-bind:disabled="busy">保存名称</button>
                </form>
            </details>
            <div class="flex flex-wrap gap-2">
                @if ($enabled)
                    <a class="portal-control portal-primary" href="{{ route('portal.account', ['section' => 'subscription', 'device' => $id], false) }}">查看设备订阅</a>
                    <form method="POST" action="{{ route('portal.devices.rotate', ['deviceId' => $id], false) }}"
                          x-data="portalForm" x-on:submit="submit" data-confirm="轮换该设备的凭证？旧配置需要重新导入。">
                        @csrf
                        <input type="hidden" name="expected_credential_version" value="{{ $device['credential_version'] }}">
                        <button type="submit" class="portal-control" x-bind:disabled="busy">轮换凭证</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('portal.devices.state', ['deviceId' => $id], false) }}"
                      x-data="portalForm" x-on:submit="submit"
                      data-confirm="{{ $enabled ? '停用该设备？' : '恢复该设备？恢复状态以节点回执为准。' }}">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="enabled" value="{{ $enabled ? '0' : '1' }}">
                    <input type="hidden" name="expected_credential_version" value="{{ $device['credential_version'] }}">
                    <button type="submit" class="portal-control" x-bind:disabled="busy">{{ $enabled ? '停用' : '恢复' }}</button>
                </form>
                <form method="POST" action="{{ route('portal.devices.destroy', ['deviceId' => $id], false) }}"
                      x-data="portalForm" x-on:submit="submit" data-confirm="撤销该设备？历史流量记录会保留。">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="portal-control portal-danger" x-bind:disabled="busy">撤销设备</button>
                </form>
            </div>
        </article>
    @empty
        <p class="portal-card portal-muted">尚未登记设备。</p>
    @endforelse
    <x-portal.pagination section="devices" :page="$devices['page']" :more="$devices['has_more']" />
@endsection
