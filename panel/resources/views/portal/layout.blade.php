<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title ?? '用户中心' }} · {{ admin_setting('app_name', 'VasmaX2') }}</title>
    @vite('frontend/portal/main.ts')
</head>
<body class="min-h-screen @if (isset($user) && !$passwordOnly) portal-signed-in @endif">
    @isset($user)
        <a href="#portal-content" class="sr-only focus:not-sr-only focus:absolute focus:z-10 focus:bg-white focus:p-3">跳到主要内容</a>
        <header class="portal-masthead">
            <div class="portal-width portal-masthead-inner">
                <a class="portal-brand flex min-w-0 items-center gap-3 break-words" href="{{ route('portal.account', [], false) }}">
                    <span class="portal-mark shrink-0" aria-hidden="true">V</span>
                    <span>{{ admin_setting('app_name', 'VasmaX2') }}<small>个人接入</small></span>
                </a>
                @unless ($passwordOnly)
                    <nav aria-label="用户中心" class="portal-nav">
                        @foreach ([
                            'dashboard' => ['总览', 'house'],
                            'subscription' => ['订阅', 'network'],
                            'devices' => ['设备', 'monitor'],
                        ] as $tab => [$label, $icon])
                            <a href="{{ route('portal.account', $tab === 'dashboard' ? [] : ['section' => $tab], false) }}"
                               @if ($section === $tab) aria-current="page" @endif>
                                <x-portal.icon :name="$icon" />{{ $label }}
                            </a>
                        @endforeach
                    </nav>
                @endunless
                <form class="portal-logout shrink-0" method="POST" action="{{ route('portal.logout', [], false) }}" x-data="portalForm" x-on:submit="submit">
                    @csrf
                    <button type="submit" class="portal-control" x-bind:disabled="busy"><x-portal.icon name="log-out" />退出</button>
                </form>
            </div>
        </header>
    @endisset
    <main id="portal-content" class="portal-width grid min-w-0 content-start gap-4 py-6 sm:gap-5 sm:py-9" tabindex="-1">
        @yield('content')
    </main>
    @if (isset($user) && !$passwordOnly)
        <footer class="portal-width pb-6 text-sm">
            <nav aria-label="账户辅助入口" class="flex flex-wrap gap-5 border-t border-(--panel-border) pt-4">
                <a class="portal-muted underline underline-offset-4" href="{{ route('portal.account', ['section' => 'security'], false) }}"
                   @if ($section === 'security') aria-current="page" @endif>账户安全</a>
                <a class="portal-muted underline underline-offset-4" href="{{ route('portal.account', ['section' => 'notices'], false) }}"
                   @if ($section === 'notices') aria-current="page" @endif>公告</a>
            </nav>
        </footer>
    @endif
</body>
</html>
