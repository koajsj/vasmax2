<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $title ?? '用户中心' }} · {{ admin_setting('app_name', 'VasmaX2') }}</title>
    @vite('frontend/portal/main.ts')
</head>
<body class="min-h-screen">
    @isset($user)
        <a href="#portal-content" class="sr-only focus:not-sr-only focus:absolute focus:z-10 focus:bg-white focus:p-3">跳到主要内容</a>
        <header class="border-b border-(--panel-border) bg-white">
            <div class="portal-width flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                <a class="portal-brand flex min-w-0 items-center gap-2 break-words" href="{{ route('portal.account', [], false) }}">
                    <span class="portal-mark shrink-0" aria-hidden="true">V</span>
                    <span>{{ admin_setting('app_name', 'VasmaX2') }}</span>
                </a>
                <form class="shrink-0" method="POST" action="{{ route('portal.logout', [], false) }}" x-data="portalForm" x-on:submit="submit">
                    @csrf
                    <button type="submit" class="portal-control" x-bind:disabled="busy"><x-portal.icon name="log-out" />退出</button>
                </form>
                @unless ($passwordOnly)
                    <nav aria-label="用户中心" class="portal-nav order-last flex w-full flex-wrap gap-1 sm:order-none sm:w-auto">
                        @foreach ([
                            'dashboard' => ['总览', 'house'],
                            'subscription' => ['订阅', 'network'],
                            'devices' => ['设备', 'monitor'],
                            'notices' => ['公告', 'bell'],
                            'security' => ['安全', 'shield-check'],
                        ] as $tab => [$label, $icon])
                            <a href="{{ route('portal.account', $tab === 'dashboard' ? [] : ['section' => $tab], false) }}"
                               @if ($section === $tab) aria-current="page" @endif>
                                <x-portal.icon :name="$icon" />{{ $label }}
                            </a>
                        @endforeach
                    </nav>
                @endunless
            </div>
        </header>
    @endisset
    <main id="portal-content" class="portal-width grid content-start gap-4 py-6 sm:gap-5 sm:py-9" tabindex="-1">
        @yield('content')
    </main>
</body>
</html>
