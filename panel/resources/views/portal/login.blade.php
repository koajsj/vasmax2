@extends('portal.layout', ['title' => '登录'])

@section('content')
    @php
        $loginParams = $adminLogin ? ['login' => 'admin'] : [];
        $securityCard = $captcha['security_card'] ?? null;
        $provider = collect($captcha['types'])->firstWhere('type', 'third_party')['provider'] ?? '';
        $tokenField = match ($provider) {
            'turnstile' => 'turnstile_token',
            'recaptcha-v3' => 'recaptcha_v3_token',
            default => 'recaptcha_data',
        };
    @endphp
    <div class="portal-auth">
        <section class="portal-auth-intro" aria-label="VasmaX2 个人中心">
            <span class="portal-mark" aria-hidden="true">V</span>
            <div>
                <p class="portal-balance-code">VASMAX / PRIVATE ACCESS</p>
                <p class="portal-auth-display">连接在手。</p>
                <p class="portal-balance-note">管理你的设备和订阅，了解账面流量。</p>
            </div>
        </section>
        <section class="portal-auth-form portal-card grid min-w-0 gap-5" aria-labelledby="login-title">
            <header>
                <p class="portal-kicker">{{ $adminLogin ? '管理员入口' : '用户入口' }}</p>
                <h1 id="login-title" class="portal-title">{{ $adminLogin ? '管理员改密登录' : '登录用户中心' }}</h1>
                <p class="portal-muted mt-2 text-sm">{{ $adminLogin ? '使用管理员账号登录以修改密码。' : '使用已有账号登录。' }}</p>
            </header>
            <x-portal.feedback />
            <div x-data="mailExchange" x-show="ready" x-cloak class="portal-feedback">
                <form class="grid gap-3" method="POST" action="{{ route('portal.exchange', [], false) }}" x-data="portalForm" x-on:submit="submit">
                    @csrf
                    <input type="hidden" name="verify">
                    <input type="hidden" name="redirect">
                    <p>确认使用当前邮件链接登录。</p>
                    <button type="submit" class="portal-control" x-bind:disabled="busy">确认邮件登录</button>
                </form>
            </div>
            <form class="grid gap-4" method="POST" action="{{ route('portal.login', $loginParams, false) }}"
                  x-data="loginForm" x-on:submit="submit" data-provider="{{ $provider }}" data-site-key="{{ $captchaSiteKeys[$provider] ?? '' }}">
                @csrf
                <label class="portal-label">用户名或邮箱
                    <input class="portal-input" name="identifier" autocomplete="username" value="{{ is_string(old('identifier')) ? old('identifier') : '' }}" maxlength="64" required autofocus>
                </label>
                <x-portal.password name="password" label="密码" maxlength="1024" />
                @foreach (['char' => '字符验证码', 'math' => '算术验证码'] as $kind => $label)
                    @isset($captcha[$kind])
                        <label class="portal-label">
                            {{ $label }}
                            <img src="{{ $captcha[$kind]['image'] }}" width="150" height="40" alt="{{ $label }}" class="h-auto max-w-full">
                            <input type="hidden" name="{{ $kind }}_captcha_id" value="{{ $captcha[$kind]['captcha_id'] }}">
                            <input class="portal-input" name="{{ $kind }}_captcha_input" autocomplete="off" required maxlength="10">
                        </label>
                    @endisset
                @endforeach
                @if ($securityCard)
                    <fieldset class="grid gap-2">
                        <legend class="portal-label">密保卡</legend>
                        <input type="hidden" name="security_card_challenge_id" value="{{ $securityCard['challenge_id'] }}">
                        @foreach ($securityCard['positions'] as $position)
                            <label class="portal-label">
                                {{ $position }}
                                <input class="portal-input" name="security_card_answers[]" autocomplete="off" required maxlength="16">
                            </label>
                        @endforeach
                    </fieldset>
                @endif
                @if ($provider)
                    <input type="hidden" name="{{ $tokenField }}" data-external-token>
                    @if ($provider !== 'recaptcha-v3')
                        <div data-captcha-widget class="portal-captcha" aria-label="安全验证"></div>
                    @endif
                @endif
                <p x-cloak x-show="error" x-text="error" class="portal-feedback portal-feedback-error" role="alert"></p>
                <button type="submit" class="portal-control portal-primary" x-bind:disabled="busy || !ready"
                        x-text="busy ? '正在登录…' : '登录'">登录</button>
                @if ($provider || $securityCard || isset($captcha['char']) || isset($captcha['math']))
                    <a class="w-fit text-sm underline underline-offset-4" href="{{ route('portal.account', $loginParams, false) }}">刷新安全验证</a>
                @endif
            </form>
            <nav class="flex flex-wrap gap-4 text-sm underline underline-offset-4" aria-label="登录入口">
                @if ($adminLogin)
                    <a href="{{ route('vasmax.admin', [], false) }}">打开管理后台</a>
                    <a href="{{ route('portal.account', [], false) }}">返回用户登录</a>
                @else
                    <a href="{{ route('portal.account', ['login' => 'admin'], false) }}">管理员改密</a>
                    <a href="{{ route('portal.register', [], false) }}">有邀请码？注册账号</a>
                @endif
            </nav>
        </section>
    </div>
@endsection
