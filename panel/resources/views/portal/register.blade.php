@extends('portal.layout', ['title' => '邀请码注册'])

@section('content')
    <section class="portal-card grid w-full max-w-lg gap-5 justify-self-center" aria-labelledby="register-title">
        <header>
            <p class="portal-kicker">用户入口</p>
            <h1 id="register-title" class="portal-title">邀请码注册</h1>
            <p class="portal-muted mt-2 text-sm">向管理员获取一次性邀请码。注册成功后使用用户名和密码登录。</p>
        </header>
        <x-portal.feedback />
        <form method="POST" action="{{ route('portal.register.store', [], false) }}" class="grid gap-4"
              x-data="portalForm" x-on:submit="submit">
            @csrf
            <label class="portal-label">邀请码
                <input class="portal-input" name="invitation_code" autocomplete="off" spellcheck="false"
                       minlength="48" maxlength="48" pattern="[0-9a-f]{48}" required>
            </label>
            <label class="portal-label">用户名
                <input class="portal-input" name="username" autocomplete="username" minlength="3" maxlength="64"
                       value="{{ is_string(old('username')) ? old('username') : '' }}" required>
            </label>
            <x-portal.password name="password" label="密码" autocomplete="new-password" minlength="12" maxlength="128" />
            <x-portal.password name="password_confirmation" label="确认密码" autocomplete="new-password" minlength="12" maxlength="128" />
            <p class="portal-muted text-sm">密码至少 12 个字符，包含大小写字母、数字和符号。</p>
            <button type="submit" class="portal-control portal-primary" x-bind:disabled="busy">注册</button>
        </form>
        <a class="w-fit text-sm underline underline-offset-4" href="{{ route('portal.account', [], false) }}">已有账号，返回登录</a>
    </section>
@endsection
