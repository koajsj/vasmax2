@extends('portal.layout', ['title' => '账户安全'])

@section('content')
    <header class="portal-page-heading">
        <div>
            <p class="portal-kicker">ACCOUNT / SECURITY</p>
            <h1 class="portal-title">账户安全</h1>
            <p class="portal-muted mt-2 text-sm">管理登录密码，查看账户安全记录。</p>
        </div>
    </header>
    <x-portal.feedback />
    @if ($passwordOnly)
        <p class="portal-feedback" role="status">首次登录后请先修改初始密码。完成后重新登录即可管理设备和订阅。</p>
    @endif
    <section class="portal-card grid gap-4" aria-labelledby="password-change">
        <h2 id="password-change" class="text-lg font-semibold">修改密码</h2>
        <form class="grid max-w-md gap-4" method="POST" action="{{ route('portal.password', [], false) }}"
              x-data="portalForm" x-on:submit="submit">
            @csrf
            <x-portal.password name="old_password" label="当前密码" maxlength="1024" />
            <x-portal.password name="new_password" label="新密码" autocomplete="new-password" minlength="12" maxlength="128"
                               aria-describedby="password-rule" />
            <p id="password-rule" class="portal-muted text-sm">使用 12–128 个字符，包含大写字母、小写字母、数字和符号。</p>
            <x-portal.password name="new_password_confirmation" label="确认新密码" autocomplete="new-password" minlength="12" maxlength="128" />
            <button type="submit" class="portal-control portal-primary w-fit" x-bind:disabled="busy" x-text="busy ? '正在修改…' : '修改密码'">修改密码</button>
        </form>
        <p class="portal-muted text-sm">改密成功会撤销已有 Web 会话。代理凭证和订阅令牌独立保留。</p>
    </section>
    @unless ($passwordOnly)
        <section class="portal-card grid gap-3" aria-labelledby="login-history">
            <h2 id="login-history" class="text-lg font-semibold">登录与安全记录</h2>
            <ul class="portal-list">
                @forelse ($history['items'] as $event)
                    <li class="grid gap-1 py-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]">
                        <strong class="font-medium">{{ [
                            'login' => '登录成功',
                            'password_changed' => '修改密码',
                            'password_reset_by_admin' => '管理员重置密码',
                            'password_reset_via_email' => '邮件重置密码',
                        ][$event['action']] ?? '安全操作' }}</strong>
                        <span class="portal-muted break-all text-sm">{{ $event['ip'] ?? '来源未知' }}</span>
                        <span class="portal-muted text-sm">{{ App\Support\PortalDisplay::timestamp($event['created_at']) }}</span>
                    </li>
                @empty
                    <li class="portal-muted py-3">暂无安全记录。</li>
                @endforelse
            </ul>
            <x-portal.pagination section="security" :page="$historyPage" :more="$history['has_more']" />
        </section>
    @endunless
@endsection
