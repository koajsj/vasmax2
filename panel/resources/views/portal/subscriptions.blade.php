@extends('portal.layout', ['title' => '订阅中心'])

@section('content')
    @php($refresh = route('portal.account', array_filter(['section' => 'subscription', 'device' => $selectedDevice]), false))
    <header class="portal-page-heading">
        <div>
            <p class="portal-kicker">ACCESS / SUBSCRIPTION</p>
            <h1 class="portal-title">订阅中心</h1>
            <p class="portal-muted mt-2 text-sm">选择账号或设备，再按客户端格式获取链接。</p>
        </div>
        <a class="portal-control" href="{{ $refresh }}">刷新订阅目录</a>
    </header>
    <x-portal.feedback />
    <section class="portal-card portal-step grid gap-3" aria-labelledby="subscription-scope">
        <h2 id="subscription-scope" class="portal-step-title"><span>01</span>选择订阅范围</h2>
        <form method="GET" action="{{ route('portal.account', [], false) }}" class="flex flex-wrap items-end gap-2">
            <input type="hidden" name="section" value="subscription">
            <label class="portal-label min-w-0 grow sm:grow-0">账号或设备
                <select class="portal-input max-w-full sm:w-72" name="device">
                    <option value="">通用账号订阅</option>
                    @if ($selectedDevice && !collect($devices['items'])->contains('id', $selectedDevice))
                        <option value="{{ $selectedDevice }}" selected>当前选中的设备</option>
                    @endif
                    @foreach ($devices['items'] as $device)
                        @if ($device['status'] === 'enabled')
                            <option value="{{ $device['id'] }}" @selected($selectedDevice === $device['id'])>{{ $device['name'] }}</option>
                        @endif
                    @endforeach
                </select>
            </label>
            <button type="submit" class="portal-control">查看订阅</button>
        </form>
        <x-portal.pagination section="subscription" :page="$devices['page']" :more="$devices['has_more']"
                             :query="array_filter(['device' => $selectedDevice])" />
        <a class="w-fit text-sm underline underline-offset-4" href="{{ route('portal.account', ['section' => 'devices'], false) }}">管理设备与节点同步</a>
    </section>

    <div class="grid gap-4" x-data="credentialTools">
        <noscript><p class="portal-feedback">请启用 JavaScript 以查看订阅链接和二维码。</p></noscript>
        @if ($catalog['status'] !== 'active')
            <p class="portal-card portal-muted" role="status">{{ App\Support\PortalDisplay::status($catalog['status']) }}。</p>
        @else
            <section id="subscription-general" class="portal-card portal-step grid gap-4" aria-labelledby="subscription-general-title">
                <header>
                    <h2 id="subscription-general-title" class="portal-step-title"><span>02</span>{{ $selectedDevice ? '设备订阅' : '通用订阅' }}</h2>
                    <p class="portal-muted mt-1 text-sm">{{ $catalog['node_count'] }} 个可用节点</p>
                </header>
                <div class="grid gap-2">
                    <p class="portal-muted text-sm">自动识别链接适用于能报告客户端类型的应用。手动导入时，优先复制下方对应客户端格式的链接。</p>
                    <x-portal.link-actions title="自动识别订阅" :device="$selectedDevice" />
                </div>
                <ul class="portal-list">
                    @foreach ($catalog['formats'] as $format)
                        <li class="grid gap-2 py-3 lg:flex lg:items-center lg:justify-between">
                            <div>
                                <h3 class="font-semibold">{{ $format['name'] }}</h3>
                                <p class="portal-muted text-sm">{{ $format['node_count'] }} 个节点</p>
                            </div>
                            <x-portal.link-actions :title="$format['name']" :format="$format['id']" :device="$selectedDevice" />
                        </li>
                    @endforeach
                </ul>
            </section>

            @foreach ($catalog['groups'] as $group)
                <section id="protocol-{{ $group['id'] }}" class="portal-card grid gap-3" aria-labelledby="protocol-title-{{ $group['id'] }}">
                    <header class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 id="protocol-title-{{ $group['id'] }}" class="text-lg font-semibold">{{ $group['name'] }}</h2>
                            <p class="portal-muted text-sm">{{ $group['node_count'] }} 个可用节点</p>
                        </div>
                        <a class="portal-control" href="{{ $refresh }}#protocol-{{ $group['id'] }}">刷新此协议</a>
                    </header>
                    <ul class="portal-list">
                        @foreach ($group['formats'] as $format)
                            <li class="grid gap-2 py-3 lg:flex lg:items-center lg:justify-between">
                                <p>{{ $format['name'] }} <span class="portal-muted text-sm">· {{ $format['node_count'] }} 节点</span></p>
                                <x-portal.link-actions :title="$group['name'] . ' · ' . $format['name']" :format="$format['id']"
                                                       :protocol="$group['id']" :device="$selectedDevice" />
                            </li>
                        @endforeach
                    </ul>
                    <details>
                        <summary class="cursor-pointer font-medium">可用节点与单节点分享</summary>
                        <ul class="portal-list mt-2">
                            @foreach ($group['nodes'] as $node)
                                <li class="grid gap-2 py-3 lg:flex lg:items-center lg:justify-between">
                                    <p class="min-w-0 break-all">{{ $node['name'] }}</p>
                                    @if ($node['shareable'])
                                        <x-portal.link-actions :title="$node['name']" :node="$node['id']" :protocol="$group['id']" :device="$selectedDevice" />
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </details>
                    <p class="portal-muted text-sm">在支持 {{ $group['name'] }} 的客户端中选择匹配的订阅格式，粘贴链接或扫描二维码导入。</p>
                </section>
            @endforeach
        @endif
        <dialog class="portal-dialog" aria-labelledby="credential-title" x-on:close="clear">
            <div class="grid gap-3">
                <h2 id="credential-title" class="break-all text-lg font-semibold" x-text="title"></h2>
                <p class="portal-muted text-sm" x-text="feedback" role="status"></p>
                <img x-show="png" x-bind:src="png || null" class="mx-auto max-w-full object-contain" width="224" height="224" alt="当前链接的二维码">
                <label class="portal-label">当前链接
                    <textarea class="portal-input break-all" rows="3" readonly x-bind:value="url"></textarea>
                </label>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="portal-control" x-on:click="copy">复制链接</button>
                    <button type="button" class="portal-control" x-show="png" x-on:click="download">下载 PNG</button>
                    <form method="dialog"><button type="submit" class="portal-control">关闭</button></form>
                </div>
            </div>
        </dialog>
    </div>

    <section class="portal-card portal-step grid gap-3" aria-labelledby="subscription-tips">
        <h2 id="subscription-tips" class="portal-step-title"><span>03</span>导入与安全</h2>
        <p class="portal-muted text-sm">在客户端的订阅或远程配置管理中粘贴链接。客户端支持扫描订阅 URL 时，可扫对应格式行的二维码。单节点分享请在客户端的节点导入入口使用。请妥善保管链接和二维码。</p>
        @unless ($selectedDevice)
            <details>
                <summary class="cursor-pointer font-medium">轮换通用订阅令牌</summary>
                <p class="portal-muted my-3 text-sm">轮换后，账号和设备的旧订阅链接都会失效。已导入的代理凭证仍可使用，设备凭证可在设备页单独轮换。</p>
                <form method="POST" action="{{ route('portal.subscription.reset', [], false) }}" class="grid max-w-sm gap-3"
                      x-data="portalForm" x-on:submit="submit" data-confirm="轮换订阅令牌并使账号和设备的旧订阅链接失效？">
                    @csrf
                    <x-portal.password name="current_password" label="当前密码" maxlength="4096" />
                    <button type="submit" class="portal-control portal-danger" x-bind:disabled="busy">确认轮换</button>
                </form>
            </details>
        @endunless
    </section>
@endsection
